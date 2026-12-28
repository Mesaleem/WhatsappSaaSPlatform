import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router-dom';
import { expect, it, vi } from 'vitest';
import LeadsPage from './LeadsPage';
import leadsService from '../../services/leadsService';
import mediaService from '../../services/mediaService';
import type { Lead } from '../../types/leads';

vi.mock('../../services/leadsService', () => ({ default: { list: vi.fn(), get: vi.fn(), previewFollowUp: vi.fn(), sendFollowUp: vi.fn(), followUps: vi.fn(), controlFollowUp: vi.fn() } }));
vi.mock('../../services/mediaService', () => ({ default: { upload: vi.fn() } }));
const hasPermission = vi.fn((_permission: string) => true);
vi.mock('../../core/context/AuthContext', () => ({ useAuth: () => ({ user: { account: { current_subscription: { engine_type: 'qr' } } }, isSuperAdmin: () => false, hasPermission }) }));
vi.mock('../../core/context/TenantContext', () => ({ useTenant: () => ({ selectedAccountId: null }) }));
vi.mock('../../components/common/actionGateHooks', () => ({ useClientGate: () => ({ picker: null }) }));

it('shows the original ad beside its source, keeps unmatched submissions and shows the campaign in details', async () => {
  const user = userEvent.setup();
  const lead: Lead = {
    id: 12, lead_name: 'First customer', platform: 'facebook', ad_id: '120252625572270544',
    campaign_name: 'Store visits', ad_name: 'Store visits - Ad', form_id: 'shared',
    lead_phone: null, lead_email: null, tenant_notify_error: null, tenant_notified_at: null,
    lead_welcomed_at: null, lead_welcome_error: null, created_at: null,
  };
  vi.mocked(leadsService.list).mockResolvedValue({
    current_page: 1, last_page: 1, per_page: 15, total: 3,
    data: [lead, { ...lead, id: 13, lead_name: 'Second customer', ad_id: '645', ad_name: null, campaign_name: null },
      { ...lead, id: 14, lead_name: 'Third customer', ad_id: null, ad_name: null, campaign_name: null }],
  });
  vi.mocked(leadsService.get).mockResolvedValue({ ...lead, raw_field_data: null });
  render(<MemoryRouter><LeadsPage /></MemoryRouter>);
  const row = await screen.findByRole('row', { name: /First customer/ });
  expect(screen.getByRole('link', { name: 'Lead assignment & alerts' })).toHaveAttribute('href', '/crm/lead-settings');
  expect(screen.getByRole('columnheader', { name: 'Owner WhatsApp alert' })).toBeInTheDocument();
  expect(screen.getByRole('columnheader', { name: 'Customer WhatsApp welcome' })).toBeInTheDocument();
  expect(within(row).getByText('Store visits - Ad')).toBeTruthy();
  expect(within(row).getByText('Ad ID 120252625572270544')).toBeTruthy();
  expect(screen.getByText('Ad ID 645')).toBeTruthy();
  expect(screen.getByText('Ad ID unavailable')).toBeTruthy();
  expect(screen.getAllByText('Store visits - Ad')).toHaveLength(1);
  await user.click(row);
  expect(await screen.findByText('Store visits')).toBeTruthy();
  expect(screen.getAllByText('Store visits - Ad')).toHaveLength(2);
  expect(leadsService.get).toHaveBeenCalledWith(12);
});

it('hides account-wide lead settings for a member with limited CRM access', async () => {
  hasPermission.mockImplementation(p => p !== 'view-all-crm');
  vi.mocked(leadsService.list).mockResolvedValue({ current_page: 1, last_page: 1, per_page: 15, total: 0, data: [] });
  render(<MemoryRouter><LeadsPage /></MemoryRouter>);
  await screen.findByText('No leads received yet.');
  expect(screen.queryByRole('link', { name: 'Lead assignment & alerts' })).not.toBeInTheDocument();
  hasPermission.mockReset();
});

it('previews every filtered page or only checked leads and queues only after explicit confirmation', async () => {
  const user = userEvent.setup();
  vi.mocked(leadsService.list).mockResolvedValue({ current_page: 1, last_page: 2, per_page: 15, total: 16,
    data: [{ id: 4, lead_phone: '919800000002', lead_name: 'Alex', platform: 'facebook' } as Lead] });
  vi.mocked(leadsService.previewFollowUp).mockResolvedValueOnce({ count: 0, token: 'first', sender: '919800000001' })
    .mockResolvedValue({ count: 1, token: 'next', sender: '919800000001' });
  vi.mocked(leadsService.sendFollowUp).mockResolvedValue({ count: 1, batch_id: 11 });
  vi.mocked(mediaService.upload).mockResolvedValue({ type: 'image', url: 'https://example.test/api/media/social/social-media/1/test.jpg',
    path: 'social-media/1/test.jpg', mime: 'image/jpeg', size: 10 });
  render(<MemoryRouter><LeadsPage /></MemoryRouter>);
  await user.click(await screen.findByLabelText('Select all 16 matching leads'));
  await user.click(screen.getByRole('button', { name: /review whatsapp/i }));
  expect(await screen.findByText(/0 eligible numbers/)).toBeInTheDocument();
  expect(leadsService.previewFollowUp).toHaveBeenCalledWith(expect.objectContaining({ audience: 'all' }));
  expect(screen.getByText('Send to 0 on WhatsApp')).toBeDisabled();
  await user.click(screen.getByText('Cancel'));
  await user.click(screen.getByLabelText('Select Alex'));
  await user.click(screen.getByRole('button', { name: /review whatsapp/i }));
  await screen.findByText(/1 eligible number/);
  await user.type(screen.getByLabelText('Message'), 'New offer');
  await user.upload(screen.getByLabelText(/Add photo/), new File(['data'], 'photo.jpg', { type: 'image/jpeg' }));
  await screen.findByAltText('Follow-up photo');
  expect(leadsService.sendFollowUp).not.toHaveBeenCalled();
  await user.click(screen.getByText('Send to 1 on WhatsApp'));
  expect(leadsService.sendFollowUp).toHaveBeenCalledWith(expect.objectContaining({ audience: 'selected', ids: [4] }), 'next', 'New offer', 'social-media/1/test.jpg');
  expect(await screen.findByText(/batch #11/)).toBeInTheDocument();
  await user.click(screen.getByText('Done'));
  const batch = { id: 11, status: 'running', title: 'New offer', total: 1, sent_count: 0, failed_count: 0, skipped: 0 };
  vi.mocked(leadsService.followUps).mockResolvedValueOnce([batch]).mockResolvedValue([{ ...batch, status: 'paused' }]);
  await user.click(screen.getByText('WhatsApp follow-up history'));
  await user.click(await screen.findByRole('button', { name: 'Pause' }));
  expect(leadsService.controlFollowUp).toHaveBeenCalledWith(11, 'pause');
  expect(await screen.findByRole('button', { name: 'Resume' })).toBeInTheDocument();
});
