import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi, type Mock } from 'vitest';

import OrganicPostsPanel from './OrganicPostsPanel';
import organicPostService from '../../services/organicPostService';
import type { OrganicPost } from '../../types/organic';

/** 2026-12-03 — deleting an organic post from the Organic Posts panel. */

vi.mock('../../services/organicPostService', () => ({
  default: { list: vi.fn(), cancel: vi.fn(), retry: vi.fn(), remove: vi.fn(), insightsSummary: vi.fn(), refreshInsights: vi.fn() },
}));

const service = organicPostService as unknown as Record<'list' | 'remove', Mock>;

const post = (overrides: Partial<OrganicPost> = {}): OrganicPost => ({
  id: 1, social_account_id: 1, provider: 'meta', platform: 'facebook', caption: 'Hi Team', media_url: null, media_type: null,
  status: 'published', external_post_id: 'PG_1', error_message: null, published_at: new Date().toISOString(), created_at: null,
  origin: 'manual', scheduled_at: null, failure_code: null, attempts: 1, next_attempt_at: null, cancelled_at: null,
  can_cancel: false, can_retry: false,
  ...overrides,
});

const renderPanel = () => render(<MemoryRouter><OrganicPostsPanel refreshKey={0} /></MemoryRouter>);

beforeEach(() => vi.clearAllMocks());

describe('Organic Posts panel — delete', () => {
  it('asks first, then deletes a Facebook post and shows what happened', async () => {
    service.list.mockResolvedValue([post(), post({ id: 2, caption: 'Keep me' })]);
    service.remove.mockResolvedValue({ deleted: true, removed_from_platform: true, message: 'The post was deleted from Facebook and WapHub.' });
    renderPanel();

    const row = await screen.findByTestId('organic-post-1');
    await userEvent.click(within(row).getByRole('button', { name: /Delete post/ }));
    expect(screen.getByText(/deleted from your Facebook Page and from WapHub/)).toBeInTheDocument();
    expect(service.remove).not.toHaveBeenCalled();

    await userEvent.click(screen.getByRole('button', { name: 'Delete' }));

    expect(await screen.findByText('The post was deleted from Facebook and WapHub.')).toBeInTheDocument();
    expect(service.remove).toHaveBeenCalledWith(1);
    expect(screen.queryByTestId('organic-post-1')).not.toBeInTheDocument();
    expect(screen.getByTestId('organic-post-2')).toBeInTheDocument();
  });

  it('warns that Instagram posts are removed from WapHub only, and hides Delete while publishing', async () => {
    service.list.mockResolvedValue([post({ platform: 'instagram' }), post({ id: 3, status: 'publishing' })]);
    renderPanel();

    await userEvent.click(within(await screen.findByTestId('organic-post-1')).getByRole('button', { name: /Delete post/ }));
    expect(screen.getByText(/Instagram does not let apps delete posts/)).toBeInTheDocument();
    expect(within(screen.getByTestId('organic-post-3')).queryByRole('button', { name: /Delete post/ })).not.toBeInTheDocument();
  });

  it('keeps the post and shows the error when the delete is refused', async () => {
    service.list.mockResolvedValue([post()]);
    service.remove.mockRejectedValue({ isAxiosError: true, response: { status: 422, data: { message: 'Facebook did not allow deleting this post.' } } });
    renderPanel();

    await userEvent.click(within(await screen.findByTestId('organic-post-1')).getByRole('button', { name: /Delete post/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Delete' }));

    expect(await screen.findByText('Facebook did not allow deleting this post.')).toBeInTheDocument();
    expect(screen.getByTestId('organic-post-1')).toBeInTheDocument();
  });
});
