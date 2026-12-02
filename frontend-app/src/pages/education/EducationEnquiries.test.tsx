import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi, type Mock } from 'vitest';

import EnquiriesTab from '../../components/education/EnquiriesTab';
import SettingsTab from '../../components/education/SettingsTab';
import { institutionWords } from '../../components/education/institutionWords';
import PublicEnquiryPage from '../public/PublicEnquiryPage';
import educationService from '../../services/educationService';
import type { EducationEnquiry, EducationGroup } from '../../types/education';

/** Admission enquiries (2026-12-02): staff list + Admit, the settings link, and the public form. */

vi.mock('../../services/educationService', () => ({
  default: {
    listEnquiries: vi.fn(), createEnquiry: vi.fn(), admitEnquiry: vi.fn(), setEnquiryStatus: vi.fn(),
    publicEnquiryForm: vi.fn(), submitPublicEnquiry: vi.fn(), saveSettings: vi.fn(),
  },
}));
const edu = educationService as unknown as Record<string, Mock>;

const groups = [{ id: 3, name: 'Class 9 Maths', status: 'active' }] as unknown as EducationGroup[];
const enquiry = (o: Partial<EducationEnquiry> = {}): EducationEnquiry => ({
  id: 11, status: 'new', source: 'website', student_name: 'Riya Patel', parent_name: 'Meena Patel', phone_number: '919811122233', email: null,
  group_id: 3, group_name: 'Class 9 Maths', message: 'Evening batch please', student_id: null, not_converted_reason: null, created_at: '2026-12-02T10:00:00Z',
  ...o,
});
const page = (rows: EducationEnquiry[]) => ({ data: rows, current_page: 1, last_page: 1, total: rows.length, per_page: 20 });

beforeEach(() => {
  Object.values(edu).forEach((m) => m.mockReset());
});

function renderTab(canManage = true) {
  const onToast = vi.fn();
  render(<EnquiriesTab accountKey={null} groups={groups} words={institutionWords('school')} canManage={canManage} readOnly={false} onToast={onToast} />);
  return onToast;
}

describe('enquiries tab', () => {
  it('lists enquiries and admits one with the student’s own number and the enquiry’s class', async () => {
    edu.listEnquiries.mockResolvedValue(page([enquiry()]));
    edu.admitEnquiry.mockResolvedValue({ message: 'Student admitted.', data: { student_id: 5 } });
    const user = userEvent.setup();
    const onToast = renderTab();

    expect(await screen.findByText('Riya Patel')).toBeInTheDocument();
    expect(screen.getByText('Evening batch please')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Admit' }));

    const dialog = screen.getByRole('dialog', { name: 'Admit Riya Patel' });
    expect(within(dialog).getByLabelText('Class')).toHaveValue('3');
    await user.type(within(dialog).getByLabelText('Student’s mobile number'), '9811122244');
    await user.type(within(dialog).getByLabelText('Admission number'), 'BF-101');
    await user.click(within(dialog).getByRole('button', { name: /Admit student/ }));

    await waitFor(() => expect(edu.admitEnquiry).toHaveBeenCalledWith(11, expect.objectContaining({ student_phone: '9811122244', admission_number: 'BF-101', group_ids: [3] })));
    expect(onToast).toHaveBeenCalledWith('Student admitted.');
  });

  it('shows the server’s refusal inside the Admit form', async () => {
    edu.listEnquiries.mockResolvedValue(page([enquiry()]));
    edu.admitEnquiry.mockRejectedValue({ isAxiosError: true, response: { status: 422, data: { message: 'Use the student’s own number.' } } });
    const user = userEvent.setup();
    renderTab();
    await user.click(await screen.findByRole('button', { name: 'Admit' }));
    const dialog = screen.getByRole('dialog');
    await user.type(within(dialog).getByLabelText('Student’s mobile number'), '9811122233');
    await user.click(within(dialog).getByRole('button', { name: /Admit student/ }));
    expect(await within(dialog).findByRole('alert')).toBeInTheDocument();
  });

  it('marks an enquiry contacted, and hides actions for an admitted one or without manage rights', async () => {
    edu.listEnquiries.mockResolvedValue(page([enquiry(), enquiry({ id: 12, student_name: 'Kabir', status: 'converted' })]));
    edu.setEnquiryStatus.mockResolvedValue({ message: 'Enquiry updated.', data: enquiry({ status: 'contacted' }) });
    const user = userEvent.setup();
    renderTab();
    await screen.findByText('Kabir');
    expect(screen.getAllByRole('button', { name: 'Admit' })).toHaveLength(1);
    await user.click(screen.getByRole('button', { name: 'Contacted' }));
    await waitFor(() => expect(edu.setEnquiryStatus).toHaveBeenCalledWith(11, 'contacted', undefined));
  });

  it('has no actions without manage rights', async () => {
    edu.listEnquiries.mockResolvedValue(page([enquiry()]));
    renderTab(false);
    await screen.findByText('Riya Patel');
    expect(screen.queryByRole('button', { name: 'Admit' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Add enquiry/ })).not.toBeInTheDocument();
  });

  it('adds a walk-in enquiry', async () => {
    edu.listEnquiries.mockResolvedValue(page([]));
    edu.createEnquiry.mockResolvedValue({ message: 'Enquiry added.', data: enquiry() });
    const user = userEvent.setup();
    const onToast = renderTab();
    await screen.findByText('No enquiries yet.');
    await user.click(screen.getByRole('button', { name: /Add enquiry/ }));
    const dialog = screen.getByRole('dialog', { name: 'Add enquiry' });
    await user.type(within(dialog).getByLabelText('Student’s name'), 'Riya Patel');
    await user.type(within(dialog).getByLabelText('Parent’s name'), 'Meena Patel');
    await user.type(within(dialog).getByLabelText('Parent’s WhatsApp number'), '9811122233');
    await user.click(within(dialog).getByRole('button', { name: /Add enquiry/ }));
    await waitFor(() => expect(edu.createEnquiry).toHaveBeenCalledWith({ student_name: 'Riya Patel', parent_name: 'Meena Patel', phone_number: '9811122233', group_id: null, message: null }));
    expect(onToast).toHaveBeenCalledWith('Enquiry added.');
  });
});

describe('settings: enquiry form link', () => {
  it('shows the link and switches the thank-you off', async () => {
    edu.saveSettings.mockResolvedValue({ message: 'Saved.', data: {} });
    const user = userEvent.setup();
    const settings = { institution_type: 'tuition' as const, upi_id: null, upi_name: null, receipt_note: null, enquiry_auto_reply: true, enquiry_url: 'http://app/enquiry/abc' };
    render(<SettingsTab settings={settings} canManage readOnly={false} onSaved={vi.fn()} onToast={vi.fn()} />);
    expect(screen.getByLabelText('Enquiry form link')).toHaveValue('http://app/enquiry/abc');
    await user.click(screen.getByRole('checkbox', { name: /Thank the parent/ }));
    await user.click(screen.getByRole('button', { name: 'Save settings' }));
    await waitFor(() => expect(edu.saveSettings).toHaveBeenCalledWith(expect.objectContaining({ enquiry_auto_reply: false })));
  });
});

describe('public enquiry form', () => {
  const renderForm = () =>
    render(
      <MemoryRouter initialEntries={['/enquiry/tok']}>
        <Routes>
          <Route path="/enquiry/:token" element={<PublicEnquiryPage />} />
        </Routes>
      </MemoryRouter>,
    );

  it('sends the enquiry with the chosen class and thanks the parent', async () => {
    edu.publicEnquiryForm.mockResolvedValue({ institute: 'Bright Future Coaching', institution_type: 'school', groups: [{ id: 3, name: 'Class 9 Maths' }] });
    edu.submitPublicEnquiry.mockResolvedValue({ message: 'Thank you! The institute will contact you soon.' });
    const user = userEvent.setup();
    renderForm();

    expect(await screen.findByText('Bright Future Coaching')).toBeInTheDocument();
    await user.type(screen.getByLabelText('Student’s name'), 'Riya Patel');
    await user.type(screen.getByLabelText('Parent’s name'), 'Meena Patel');
    await user.type(screen.getByLabelText('Parent’s WhatsApp number'), '9811122233');
    await user.selectOptions(screen.getByLabelText('Class wanted'), '3');
    await user.click(screen.getByRole('button', { name: 'Send enquiry' }));

    await waitFor(() => expect(edu.submitPublicEnquiry).toHaveBeenCalledWith('tok', { student_name: 'Riya Patel', parent_name: 'Meena Patel', phone_number: '9811122233', group_id: 3, message: null }));
    expect(await screen.findByText('Thank you! The institute will contact you soon.')).toBeInTheDocument();
  });

  it('says so when the link is not valid', async () => {
    edu.publicEnquiryForm.mockRejectedValue({ isAxiosError: true, response: { status: 404, data: { message: 'This enquiry form is not available.' } } });
    renderForm();
    expect(await screen.findByRole('alert')).toHaveTextContent('This enquiry form is not available.');
  });
});
