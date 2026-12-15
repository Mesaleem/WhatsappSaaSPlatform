import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router-dom';
import { expect, it, vi } from 'vitest';
import LeadsPage from './LeadsPage';
import leadsService from '../../services/leadsService';
import type { Lead } from '../../types/leads';

vi.mock('../../services/leadsService', () => ({ default: { list: vi.fn(), get: vi.fn() } }));
vi.mock('../../core/context/AuthContext', () => ({ useAuth: () => ({ user: {}, isSuperAdmin: () => false }) }));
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
