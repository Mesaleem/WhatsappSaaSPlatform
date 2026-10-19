import { render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { describe, expect, it, vi, type Mock } from 'vitest';

import SocialReportsPage from './SocialReportsPage';
import reportsService from '../../services/reportsService';

vi.mock('../../services/reportsService', () => ({ default: { getSummary: vi.fn(), downloadPdf: vi.fn() } }));
vi.mock('../../core/context/AuthContext', () => ({
  useAuth: () => ({ user: { capabilities: { ads: true } }, isSuperAdmin: () => true }),
}));
vi.mock('../../core/context/TenantContext', () => ({ useTenant: () => ({ selectedAccountId: 1 }) }));
vi.mock('../../components/common/actionGateHooks', () => ({ useClientGate: () => ({ openPicker: vi.fn(), picker: null }) }));

describe('SocialReportsPage (2026-10-19)', () => {
  it('shows only the reason when the report is refused — no ₹0 / 0 cards that look real', async () => {
    (reportsService.getSummary as Mock).mockRejectedValue({ response: { status: 403, data: { message: 'This feature is switched off for the selected client account.' } } });

    render(
      <MemoryRouter>
        <SocialReportsPage />
      </MemoryRouter>,
    );

    expect(await screen.findByText(/switched off for the selected client account/)).toBeTruthy();
    expect(screen.queryByText('Total Ad Spend')).toBeNull();
    expect(screen.queryByText(/Daily Spend/)).toBeNull();
  });
});
