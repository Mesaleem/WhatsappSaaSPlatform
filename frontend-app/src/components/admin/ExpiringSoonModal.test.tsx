import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import ExpiringSoonModal from './ExpiringSoonModal';
import accountService from '../../services/accountService';

vi.mock('../../services/accountService', () => ({
  default: { expiringSoon: vi.fn(), get: vi.fn() },
}));

const row = (id: number) => ({
  account_id: id,
  company_name: `Client ${id}`,
  plan_label: 'Subscription (META)',
  expires_at: '2026-12-05T00:00:00Z',
  days_remaining: 3,
});

const pageOf = (page: number, total = 60, perPage = 25) => ({
  data: Array.from({ length: Math.min(perPage, total - (page - 1) * perPage) }, (_, i) => row((page - 1) * perPage + i + 1)),
  current_page: page,
  last_page: Math.ceil(total / perPage),
  total,
  per_page: perPage,
});

describe('ExpiringSoonModal (paginated)', () => {
  beforeEach(() => {
    vi.mocked(accountService.expiringSoon).mockReset();
    vi.mocked(accountService.expiringSoon).mockImplementation((p = {}) => Promise.resolve(pageOf(p.page ?? 1)) as never);
  });

  it('loads one page, shows the total and moves to the next page', async () => {
    render(<ExpiringSoonModal onClose={() => {}} />);
    expect(await screen.findByText('Client 1')).toBeInTheDocument();
    expect(accountService.expiringSoon).toHaveBeenCalledWith({ page: 1, per_page: 25, search: undefined });
    expect(screen.queryByText('Client 26')).not.toBeInTheDocument();
    expect(screen.getByText('60')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: /next/i }));
    expect(await screen.findByText('Client 26')).toBeInTheDocument();
    expect(accountService.expiringSoon).toHaveBeenLastCalledWith({ page: 2, per_page: 25, search: undefined });
  });

  it('searches by client name from page 1', async () => {
    render(<ExpiringSoonModal onClose={() => {}} />);
    await screen.findByText('Client 1');
    fireEvent.change(screen.getByLabelText('Search client name'), { target: { value: 'Acme' } });
    await waitFor(() => expect(accountService.expiringSoon).toHaveBeenLastCalledWith({ page: 1, per_page: 25, search: 'Acme' }));
  });
});
