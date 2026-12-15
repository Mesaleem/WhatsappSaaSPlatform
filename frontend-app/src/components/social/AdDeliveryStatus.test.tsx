import { act, render, renderHook, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { AdCampaign, AdDelivery } from '../../types/ads';
import adsService from '../../services/adsService';
import { AdDeliveryStatus } from './AdDeliveryStatus';
import { setupHint, useAdDelivery } from './useAdDelivery';

vi.mock('../../services/adsService', () => ({ default: { delivery: vi.fn() } }));
const delivery = vi.mocked(adsService.delivery);
const campaign = { id: 7, status: 'ACTIVE', impressions: 800 } as AdCampaign;
const result = (status: string, impressions: number | null = null): AdDelivery => ({
  campaign_id: 7, ad_id: '123', ad_account: 'act_234', error: null,
  snapshot: { status, checked_at: new Date().toISOString(), issues: [], impressions,
    report_date: '2026-12-15', start_time: null, end_time: null },
});
const props = { campaign, loading: false, failed: false, canConnect: false };

afterEach(() => {
  vi.useRealTimers();
  vi.resetAllMocks();
});

describe('Meta ad delivery', () => {
  it.each([['PENDING_REVIEW', 'In review'], ['IN_PROCESS', 'Processing'], ['DISAPPROVED', 'Rejected'],
    ['PENDING_BILLING_INFO', 'Billing required'], ['ACTIVE', 'Delivery unconfirmed'], ['ADSET_PAUSED', 'Ad set paused']])(
    'shows the ad state for %s independently of historical impressions', (status, label) => {
      render(<AdDeliveryStatus {...props} row={result(status)} />);
      expect(screen.getByText(label)).toBeVisible();
      expect(screen.getByText(/Checked .*IST/)).toBeVisible();
      expect(screen.getByText('Open this ad in Meta')).toHaveAttribute('href', expect.stringContaining('act=234&selected_ad_ids=123'));
    });

  it('shows dated evidence, schedule and stale results without implying live delivery', () => {
    const row = result('ACTIVE', 39);
    const { rerender } = render(<AdDeliveryStatus {...props} row={row} />);
    expect(screen.getByText('39 impressions · 2026-12-15')).toBeVisible();
    rerender(<AdDeliveryStatus {...props} row={{ ...row, error: 'unavailable' }} />);
    expect(screen.getByText(/Last known/)).toBeVisible();
    row.snapshot!.start_time = new Date(Date.now() + 60000).toISOString();
    rerender(<AdDeliveryStatus {...props} row={row} />);
    expect(screen.getByText('Scheduled')).toBeVisible();
    expect(setupHint('error #3858013')).toContain('phone verification');
  });

  it('polls only relevant rows, supports manual refresh and keeps the last check after an outage', async () => {
    vi.useFakeTimers();
    delivery.mockResolvedValueOnce([result('PENDING_REVIEW')]).mockResolvedValueOnce([result('IN_PROCESS')]).mockRejectedValueOnce(Error('offline'));
    const { result: hook, unmount } = renderHook(() => useAdDelivery([campaign, { ...campaign, id: 8, status: 'FAILED' }], 5, true));
    await act(() => vi.advanceTimersByTimeAsync(1));
    expect(delivery).toHaveBeenCalledWith([7], false);
    expect(hook.current.rows[7].snapshot?.status).toBe('PENDING_REVIEW');
    await act(() => vi.advanceTimersByTimeAsync(60000));
    expect(hook.current.rows[7].snapshot?.status).toBe('IN_PROCESS');
    await act(async () => hook.current.refresh());
    expect(delivery).toHaveBeenLastCalledWith([7], true);
    expect(hook.current.failed).toBe(true);
    expect(hook.current.rows[7].snapshot?.status).toBe('IN_PROCESS');
    unmount();
    await act(() => vi.advanceTimersByTimeAsync(60000));
    expect(delivery).toHaveBeenCalledTimes(3);
  });

  it('ignores a late delivery response for another tenant', async () => {
    let resolve!: (rows: AdDelivery[]) => void;
    delivery.mockReturnValueOnce(new Promise(done => { resolve = done; })).mockResolvedValueOnce([]);
    const { result: hook, rerender } = renderHook((id: number) => useAdDelivery([campaign], id, true), { initialProps: 1 });
    rerender(2);
    await act(async () => resolve([result('PENDING_REVIEW')]));
    expect(hook.current.rows).toEqual({});
  });
});
