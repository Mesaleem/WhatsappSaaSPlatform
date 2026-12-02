import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi, type Mock } from 'vitest';

import SettingsTab from '../../components/education/SettingsTab';
import { institutionWords } from '../../components/education/institutionWords';
import PublicFeePage from '../public/PublicFeePage';
import educationService from '../../services/educationService';
import type { EducationSettings, PublicFee } from '../../types/education';

/** Education phase 1 (2026-12-02): institute settings and the parents' fee page. */

vi.mock('../../services/educationService', () => ({
  default: { settings: vi.fn(), saveSettings: vi.fn(), publicFee: vi.fn() },
}));
const edu = educationService as unknown as Record<string, Mock>;

const base: EducationSettings = { institution_type: 'tuition', upi_id: null, upi_name: null, receipt_note: null };

const fee = (o: Partial<PublicFee> = {}): PublicFee => ({
  institute: 'Bright Future Coaching', institute_phone: '919800000001', student_name: 'Aarav Sharma', admission_number: 'A-12',
  fee_name: 'Tuition Fee', due_date: '2026-12-05', amount_due: '2500.00', amount_paid: '1000.00', outstanding: '1500.00', status: 'partially_paid',
  upi: { id: 'brightfuture@okhdfc', name: 'Bright Future', link: 'upi://pay?pa=brightfuture%40okhdfc&am=1500.00' },
  payments: [{ id: 7, amount: '1000.00', payment_date: '2026-12-01', payment_method: 'upi', receipt_url: 'http://api/public/fees/t/receipts/7' }],
  ...o,
});

function renderFee() {
  return render(
    <MemoryRouter initialEntries={['/fee/abc']}>
      <Routes>
        <Route path="/fee/:token" element={<PublicFeePage />} />
      </Routes>
    </MemoryRouter>,
  );
}

beforeEach(() => {
  Object.values(edu).forEach((m) => m.mockReset());
});

describe('institute wording', () => {
  it('says Batch for tuition, Class for a school and Course for a college', () => {
    expect(institutionWords('tuition').groups).toBe('Batches');
    expect(institutionWords('coaching').group).toBe('Batch');
    expect(institutionWords('school').groups).toBe('Classes');
    expect(institutionWords('college').groups).toBe('Courses');
    expect(institutionWords(undefined).groups).toBe('Batches');
  });
});

describe('education settings', () => {
  it('saves the institute type and UPI details, trimmed, and reports the result', async () => {
    const saved = { ...base, institution_type: 'school' as const, upi_id: 'brightfuture@okhdfc' };
    edu.saveSettings.mockResolvedValue({ message: 'Education settings saved.', data: saved });
    const onSaved = vi.fn();
    const onToast = vi.fn();
    const user = userEvent.setup();
    render(<SettingsTab settings={base} canManage readOnly={false} onSaved={onSaved} onToast={onToast} />);

    await user.selectOptions(screen.getByLabelText('Type of institute'), 'school');
    await user.type(screen.getByLabelText('UPI ID'), '  brightfuture@okhdfc ');
    await user.click(screen.getByRole('button', { name: 'Save settings' }));

    await waitFor(() => expect(edu.saveSettings).toHaveBeenCalledWith({ institution_type: 'school', upi_id: 'brightfuture@okhdfc', upi_name: null, receipt_note: null }));
    expect(onSaved).toHaveBeenCalledWith(saved);
    expect(onToast).toHaveBeenCalledWith('Education settings saved.');
  });

  it('is read-only without manage rights', () => {
    render(<SettingsTab settings={base} canManage={false} readOnly={false} onSaved={vi.fn()} onToast={vi.fn()} />);
    expect(screen.getByLabelText('UPI ID')).toBeDisabled();
    expect(screen.queryByRole('button', { name: 'Save settings' })).not.toBeInTheDocument();
  });
});

describe('parents fee page', () => {
  it('shows the balance, a UPI pay link and the receipts', async () => {
    edu.publicFee.mockResolvedValue(fee());
    renderFee();

    expect(await screen.findByText('Tuition Fee')).toBeInTheDocument();
    expect(edu.publicFee).toHaveBeenCalledWith('abc');
    expect(screen.getByTestId('fee-balance')).toHaveTextContent('₹1,500.00');
    expect(screen.getByRole('link', { name: /pay ₹1,500.00 with upi/i })).toHaveAttribute('href', 'upi://pay?pa=brightfuture%40okhdfc&am=1500.00');
    expect(screen.getByRole('link', { name: /receipt/i })).toHaveAttribute('href', 'http://api/public/fees/t/receipts/7');
  });

  it('says fully paid, asks to pay at the institute without UPI, and shows a bad link', async () => {
    edu.publicFee.mockResolvedValueOnce(fee({ outstanding: '0.00', amount_paid: '2500.00', status: 'paid', upi: null }));
    const { unmount } = renderFee();
    expect(await screen.findByText(/fully paid/i)).toBeInTheDocument();
    unmount();

    edu.publicFee.mockResolvedValueOnce(fee({ upi: null }));
    const second = renderFee();
    expect(await screen.findByText(/please pay at the institute or call 919800000001/i)).toBeInTheDocument();
    second.unmount();

    edu.publicFee.mockRejectedValueOnce({ isAxiosError: true, response: { status: 404, data: { message: 'This fee link is not valid.' } } });
    renderFee();
    expect(await screen.findByRole('alert')).toHaveTextContent(/not valid/i);
  });
});
