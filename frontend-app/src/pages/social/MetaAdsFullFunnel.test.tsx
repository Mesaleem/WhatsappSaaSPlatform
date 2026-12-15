import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi, type Mock } from 'vitest';
import MetaAdsPage from './MetaAdsPage';
import socialService from '../../services/socialService';
import adsService from '../../services/adsService';
import mediaService from '../../services/mediaService';
import type { AdAccountInfo } from '../../types/ads';
import { imageWarnings } from '../../components/social/AdCreativeSpecs';
/** 2026-12-05: adsService.list returns one page. */
const asCampaignPage = (rows: unknown[]) => ({ rows, page: 1, lastPage: 1, total: rows.length, perPage: 50 });

/**
 * 2026-12-02 (owner: "test Meta ads A to Z like Facebook shows"): objectives for leads / visits / sales /
 * awareness, a Sales ad's pixel + event, the website for a visit ad, job-title / interest targeting from Meta's
 * search, the daily estimate for the budget, grouped placements, image / video sizes and video ads.
 */

vi.mock('../../services/socialService', () => ({
  default: { listAccounts: vi.fn(), listProviders: vi.fn(), checkConnection: vi.fn(), getOAuthRedirectUrl: vi.fn(), bindAccounts: vi.fn(), disconnect: vi.fn() },
}));
vi.mock('../../services/adsService', () => ({
  default: {
    list: vi.fn(), launch: vi.fn(), pause: vi.fn(), resume: vi.fn(), account: vi.fn(), locations: vi.fn(), reachEstimate: vi.fn(),
    updateBudget: vi.fn(), updateCplThreshold: vi.fn(), leadForms: vi.fn(), targetingSearch: vi.fn(), pixels: vi.fn(),
  },
  newLaunchKey: () => 'adlaunch-test',
}));
vi.mock('../../services/aiService', () => ({ default: { generate: vi.fn() } }));
vi.mock('../../services/mediaService', () => ({ default: { upload: vi.fn() } }));
vi.mock('../../services/organicPostService', () => ({ default: { list: () => Promise.resolve([]), insightsSummary: () => Promise.reject(new Error('not mocked')), publish: vi.fn(), cancel: vi.fn(), retry: vi.fn() } }));
vi.mock('../../core/context/AuthContext', () => ({
  useAuth: () => ({
    user: { id: 1, name: 'Admin', account: { id: 7 }, platform_crm_account: null, capabilities: { ads: true, social: true } },
    isSuperAdmin: () => false,
    hasPermission: () => true,
    hasModule: () => true,
  }),
}));
vi.mock('../../core/context/TenantContext', () => ({
  useTenant: () => ({ selectedAccountId: null, selectedAccount: null, accounts: [], isLoadingAccounts: false, canSwitchClients: false, selectAccount: vi.fn() }),
}));

const social = socialService as unknown as Record<string, Mock>;
const ads = adsService as unknown as Record<string, Mock>;
const media = mediaService as unknown as Record<string, Mock>;

const adAccount = { id: 1, asset_type: 'meta_ad_account', provider_id: 'act_1', name: 'Acme Ads', avatar_url: null, health_status: 'connected', connection_status: 'connected' };
const page = { id: 2, asset_type: 'facebook_page', provider_id: 'p_1', name: 'Acme Page', avatar_url: null, health_status: 'connected', connection_status: 'connected' };
const inr: AdAccountInfo = { name: 'Acme INR', currency: 'INR', account_status: 1, account_status_label: 'active', runnable: true, amount_spent: 0, spend_cap: null, remaining_spend_cap: null, balance: 0 };

async function openWizard(user: ReturnType<typeof userEvent.setup>) {
  render(
    <MemoryRouter initialEntries={['/social/ads']}>
      <Routes>
        <Route path="/social/ads" element={<MetaAdsPage />} />
      </Routes>
    </MemoryRouter>,
  );
  await user.click(screen.getByTestId('open-paid-campaign'));
  expect(await screen.findByTestId('launch-wizard')).toBeTruthy();
  await screen.findByText('Acme INR');
}

async function basics(user: ReturnType<typeof userEvent.setup>, objective: RegExp, budget = '500') {
  await user.click(screen.getByRole('radio', { name: objective }));
  await user.type(screen.getByPlaceholderText('Spring Lead Gen Push'), 'Diwali');
  await user.type(screen.getByLabelText(/Daily Budget/), budget);
}

async function copy(user: ReturnType<typeof userEvent.setup>) {
  await user.type(screen.getByPlaceholderText('Get a Free Quote Today'), 'Big sale');
  await user.type(screen.getByPlaceholderText('Tell people why they should tap your ad…'), 'Up to 50% off');
}

beforeEach(() => {
  vi.clearAllMocks();
  ads.list.mockResolvedValue(asCampaignPage([]));
  ads.account.mockResolvedValue(inr);
  ads.locations.mockResolvedValue([]);
  ads.leadForms.mockResolvedValue([]);
  ads.pixels.mockResolvedValue([{ id: '5550001', name: 'Shop pixel', last_fired_time: '2026-12-01T10:00:00+0000', is_unavailable: false }]);
  ads.targetingSearch.mockResolvedValue([{ id: '1001', name: 'Software Engineer', audience_lower: 1000, audience_upper: 2000, path: null }]);
  ads.reachEstimate.mockResolvedValue({ users_lower_bound: 900000, users_upper_bound: 1100000, daily: { daily_reach: 4500, daily_results: 20, result_label: 'website visits (link clicks)', daily_budget: 500 } });
  ads.launch.mockResolvedValue({ message: 'Campaign launched.', data: {} });
  social.listAccounts.mockResolvedValue([adAccount, page]);
});

describe('Meta ads, A to Z', () => {
  it('offers every objective with what it is for', async () => {
    const user = userEvent.setup();
    await openWizard(user);
    const objectives = screen.getByTestId('ad-objective');
    for (const name of [/Lead Generation/, /Click to WhatsApp/, /Messages/, /Traffic \(website visits\)/, /Sales \(website purchases\)/, /Awareness/, /App promotion/, /Post engagement/, /Video views/]) {
      expect(within(objectives).getByRole('radio', { name })).toBeTruthy();
    }
    expect(within(objectives).getByText(/Send people to your website/)).toBeTruthy();
  });

  it('validates the app destination and sends only flexible media selected by the user', async () => {
    const user = userEvent.setup();
    await openWizard(user);
    await basics(user, /App promotion/);
    await user.click(screen.getByRole('button', { name: 'Next' }));
    await user.click(screen.getByRole('button', { name: 'Next' }));
    await copy(user);
    await user.selectOptions(screen.getByLabelText('Ad format'), 'flexible');
    await user.type(screen.getByLabelText(/Meta App ID/), '1234');
    const destination = screen.getByLabelText('App store URL');
    await user.click(destination);
    await user.paste('https://example.com');
    const launch = screen.getByRole('button', { name: /launch campaign/i });
    await user.click(launch);
    expect(screen.getByRole('alert')).toHaveTextContent('Google Play');
    expect(ads.launch).not.toHaveBeenCalled();
    await user.clear(destination);
    await user.paste('https://apps.apple.com/in/app/example/id12345');
    await user.click(screen.getByLabelText(/Selected assets/));
    await user.paste('video:991\nvideo:992');
    await user.click(launch);
    await waitFor(() => expect(ads.launch).toHaveBeenCalledTimes(1));
    expect(ads.launch.mock.calls[0][0]).toMatchObject({ objective: 'APP_PROMOTION', creative: {
      format: 'flexible', application_id: '1234', assets: ['video:991', 'video:992'], image_url: null, video_url: null, call_to_action: 'INSTALL_MOBILE_APP',
    } });
  });

  it('a sales ad picks the pixel and the event, a website, job titles, and shows the daily estimate', async () => {
    const user = userEvent.setup();
    await openWizard(user);
    await basics(user, /Sales/);
    const tracking = await screen.findByTestId('ad-sales-tracking');
    await waitFor(() => expect((within(tracking).getByLabelText('Meta pixel') as HTMLSelectElement).value).toBe('5550001'));
    await user.selectOptions(within(tracking).getByLabelText('Conversion event'), 'ADD_TO_CART');
    await user.click(screen.getByRole('button', { name: 'Next' }));

    // Audience: job titles from Meta's search, and the daily estimate for ₹500/day.
    await user.selectOptions(screen.getByLabelText('Targeting type'), 'work_positions');
    await user.type(screen.getByLabelText('Search detailed targeting'), 'Softw');
    await user.click(await screen.findByRole('button', { name: /Software Engineer/ }));
    expect(screen.getByRole('button', { name: 'Remove Software Engineer' })).toBeTruthy();
    const daily = await screen.findByTestId('ad-daily-estimate', {}, { timeout: 3000 });
    expect(daily).toHaveTextContent('₹500');
    expect(daily).toHaveTextContent('website visits');
    await waitFor(() => expect(ads.reachEstimate).toHaveBeenLastCalledWith(expect.anything(), [], expect.objectContaining({ objective: 'SALES', daily_budget: 500, pixel_id: '5550001', conversion_event: 'ADD_TO_CART' })));
    await user.click(screen.getByRole('button', { name: 'Next' }));

    // Creative: the website is required for a sales ad.
    await copy(user);
    await user.click(screen.getByRole('button', { name: /launch campaign/i }));
    expect(await screen.findByRole('alert')).toHaveTextContent('website address');
    await user.type(screen.getByLabelText('Website address'), 'https://shop.example.test/sale');
    await user.click(screen.getByRole('button', { name: /launch campaign/i }));

    await waitFor(() => expect(ads.launch).toHaveBeenCalledTimes(1));
    const payload = ads.launch.mock.calls[0][0];
    expect(payload).toMatchObject({ objective: 'SALES', pixel_id: '5550001', conversion_event: 'ADD_TO_CART' });
    expect(payload.creative.link_url).toBe('https://shop.example.test/sale');
    expect(payload.targeting_specs.detailed).toEqual({ work_positions: [{ id: '1001', name: 'Software Engineer' }] });
  }, 20000);

  it('placements are grouped like Facebook and include Marketplace, Explore and Audience Network', async () => {
    const user = userEvent.setup();
    await openWizard(user);
    await basics(user, /Awareness/);
    await user.click(screen.getByRole('button', { name: 'Next' }));
    await user.click(screen.getByRole('radio', { name: /Choose placements/ }));
    const placements = screen.getByTestId('ad-placements');
    for (const label of ['Feeds', 'Stories & Status', 'Reels', 'Apps and sites']) expect(within(placements).getByText(label)).toBeTruthy();
    await user.click(within(placements).getByRole('checkbox', { name: 'Facebook Marketplace' }));
    await user.click(within(placements).getByRole('checkbox', { name: 'Instagram Explore' }));
    await user.click(screen.getByRole('button', { name: 'Next' }));
    await copy(user);
    await user.click(screen.getByRole('button', { name: /launch campaign/i }));
    await waitFor(() => expect(ads.launch).toHaveBeenCalledTimes(1));
    expect(ads.launch.mock.calls[0][0].placements).toEqual(['facebook_marketplace', 'instagram_explore']);
    expect(ads.launch.mock.calls[0][0].creative.link_url).toBeNull();
  });

  it('a video ad sends the video and its cover, and shows the size guide', async () => {
    media.upload
      .mockResolvedValueOnce({ url: 'https://cdn.example.test/ad.mp4', type: 'video' })
      .mockResolvedValueOnce({ url: 'https://cdn.example.test/cover.jpg', type: 'image' });
    const user = userEvent.setup();
    await openWizard(user);
    await basics(user, /Traffic/);
    await user.click(screen.getByRole('button', { name: 'Next' }));
    await user.click(screen.getByRole('button', { name: 'Next' }));

    expect(screen.getByTestId('ad-creative-specs')).toHaveTextContent('1080 × 1920 px');
    await user.upload(screen.getByTestId('ad-media-input'), new File(['v'], 'ad.mp4', { type: 'video/mp4' }));
    await screen.findByText(/Video uploaded/);
    await user.upload(screen.getByTestId('ad-cover-input'), new File(['i'], 'cover.jpg', { type: 'image/jpeg' }));
    await screen.findByAltText('Video cover');
    await copy(user);
    await user.type(screen.getByLabelText('Website address'), 'https://shop.example.test');
    await user.click(screen.getByRole('button', { name: /launch campaign/i }));

    await waitFor(() => expect(ads.launch).toHaveBeenCalledTimes(1));
    expect(ads.launch.mock.calls[0][0].creative).toMatchObject({ video_url: 'https://cdn.example.test/ad.mp4', image_url: 'https://cdn.example.test/cover.jpg', link_url: 'https://shop.example.test' });
  });

  it('warns when an image is too small or the wrong shape for its placements', () => {
    expect(imageWarnings({ width: 400, height: 400 }, [])[0]).toContain('at least 600 px');
    expect(imageWarnings({ width: 1080, height: 1080 }, ['instagram_stories', 'facebook_reels'])[0]).toContain('9:16');
    expect(imageWarnings({ width: 1080, height: 1080 }, ['facebook_feed'])).toEqual([]);
  });
});

/** 2026-12-05 (owner) — the budget step itself shows what the money buys, like Facebook, for daily and total budgets. */
describe('Meta ads — estimate on the budget step', () => {
  const pad = (n: number) => String(n).padStart(2, '0');
  const local = (d: Date) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;

  it('typing a daily budget shows the estimated reach and results right there', async () => {
    const user = userEvent.setup();
    ads.reachEstimate.mockResolvedValue({ users_lower_bound: 900000, users_upper_bound: 1100000, daily: { daily_reach: 1200, daily_results: 4, result_label: 'leads', daily_budget: 100 } });
    await openWizard(user);
    expect(screen.getByTestId('ad-estimate-hint')).toHaveTextContent('daily budget');

    await user.type(screen.getByLabelText(/Daily Budget/), '100');
    const daily = await screen.findByTestId('ad-daily-estimate', {}, { timeout: 3000 });
    expect(daily).toHaveTextContent('₹100');
    expect(daily).toHaveTextContent('900 – 1,500'); // reach 1,200 ± 25%
    expect(daily).toHaveTextContent('leads');
    expect(screen.queryByTestId('ad-campaign-estimate')).toBeNull();
    await waitFor(() => expect(ads.reachEstimate).toHaveBeenLastCalledWith(expect.anything(), [], expect.objectContaining({ objective: 'LEAD_GENERATION', daily_budget: 100 })));
  }, 15000);

  it('a total budget is estimated per day over its dates, with a whole-campaign figure', async () => {
    const user = userEvent.setup();
    ads.reachEstimate.mockResolvedValue({ users_lower_bound: 900000, users_upper_bound: 1100000, daily: { daily_reach: 2000, daily_results: 10, result_label: 'leads', daily_budget: 200 } });
    await openWizard(user);
    await user.click(screen.getByText('Total for the campaign'));
    await user.type(screen.getByLabelText(/Total Budget/), '1000');
    expect(screen.getByTestId('ad-estimate-hint')).toHaveTextContent('end date');

    const start = new Date(Date.now() + 60 * 60 * 1000);
    const end = new Date(start.getTime() + 5 * 86_400_000);
    fireEvent.change(screen.getByLabelText(/^Start/), { target: { value: local(start) } });
    fireEvent.change(screen.getByLabelText(/^End/), { target: { value: local(end) } });

    await waitFor(() => expect(ads.reachEstimate).toHaveBeenLastCalledWith(expect.anything(), [], expect.objectContaining({ daily_budget: 200 })), { timeout: 3000 });
    const daily = await screen.findByTestId('ad-daily-estimate');
    expect(daily).toHaveTextContent('over 5 days');
    expect(screen.getByTestId('ad-campaign-estimate')).toHaveTextContent('37 – 63 leads'); // 10/day × 5 ± 25%
  }, 15000);
});
