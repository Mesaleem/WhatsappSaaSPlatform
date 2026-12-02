import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi, type Mock } from 'vitest';
import type { ReactElement } from 'react';

import CrmLeadsPage from './CrmLeadsPage';
import CrmContactsPage from './CrmContactsPage';
import CrmCompaniesPage from './CrmCompaniesPage';
import CrmDealsPage from './CrmDealsPage';
import CrmPaymentsPage from './sales/CrmPaymentsPage';
import CrmProductsPage from './sales/CrmProductsPage';
import LeadsPage from '../social/LeadsPage';
import axiosInstance from '../../core/api/axiosInstance';
import crmService from '../../services/crmService';
import crmSalesService from '../../services/crmSalesService';
import crmDocumentsService from '../../services/crmDocumentsService';
import leadsService from '../../services/leadsService';
import { makeContact, makeLead, paginated } from '../../test/crmFixtures';

/**
 * 2026-12-02 (owner request) — Import / Export on the CRM and Social lead lists. Export sends the
 * list's current filters to the module's /export route; Import opens the shared ImportModal with
 * the columns (required ones starred), the sample file and the module's /import route.
 */

vi.mock('../../core/api/axiosInstance', () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock('../../services/crmService', () => ({
  default: { listLeads: vi.fn(), assignees: vi.fn(), listTags: vi.fn(), listContacts: vi.fn() },
}));
vi.mock('../../services/crmSalesService', () => ({ default: { listCompanies: vi.fn(), board: vi.fn() } }));
vi.mock('../../services/crmDocumentsService', () => ({ default: { listPayments: vi.fn(), listProducts: vi.fn() } }));
vi.mock('../../services/leadsService', () => ({ default: { list: vi.fn(), show: vi.fn() } }));
vi.mock('../../core/context/AuthContext', () => ({
  useAuth: () => ({ isSuperAdmin: () => false, isReadOnly: () => false, user: { id: 1, platform_crm_account: null } }),
}));
vi.mock('../../core/context/TenantContext', () => ({
  useTenant: () => ({ selectedAccountId: null, selectedAccount: null, accounts: [], isLoadingAccounts: false, selectAccount: () => {} }),
}));

const api = axiosInstance as unknown as Record<string, Mock>;
const crm = crmService as unknown as Record<string, Mock>;
const sales = crmSalesService as unknown as Record<string, Mock>;
const docs = crmDocumentsService as unknown as Record<string, Mock>;
const social = leadsService as unknown as Record<string, Mock>;

function renderAt(url: string, path: string, element: ReactElement) {
  return render(
    <MemoryRouter initialEntries={[url]}>
      <Routes>
        <Route path={path} element={element} />
      </Routes>
    </MemoryRouter>,
  );
}

beforeEach(() => {
  api.get.mockResolvedValue({ data: new Blob(['x']), headers: { 'content-disposition': 'attachment; filename="export.csv"' } });
  api.post.mockReset();
  crm.listLeads.mockResolvedValue(paginated([makeLead({ id: 1 })]));
  crm.assignees.mockResolvedValue([]);
  crm.listTags.mockResolvedValue(paginated([]));
  crm.listContacts.mockResolvedValue(paginated([makeContact({ id: 101, name: 'Ada' })]));
  sales.listCompanies.mockResolvedValue(paginated([]));
  sales.board.mockResolvedValue([]);
  docs.listPayments.mockResolvedValue(paginated([]));
  docs.listProducts.mockResolvedValue(paginated([]));
  social.list.mockResolvedValue({ data: [], current_page: 1, last_page: 1, per_page: 15, total: 0 });
  URL.createObjectURL = vi.fn(() => 'blob:x');
  URL.revokeObjectURL = vi.fn();
  // The download link's click (jsdom cannot navigate).
  vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
});

afterEach(() => {
  vi.clearAllMocks();
  vi.restoreAllMocks();
});

async function exportAs(format: 'CSV (.csv)' | 'Excel (.xlsx)') {
  await userEvent.click(await screen.findByRole('button', { name: /export/i }));
  await userEvent.click(screen.getByRole('menuitem', { name: format }));
}

function lastGet() {
  const calls = api.get.mock.calls;
  return calls[calls.length - 1] as [string, { params: Record<string, unknown> }];
}

describe('CRM Leads', () => {
  it('exports with the list filters from the URL', async () => {
    renderAt('/crm/leads?q=Ravi&status=contacted&tags=3,5', '/crm/leads', <CrmLeadsPage />);
    await screen.findByTestId('crm-lead-row-1');

    await exportAs('Excel (.xlsx)');

    await waitFor(() => expect(api.get).toHaveBeenCalled());
    const [path, config] = lastGet();
    expect(path).toBe('/crm/leads/export');
    expect(config.params).toEqual({ search: 'Ravi', status: 'contacted', tag_ids: [3, 5], format: 'xlsx' });
  });

  it('opens the import modal with the columns, the required star, the sample and the import route', async () => {
    renderAt('/crm/leads', '/crm/leads', <CrmLeadsPage />);
    await screen.findByTestId('crm-lead-row-1');
    expect(screen.queryByLabelText('Import leads file')).toBeNull();

    await userEvent.click(screen.getByRole('button', { name: /^import$/i }));
    const modal = screen.getByTestId('import-modal');
    expect(within(modal).getByText('Import leads')).toBeTruthy();
    const phoneCell = within(modal).getByText('phone').closest('td') as HTMLElement;
    expect(phoneCell.querySelector('.text-red-500')).toBeTruthy();
    const nameCell = within(modal).getByText('name').closest('td') as HTMLElement;
    expect(nameCell.querySelector('.text-red-500')).toBeNull();

    await userEvent.click(within(modal).getByRole('button', { name: /sample csv/i }));
    await waitFor(() => expect(lastGet()[0]).toBe('/crm/leads/import-template'));
    expect(lastGet()[1].params).toEqual({ format: 'csv' });

    api.post.mockResolvedValue({ data: { message: '1 lead(s) imported, 1 row(s) need attention.', created: 1, skipped: 0, failed: 1, errors: [{ line: 3, message: 'A valid phone number is required.' }] } });
    await userEvent.upload(within(modal).getByLabelText('Import file'), new File(['name,phone\n'], 'leads.csv', { type: 'text/csv' }));
    await userEvent.click(within(modal).getByRole('button', { name: /^import$/i }));

    await waitFor(() => expect(api.post).toHaveBeenCalled());
    expect(api.post.mock.calls[0][0]).toBe('/crm/leads/import');
    expect(await within(modal).findByText(/Line 3:/)).toBeTruthy();
  });
});

describe('CRM Contacts', () => {
  it('exports the searched list and imports through the contacts routes', async () => {
    renderAt('/crm/contacts?q=Ada', '/crm/contacts', <CrmContactsPage />);
    await screen.findByText('Ada');

    await exportAs('CSV (.csv)');
    await waitFor(() => expect(api.get).toHaveBeenCalled());
    expect(lastGet()[0]).toBe('/crm/contacts/export');
    expect(lastGet()[1].params).toEqual({ search: 'Ada', format: 'csv' });

    await userEvent.click(screen.getByRole('button', { name: /^import$/i }));
    const modal = screen.getByTestId('import-modal');
    expect(within(modal).getByText('Import contacts')).toBeTruthy();
    expect((within(modal).getByText('phone').closest('td') as HTMLElement).querySelector('.text-red-500')).toBeTruthy();
    expect(within(modal).getByText('opted_out')).toBeTruthy();

    await userEvent.click(within(modal).getByRole('button', { name: /sample excel/i }));
    await waitFor(() => expect(lastGet()[0]).toBe('/crm/contacts/import-template'));

    api.post.mockResolvedValue({ data: { message: '2 contact(s) created.', created: 2, updated: 0, skipped: 0, failed: 0, errors: [] } });
    await userEvent.upload(within(modal).getByLabelText('Import file'), new File(['phone\n'], 'c.csv', { type: 'text/csv' }));
    await userEvent.click(within(modal).getByRole('button', { name: /^import$/i }));

    await waitFor(() => expect(screen.queryByTestId('import-modal')).toBeNull());
    expect(api.post.mock.calls[0][0]).toBe('/crm/contacts/import');
    expect(await screen.findByText('2 contact(s) created.')).toBeTruthy();
    expect(crm.listContacts).toHaveBeenCalledTimes(2);
  });
});

describe.each([
  ['/crm/companies', <CrmCompaniesPage key="c" />, '/crm/companies/export'],
  ['/crm/deals', <CrmDealsPage key="d" />, '/crm/deals/export'],
  ['/crm/payments', <CrmPaymentsPage key="p" />, '/crm/payments/export'],
  ['/crm/products', <CrmProductsPage key="pr" />, '/crm/products/export'],
  ['/social/leads', <LeadsPage key="s" />, '/social/leads/export'],
])('%s', (url, element, exportPath) => {
  it('has an Export menu that downloads from the module export route, and no Import', async () => {
    renderAt(url, url, element);

    await exportAs('CSV (.csv)');

    await waitFor(() => expect(api.get).toHaveBeenCalled());
    expect(lastGet()[0]).toBe(exportPath);
    expect(lastGet()[1].params).toEqual({ format: 'csv' });
    expect(screen.queryByRole('button', { name: /^import$/i })).toBeNull();
  });
});
