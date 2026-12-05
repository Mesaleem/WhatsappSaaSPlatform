import { fireEvent, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi, type Mock } from 'vitest';

import OrganicPostsPanel from './OrganicPostsPanel';
import organicPostService from '../../services/organicPostService';
import type { OrganicPost } from '../../types/organic';

/** 2026-12-05 (owner) — the Organic Posts table shows a post's image or video; a text-only post shows text only. */

vi.mock('../../services/organicPostService', () => ({
  default: { list: vi.fn(), cancel: vi.fn(), retry: vi.fn(), insightsSummary: vi.fn(), refreshInsights: vi.fn(), remove: vi.fn() },
}));

const service = organicPostService as unknown as Record<'list', Mock>;

const post = (overrides: Partial<OrganicPost> = {}): OrganicPost => ({
  id: 1, social_account_id: 1, provider: 'meta', platform: 'facebook', caption: 'Hello', media_url: null, media_type: null,
  status: 'published', external_post_id: 'PG_1', error_message: null, published_at: new Date().toISOString(), created_at: null,
  origin: 'manual', scheduled_at: null, failure_code: null, attempts: 1, next_attempt_at: null, cancelled_at: null,
  can_cancel: false, can_retry: false,
  ...overrides,
});

const IMG = 'https://example.test/WebHubs/api/media/social/social-media/1/a.jpg';
const VID = 'https://example.test/WebHubs/api/media/social/social-media/1/b.mp4';

function renderPanel() {
  return render(
    <MemoryRouter>
      <OrganicPostsPanel refreshKey={0} />
    </MemoryRouter>,
  );
}

beforeEach(() => vi.clearAllMocks());

describe('Organic Posts — media in the table', () => {
  it('a text-only post shows its caption and no thumbnail', async () => {
    service.list.mockResolvedValue([post({ caption: 'Just words' })]);
    renderPanel();
    const row = await screen.findByTestId('organic-post-1');
    expect(within(row).getByText('Just words')).toBeInTheDocument();
    expect(screen.queryByTestId('organic-post-media-1')).toBeNull();
    expect(row.querySelector('img, video')).toBeNull();
  });

  it('an image post shows the image beside the caption', async () => {
    service.list.mockResolvedValue([post({ media_url: IMG, media_type: 'image', caption: 'With a picture' })]);
    renderPanel();
    const thumb = await screen.findByTestId('organic-post-media-1');
    expect(thumb).toHaveAttribute('data-media-type', 'image');
    expect(within(thumb).getByRole('img', { name: 'Post image' })).toHaveAttribute('src', IMG);
    expect(screen.getByText('With a picture')).toBeInTheDocument();
  });

  it('a video post shows a video thumbnail, not an image', async () => {
    service.list.mockResolvedValue([post({ media_url: VID, media_type: 'video', post_format: 'reel' })]);
    renderPanel();
    const thumb = await screen.findByTestId('organic-post-media-1');
    expect(thumb).toHaveAttribute('data-media-type', 'video');
    expect(thumb.querySelector('video')).toHaveAttribute('src', VID);
    expect(thumb.querySelector('img')).toBeNull();
  });

  it('a carousel shows its first item and how many more there are', async () => {
    service.list.mockResolvedValue([post({
      post_format: 'carousel', media_url: null, media_type: null,
      media_items: [{ url: IMG, type: 'image' }, { url: VID, type: 'video' }, { url: IMG, type: 'image' }],
    })]);
    renderPanel();
    const thumb = await screen.findByTestId('organic-post-media-1');
    expect(within(thumb).getByRole('img')).toHaveAttribute('src', IMG);
    expect(within(thumb).getByText('+2')).toBeInTheDocument();
  });

  it('media that no longer loads shows a placeholder, and a post without a caption says so', async () => {
    service.list.mockResolvedValue([post({ media_url: IMG, media_type: 'image', caption: '' })]);
    renderPanel();
    const thumb = await screen.findByTestId('organic-post-media-1');
    fireEvent.error(within(thumb).getByRole('img'));
    expect(within(thumb).getByLabelText('Image not available')).toBeInTheDocument();
    expect(screen.getByText('No caption')).toBeInTheDocument();
  });
});
