import { render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi, type Mock } from 'vitest';

import PhonePeReturnPage from './PhonePeReturnPage';
import billingService from '../../services/billingService';
import { pickOnlineGateway } from '../../components/billing/useOnlineInvoicePayment';

vi.mock('../../services/billingService', () => ({ default: { verifyPayment: vi.fn() } }));

const verify = billingService.verifyPayment as Mock;

function renderAt(url: string) {
  return render(
    <MemoryRouter initialEntries={[url]}>
      <PhonePeReturnPage />
    </MemoryRouter>,
  );
}

beforeEach(() => vi.clearAllMocks());

describe('PhonePe return page (2026-10-20)', () => {
  it('confirms the payment with the order and invoice from the URL', async () => {
    verify.mockResolvedValue({ message: 'Payment verified — quota credited.' });
    renderAt('/billing/phonepe-return?order=INV-1-ABC&invoice=42');

    expect(await screen.findByText(/Payment received/)).toBeInTheDocument();
    expect(verify).toHaveBeenCalledWith({ invoice_id: 42, phonepe_order_id: 'INV-1-ABC' });
    expect(screen.getByRole('link', { name: /go to billing/i })).toHaveAttribute('href', '/billing');
  });

  it('a link without the payment details is not sent to the server', async () => {
    renderAt('/billing/phonepe-return');

    expect(await screen.findByText(/missing the payment details/)).toBeInTheDocument();
    expect(verify).not.toHaveBeenCalled();
  });

  it('a server error (not "not confirmed yet") is shown at once', async () => {
    verify.mockRejectedValue({ response: { status: 404, data: { message: 'Invoice not found.' } } });
    renderAt('/billing/phonepe-return?order=X&invoice=7');

    expect(await screen.findByText('Invoice not found.')).toBeInTheDocument();
    expect(verify).toHaveBeenCalledTimes(1);
  });
});

describe('pickOnlineGateway', () => {
  it('offers PhonePe when it is the only gateway set up, after Razorpay and Stripe otherwise', () => {
    expect(pickOnlineGateway(['phonepe'])).toBe('phonepe');
    expect(pickOnlineGateway(['phonepe', 'razorpay'])).toBe('razorpay');
    expect(pickOnlineGateway(['manual'])).toBeNull();
  });
});
