import { useState } from 'react';
import { describe, expect, it, vi, beforeEach } from 'vitest';
import { act, fireEvent, render, screen } from '@testing-library/react';
import AdLocationPicker from './AdLocationPicker';
import type { AdCustomLocation, AdLocation } from '../../types/ads';

vi.mock('../../services/adsService', () => ({ default: { locations: vi.fn() } }));
import adsService from '../../services/adsService';

const locations = adsService.locations as unknown as ReturnType<typeof vi.fn>;

let latest: { value: AdLocation[]; custom: AdCustomLocation[] } = { value: [], custom: [] };

function Harness() {
  const [value, setValue] = useState<AdLocation[]>([]);
  const [custom, setCustom] = useState<AdCustomLocation[]>([]);
  latest = { value, custom };
  return <AdLocationPicker value={value} onChange={setValue} customLocations={custom} onCustomChange={setCustom} />;
}

async function type(text: string) {
  fireEvent.change(screen.getByLabelText('Search locations'), { target: { value: text } });
  await act(async () => {
    vi.advanceTimersByTime(350);
    await Promise.resolve();
    await Promise.resolve();
    await Promise.resolve();
  });
}

// 2026-12-02 (owner: "kilo meter area hai") — a km radius around a locality / pincode, and any typed area.
describe('AdLocationPicker — km around an area', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    locations.mockReset();
  });

  it('lets a picked locality reach N km around it', async () => {
    locations.mockResolvedValue([{ key: '1234567', type: 'neighborhood', name: 'Vikhroli', region: 'Maharashtra', country_code: 'IN', country_name: 'India' }]);
    render(<Harness />);
    await type('vikhroli');
    fireEvent.click(screen.getByText(/Vikhroli/, { selector: 'span' }));
    fireEvent.change(screen.getByLabelText('Radius around Vikhroli'), { target: { value: '5' } });
    expect(latest.value[0]).toMatchObject({ key: '1234567', type: 'neighborhood', radius_km: 5 });
    vi.useRealTimers();
  });

  it('adds a typed area with a km radius when the search cannot run', async () => {
    locations.mockRejectedValue({ response: { data: { message: 'To search areas and interests, connect your Meta (Facebook) account in Social Accounts first.' } } });
    render(<Harness />);
    await type('Vikhroli, Mumbai');
    expect(screen.getByTestId('ad-location-search-error')).toHaveTextContent(/add the area below/);
    fireEvent.click(screen.getByTestId('ad-add-typed-area'));
    expect(latest.custom).toEqual([{ address: 'Vikhroli, Mumbai', name: 'Vikhroli, Mumbai', radius_km: 5 }]);
    expect(screen.getByTestId('ad-custom-locations')).toHaveTextContent('Vikhroli, Mumbai');
    fireEvent.click(screen.getByRole('button', { name: 'Use coordinates for Vikhroli, Mumbai' }));
    fireEvent.change(screen.getByLabelText(/Paste latitude/), { target: { value: '-12.5, 0' } });
    fireEvent.click(screen.getByRole('button', { name: 'Replace with 5 km pin' }));
    expect(latest.custom).toEqual([{ name: 'Vikhroli, Mumbai', latitude: -12.5, longitude: 0, radius_km: 5 }]);
    vi.useRealTimers();
  });
});

describe('AdLocationPicker — use my current location', () => {
  const geo = (impl: (ok: PositionCallback, fail: PositionErrorCallback, opts?: PositionOptions) => void) =>
    Object.defineProperty(navigator, 'geolocation', { configurable: true, value: { getCurrentPosition: vi.fn(impl) } });

  it('retries with network location when GPS times out', () => {
    let calls = 0;
    geo((ok, fail, opts) => {
      calls++;
      if (opts?.enableHighAccuracy) fail({ code: 3, message: 'timeout' } as GeolocationPositionError);
      else ok({ coords: { latitude: 19.1111111, longitude: 72.9333333 } } as GeolocationPosition);
    });
    render(<Harness />);
    fireEvent.click(screen.getByText('Use my current location'));
    expect(calls).toBe(2);
    expect(latest.custom[0]).toMatchObject({ latitude: 19.111111, longitude: 72.933333, name: 'My current location' });
  });

  it('explains how to allow a blocked location', () => {
    geo((_ok, fail) => fail({ code: 1, message: 'denied' } as GeolocationPositionError));
    render(<Harness />);
    fireEvent.click(screen.getByText('Use my current location'));
    expect(screen.getByText(/Location is blocked for this site/)).toBeInTheDocument();
  });
});
