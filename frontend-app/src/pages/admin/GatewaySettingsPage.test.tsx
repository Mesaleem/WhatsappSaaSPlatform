import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi, type Mock } from 'vitest';

import GatewaySettingsPage from './GatewaySettingsPage';
import gatewaySettingsService from '../../services/gatewaySettingsService';
import type { GatewaySettings } from '../../types/billing';

vi.mock('../../services/gatewaySettingsService', () => ({
  default: { list: vi.fn(), update: vi.fn(), testPhonePe: vi.fn() },
}));
vi.mock('../../services/mailSettingsService', () => ({
  default: { get: vi.fn(() => Promise.resolve(null)), update: vi.fn(), sendTest: vi.fn() },
}));

const service = gatewaySettingsService as unknown as { list: Mock; update: Mock; testPhonePe: Mock };

function row(gateway: GatewaySettings['gateway'], extra: Partial<GatewaySettings> = {}): GatewaySettings {
  return {
    gateway, mode: 'test', is_enabled: false, is_fully_configured: false,
    test_key_id: null, test_key_secret_set: false, test_webhook_secret_set: false,
    live_key_id: null, live_key_secret_set: false, live_webhook_secret_set: false,
    webhook_url: `https://api.example.test/api/webhooks/${gateway}`,
    ...extra,
  };
}

beforeEach(() => {
  vi.clearAllMocks();
  service.list.mockResolvedValue([row('razorpay'), row('stripe'), row('phonepe')]);
});

describe('Payment Gateway Settings — PhonePe (2026-10-20)', () => {
  it('shows a PhonePe card with Client ID / Version / webhook username and saves them', async () => {
    const user = userEvent.setup();
    service.update.mockResolvedValue({ message: 'ok', data: row('phonepe', { test_key_id: 'TESTCLIENT', test_client_version: '1' }) });
    render(<MemoryRouter><GatewaySettingsPage /></MemoryRouter>);

    const card = within(await screen.findByTestId('gateway-card-phonepe'));
    expect(card.getByText('PhonePe')).toBeInTheDocument();
    expect(card.getByText(/api\/webhooks\/phonepe/)).toBeInTheDocument();

    await user.type(card.getByLabelText('Test Client ID'), 'TESTCLIENT');
    await user.type(card.getByLabelText('Test Client Version'), '1');
    await user.type(card.getByLabelText('Test Webhook Username'), 'waphub');
    await user.click(card.getByRole('button', { name: /save phonepe settings/i }));

    await waitFor(() => expect(service.update).toHaveBeenCalledWith('phonepe', expect.objectContaining({
      test_key_id: 'TESTCLIENT', test_client_version: '1', test_webhook_username: 'waphub',
    })));
    expect(await card.findByText('PhonePe settings saved.')).toBeInTheDocument();
  });

  it('the Test button checks the saved credentials, and Razorpay has no PhonePe fields', async () => {
    const user = userEvent.setup();
    service.list.mockResolvedValue([row('razorpay'), row('phonepe', { is_fully_configured: true, test_key_id: 'X', test_client_version: '1' })]);
    service.testPhonePe.mockResolvedValue({ ok: true, message: 'PhonePe accepted these credentials (test / sandbox mode).' });
    render(<MemoryRouter><GatewaySettingsPage /></MemoryRouter>);

    const card = within(await screen.findByTestId('gateway-card-phonepe'));
    await user.click(card.getByRole('button', { name: /test phonepe credentials/i }));
    expect(await card.findByText(/PhonePe accepted these credentials/)).toBeInTheDocument();

    const razorpay = within(screen.getByTestId('gateway-card-razorpay'));
    expect(razorpay.queryByLabelText('Test Client Version')).not.toBeInTheDocument();
    expect(razorpay.getByLabelText('Test Key ID')).toBeInTheDocument();
  });
});
