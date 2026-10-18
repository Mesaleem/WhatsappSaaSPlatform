import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi, type Mock } from 'vitest';

import MessageWalletCard from './MessageWalletCard';
import messageWalletService from '../../services/messageWalletService';

vi.mock('../../services/messageWalletService', () => ({ default: { get: vi.fn(), recharge: vi.fn() } }));

const wallet = (over: Record<string, unknown> = {}) => ({
  applies: true,
  balance: 250.5,
  free_service_left: 930,
  free_service_per_month: 1000,
  rates: { marketing: 1.09, utility: 0.145, authentication: 0.145, service: 0.145 },
  min_recharge: 100,
  entries: [{ id: 1, type: 'charge', amount: -1.09, balance_after: 250.5, category: 'marketing', note: null, created_at: '2026-10-17T10:00:00Z' }],
  ...over,
});

describe('MessageWalletCard', () => {
  beforeEach(() => vi.clearAllMocks());

  it('shows nothing for a plan without a wallet', async () => {
    (messageWalletService.get as Mock).mockResolvedValue(wallet({ applies: false }));
    const { container } = render(<MessageWalletCard />);
    await waitFor(() => expect(messageWalletService.get).toHaveBeenCalled());
    expect(container.innerHTML).toBe('');
  });

  it('shows the balance, free service messages and rates, and creates a recharge invoice', async () => {
    (messageWalletService.get as Mock).mockResolvedValue(wallet());
    (messageWalletService.recharge as Mock).mockResolvedValue({ message: 'Recharge invoice created.', invoice_id: 9, invoice_number: 'INV-9', amount: 500 });
    const onCreated = vi.fn();
    render(<MessageWalletCard onRechargeCreated={onCreated} />);

    expect((await screen.findAllByText('₹250.50')).length).toBeGreaterThan(0);
    expect(screen.getByText(/930 of 1,000 free service messages left/)).toBeTruthy();
    expect(screen.getAllByText('₹1.09').length).toBeGreaterThan(0);

    const input = screen.getByLabelText('Recharge amount');
    await userEvent.clear(input);
    await userEvent.type(input, '500');
    await userEvent.click(screen.getByRole('button', { name: 'Recharge' }));

    await waitFor(() => expect(messageWalletService.recharge).toHaveBeenCalledWith(500, undefined));
    expect(onCreated).toHaveBeenCalled();
    expect(await screen.findByText(/INV-9/)).toBeTruthy();
  });
});
