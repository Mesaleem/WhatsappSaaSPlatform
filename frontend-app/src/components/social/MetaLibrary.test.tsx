import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { expect, it, vi } from 'vitest';
import api from '../../core/api/axiosInstance';
import MetaLibrary from './MetaLibrary';

vi.mock('../../core/api/axiosInstance', () => ({ default: { get: vi.fn(), post: vi.fn() } }));

it('only submits a paid test after confirmation and uses the selected account and ads', async () => {
  vi.mocked(api.get).mockResolvedValue({ data: {
    ads: { data: [], last_page: 1 }, tests: [],
    local: [{ meta_ad_id: '123', name: 'Books' }, { meta_ad_id: '456', name: 'Video' }],
  } });
  vi.mocked(api.post).mockResolvedValue({ data: { study_id: '1' } });
  const confirm = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true);
  try {
    render(<MetaLibrary account={9} name="Book store" />);
    fireEvent.click(screen.getByText(/Campaign library/));
    fireEvent.click(await screen.findByRole('checkbox', { name: /Books/ }, { timeout: 10000 }));
    fireEvent.click(screen.getByRole('checkbox', { name: /Video/ }));
    for (const [label, value] of [['Test name', 'Spring'], ['Lifetime budget share (%)', '10'],
      ['Start', '2090-01-01T10:30'], ['End', '2090-01-07T10:30']]) {
      fireEvent.change(screen.getByLabelText(label), { target: { value } });
    }
    fireEvent.click(screen.getByText('Review paid test'));
    expect(api.post).not.toHaveBeenCalled();
    fireEvent.click(screen.getByText('Review paid test'));
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/social/ads/library/studies',
      expect.objectContaining({ confirm: true, ad_account_id: 9, ads: ['123', '456'], percent: 10 })));
  } finally { confirm.mockRestore(); }
});
