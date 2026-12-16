import { fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { expect, it, vi } from 'vitest';
import api from '../../core/api/axiosInstance';
import OperationsPanel, { SetupChecklist } from './OperationsPanel';

vi.mock('../../core/api/axiosInstance', () => ({ default: { get: vi.fn(), post: vi.fn() } }));

it('shows pending connections only for enabled features', async () => {
  vi.mocked(api.get).mockResolvedValue({ data: { checks: { WhatsApp: false, 'Facebook Page': false, 'Ad account': false } } });
  render(<MemoryRouter><SetupChecklist whatsapp={false} social ads={false} /></MemoryRouter>);
  expect((await screen.findByRole('link', { name: 'Connect Facebook Page' })).getAttribute('href')).toBe('/social/accounts');
  expect(screen.queryByText('Connect WhatsApp')).toBeNull();
  expect(screen.queryByText('Connect Ad account')).toBeNull();
});

it('shows missing costs and requires a reason to confirm commission', async () => {
  vi.mocked(api.get).mockResolvedValue({ data: {
    clients: { last_page: 1, data: [{ id: 15, company: 'Fresh', paid: 300, cost: null, margin: null, commission: 0, pending: [], failures: {} }] },
    month: '2026-12', errors: {}, heartbeat: null, backup: { state: 'stale' },
    pending: [{ id: 1, agent: 'Agent', customer: 'Fresh', invoice: 15, currency: 'INR', amount: '100' }],
  } });
  render(<OperationsPanel />);
  fireEvent.click(screen.getByText(/System health/));
  expect(await screen.findByText('Add cost', {}, { timeout: 10000 })).toBeTruthy();
  expect(screen.getByText(/No heartbeat/)).toBeTruthy();
  const reason = vi.spyOn(window, 'prompt').mockReturnValue(' ');
  try {
    fireEvent.click(screen.getByText('Approve'));
    expect(api.post).not.toHaveBeenCalled();
  } finally { reason.mockRestore(); }
});
