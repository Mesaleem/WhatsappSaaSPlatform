import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi, type Mock } from 'vitest';
import MetaAdsPage from './MetaAdsPage';
import socialService from '../../services/socialService';
import adsService from '../../services/adsService';
import aiService from '../../services/aiService';
import mediaService from '../../services/mediaService';
import leadsService from '../../services/leadsService';
vi.mock('../../services/leadsService', () => ({ default: { previewFollowUp: vi.fn(), sendFollowUp: vi.fn() } }));
import { matchArea, matchInterest, nextStart } from '../../components/social/CampaignAssistant';
import type { AdAccountInfo, AdAssets, AdCampaignDraft } from '../../types/ads';

/**
 * 2026-12-13 (owner): choose the ad account and Facebook Page when several are connected,
 * and save the launch form as a draft to launch later.
 */

vi.mock('../../services/socialService', () => ({
  default: { listAccounts: vi.fn(), listProviders: vi.fn(), checkConnection: vi.fn(), getOAuthRedirectUrl: vi.fn(), bindAccounts: vi.fn(), disconnect: vi.fn() },
}));
vi.mock('../../services/adsService', () => ({
  default: {
    list: vi.fn(), launch: vi.fn(), pause: vi.fn(), resume: vi.fn(), account: vi.fn(), assets: vi.fn(), leadForms: vi.fn(), locations: vi.fn(), opportunities: vi.fn(), delivery: vi.fn(),
    publishLanding: vi.fn(), landingPages: vi.fn(), unpublishLanding: vi.fn(), pageSetup: vi.fn(), publishForm: vi.fn(), targetingSearch: vi.fn(),
    reachEstimate: vi.fn(), updateBudget: vi.fn(), updateCplThreshold: vi.fn(), drafts: vi.fn(), draft: vi.fn(), saveDraft: vi.fn(), deleteDraft: vi.fn(),
  },
  newLaunchKey: () => 'adlaunch-test',
}));
vi.mock('../../services/aiService', () => ({ default: { generate: vi.fn(), autofill: vi.fn(), campaign: vi.fn() } }));
vi.mock('../../services/mediaService', () => ({ default: { upload: vi.fn() } }));
vi.mock('../../services/organicPostService', () => ({ default: { list: () => Promise.resolve([]), insightsSummary: () => Promise.reject(new Error('not mocked')), publish: vi.fn(), cancel: vi.fn(), retry: vi.fn() } }));
vi.mock('../../core/context/AuthContext', () => ({
  useAuth: () => ({
    user: { id: 1, name: 'Admin', account: { id: 7, current_subscription: { engine_type: 'qr' } }, platform_crm_account: null, capabilities: { ads: true, social: true, crm: true } },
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

const info = (name: string): AdAccountInfo => ({ name, currency: 'INR', account_status: 1, account_status_label: 'active', runnable: true, amount_spent: 0, spend_cap: null, remaining_spend_cap: null, balance: 0 });
const assets: AdAssets = {
  ad_accounts: [
    { id: 11, name: 'Surendra Prajapati', provider_id: 'act_111', health_status: 'connected' },
    { id: 12, name: 'KGF', provider_id: 'act_222', health_status: 'connected' },
  ],
  pages: [
    { id: 21, name: 'Santosh Interior', provider_id: 'p1', health_status: 'connected' },
    { id: 22, name: 'PR Property', provider_id: 'p2', health_status: 'connected' },
  ],
};

function renderPage() {
  return render(
    <MemoryRouter initialEntries={['/social/ads']}>
      <Routes>
        <Route path="/social/ads" element={<MetaAdsPage />} />
      </Routes>
    </MemoryRouter>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  ads.list.mockResolvedValue({ rows: [], page: 1, lastPage: 1, total: 0, perPage: 50 });
  ads.account.mockImplementation((id?: number) => Promise.resolve(info(id === 12 ? 'KGF' : 'Surendra Prajapati')));
  ads.assets.mockResolvedValue(assets);
  ads.pageSetup.mockResolvedValue({ leadgen_tos_accepted: true, has_whatsapp_business_number: false });
  ads.leadForms.mockImplementation((pageId?: number) => Promise.resolve(pageId === 22 ? [{ id: '900', name: 'PR form', status: 'ACTIVE' }] : [{ id: '800', name: 'Santosh form', status: 'ACTIVE' }]));
  ads.locations.mockResolvedValue([]);
  ads.targetingSearch.mockResolvedValue([]);
  ads.reachEstimate.mockResolvedValue(null);
  ads.launch.mockResolvedValue({ message: 'Campaign launched.', data: {} });
  ads.drafts.mockResolvedValue([]);
  social.listAccounts.mockResolvedValue([
    { id: 11, asset_type: 'meta_ad_account', provider_id: 'act_111', name: 'Surendra Prajapati', avatar_url: null, health_status: 'connected', connection_status: 'connected' },
    { id: 21, asset_type: 'facebook_page', provider_id: 'p1', name: 'Santosh Interior', avatar_url: null, health_status: 'connected', connection_status: 'connected' },
  ]);
});

describe('Campaign from a brief', () => {
  it('keeps the compact setup editable and reveals required lifetime dates in either mode', async () => {
    const user = userEvent.setup();
    renderPage();
    await user.click(screen.getByTestId('open-paid-campaign'));
    await screen.findByTestId('ad-asset-pickers');
    const objective = screen.getByText('Campaign objective').closest('details')!;
    const schedule = screen.getByText('Schedule & auto-pause').closest('details')!;
    expect(objective.open).toBe(false);
    expect(schedule.open).toBe(false);
    await user.click(screen.getByText('Change'));
    expect(objective.open).toBe(true);
    await user.click(within(objective).getByRole('radio', { name: /Traffic \(website visits\)/ }));
    expect(objective.open).toBe(false);
    expect(objective.querySelector('summary')).toHaveTextContent('Traffic (website visits)');
    await user.type(screen.getByLabelText(/Campaign Name/), 'New enquiries');
    await user.click(screen.getByText('Create with AI'));
    await user.click(screen.getByRole('radio', { name: /Total for the campaign/ }));
    expect(schedule.open).toBe(true);
    await user.click(screen.getByText('Manual setup'));
    expect(screen.getByLabelText(/Campaign Name/)).toHaveValue('New enquiries');
    expect(schedule.open).toBe(true);
    expect(ads.launch).not.toHaveBeenCalled();
  });

  it('uses the selected account, resolves only exact Meta matches and drafts an editable form without publishing', async () => {
    const user = userEvent.setup();
    vi.mocked(mediaService.upload).mockResolvedValue({ type: 'image', url: 'https://example.org/creative.jpg',
      path: 'social-media/7/photo.jpg', mime: 'image/jpeg', size: 100 });
    vi.mocked(aiService.campaign).mockResolvedValue({ provider: 'openai', draft: {
      business_name: 'Meridian', industry: 'Housing', campaign_name: 'Meridian homes',
      interests: ['Apartment (property)', 'Real Estate', 'Property finder'],
      areas: [{ name: 'Sion', country_code: 'IN', region: 'Maharashtra' }, { name: 'Matunga', country_code: 'IN' }],
      start_time: '19:30', rationale: 'Try evenings', headline: 'Explore homes in Sion',
      primary_text: 'Compare layouts and request a visit.', button: 'LEARN_MORE',
      form: { name: 'Meridian enquiries', intro: 'Plan a visit', description: 'We will call to arrange a time.',
        thanks: 'Thank you', questions: [{ label: 'Preferred layout?', options: ['2 BHK', '3 BHK'] }] },
    } });
    ads.targetingSearch.mockImplementation(async (_category: string, term: string) => {
      if (term === 'Property finder') throw new Error('Search unavailable');
      return term === 'Real Estate' ? [{ id: '44', name: 'Real Estate (band)' }, { id: '55', name: 'Real estate investing' }]
        : [{ id: '33', name: 'Apartment (property)', path: 'Interests > Housing' }];
    });
    ads.locations.mockImplementation(async (q: string) => q === 'Sion' ? [
      { key: '1', name: 'Sion', type: 'city', country_code: 'CH' },
      { key: '2', name: 'Sion', type: 'neighborhood', country_code: 'IN', region: 'Maharashtra' },
    ] : []);
    renderPage();
    await user.click(screen.getByTestId('open-paid-campaign'));
    await screen.findByTestId('ad-asset-pickers');
    await user.click(screen.getByText('Create with AI'));
    await user.selectOptions(screen.getByLabelText('Ad account'), '12');
    await user.selectOptions(screen.getByLabelText('Facebook Page'), '22');
    await user.upload(screen.getByLabelText(/Ad photo/), new File(['test'], 'poster.jpg', { type: 'image/jpeg' }));
    await user.type(screen.getByLabelText(/Client brief/), 'Meridian homes in Sion https://example.org/homes https://example.org/privacy');
    await user.click(screen.getByText('Autofill campaign'));
    expect(await screen.findByDisplayValue('Meridian homes')).toBeTruthy();
    expect(aiService.campaign).toHaveBeenCalledWith(expect.objectContaining({ include_form: true, image_path: 'social-media/7/photo.jpg' }));
    expect(screen.getByLabelText('Ad account')).toHaveValue('12');
    expect(screen.getByLabelText(/Daily Budget/)).toHaveValue(null);
    await user.type(screen.getByLabelText(/Daily Budget/), '100');
    await user.click(screen.getByRole('button', { name: 'Next' }));
    expect(await screen.findByText(/Sion/)).toBeTruthy();
    expect(screen.getByLabelText('Remove Apartment (property)')).toBeTruthy();
    expect(screen.queryByLabelText('Remove Real Estate (band)')).toBeNull();
    expect(screen.getByRole('button', { name: 'Property finder' })).toBeTruthy();
    await user.click(screen.getByRole('button', { name: 'Real Estate' }));
    await user.click(await screen.findByRole('button', { name: 'Real estate investing' }));
    expect(screen.getByLabelText('Remove Real estate investing')).toBeTruthy();
    await waitFor(() => expect(ads.reachEstimate.mock.calls.some(([spec]) =>
      JSON.stringify(spec.detailed?.interests) === JSON.stringify([{ id: '33', name: 'Apartment (property)' }, { id: '55', name: 'Real estate investing' }])
    )).toBe(true), { timeout: 2500 });
    await user.click(screen.getByRole('button', { name: 'Next' }));
    expect(await screen.findByDisplayValue('Meridian enquiries')).toBeTruthy();
    expect(screen.getByDisplayValue('https://example.org/homes')).toBeTruthy();
    expect(screen.getByDisplayValue('https://example.org/privacy')).toBeTruthy();
    expect(screen.getByDisplayValue('Explore homes in Sion')).toBeTruthy();
    expect(ads.publishForm).not.toHaveBeenCalled();
    expect(ads.launch).not.toHaveBeenCalled();
  });

  it('keeps form creation optional and leaves unknown areas for manual selection', async () => {
    const user = userEvent.setup();
    vi.mocked(aiService.campaign).mockResolvedValue({ provider: 'openai', draft: {
      business_name: 'City School', industry: 'Education', campaign_name: 'Course enquiries',
      areas: [], start_time: '09:00', rationale: 'Test mornings', headline: 'Compare courses',
      primary_text: 'Request our course timetable.', button: 'LEARN_MORE',
    } });
    renderPage();
    await user.click(screen.getByTestId('open-paid-campaign'));
    await screen.findByTestId('ad-asset-pickers');
    await user.click(screen.getByText('Create with AI'));
    await user.click(screen.getByLabelText(/Draft a new Instant Form/));
    await user.type(screen.getByLabelText(/Client brief/), 'Course timetable');
    await user.click(screen.getByText('Autofill campaign'));
    await screen.findByDisplayValue('Course enquiries');
    expect(aiService.campaign).toHaveBeenCalledWith(expect.objectContaining({ include_form: false }));
    expect(screen.getByText(/Choose locations in step 2/)).toBeTruthy();
    expect(ads.targetingSearch).toHaveBeenCalledWith('interests', 'Education');
    expect(ads.locations).not.toHaveBeenCalled();
    expect(ads.publishForm).not.toHaveBeenCalled();
  });

  it('only accepts a single exact Meta interest ID and preserves category qualifiers', () => {
    const item = { id: '123', name: 'Online learning' };
    expect(matchInterest('ONLINE  learning', [item, item])).toEqual(item);
    expect(matchInterest('Online learning', [item, { ...item, id: '456' }])).toBeUndefined();
    expect(matchInterest('Online learning', [{ ...item, id: 'ai-id' }])).toBeUndefined();
    expect(matchInterest('Real estate', [{ id: '12', name: 'Real Estate (band)' }])).toBeUndefined();
  });

  it('avoids ambiguous cities and rolls a past time forward', () => {
    const place = { name: 'Springfield', country_code: 'US' };
    expect(matchArea(place, [{ ...place, key: '1', type: 'city' }, { ...place, key: '2', type: 'city' }])).toBeUndefined();
    expect(nextStart('15:00', new Date(2026, 11, 31, 15, 10))).toBe('2027-01-01T15:00');
  });
});

describe('Ad account and Page pickers', () => {
  it('separates the prepaid spending limit from the actual billing link for the selected account', async () => {
    const user = userEvent.setup();
    ads.account.mockImplementation((id?: number) => Promise.resolve(id === 12 ? {
      ...info('KGF'), spend_cap: 84.74, remaining_spend_cap: 84.74, is_prepay_account: true, provider_id: 'act_222',
      available_funds_display: '₹99.99 INR',
    } : info('Default')));
    renderPage();
    await user.click(screen.getByTestId('open-paid-campaign'));
    await screen.findByTestId('ad-asset-pickers');
    await user.selectOptions(screen.getByLabelText('Ad account'), '12');
    const card = within(screen.getByTestId('ad-account-info'));
    expect(await card.findByText('Prepaid ad account')).toBeTruthy();
    expect(card.getByText('Available funds').parentNode?.textContent).toContain('₹99.99 INR');
    expect(card.getByText('Remaining spending limit').parentNode?.textContent).toContain('₹84.74');
    expect(card.getByText('Unpaid bill').parentNode?.textContent).toContain('₹0.00');
    expect(card.getByText('Check available funds in Meta').getAttribute('href')).toContain('asset_id=222');
    ads.account.mockResolvedValueOnce({ ...info('KGF'), is_prepay_account: true, remaining_spend_cap: 84.74 });
    await user.click(card.getByText('Refresh account status'));
    expect((await card.findByText('Check in Meta')).getAttribute('href')).toContain('asset_id=222');
    expect(card.queryByText('₹99.99 INR')).toBeNull();
    expect(card.getByText('Available funds').parentNode?.textContent).not.toContain('₹84.74');
  });

  it('uses period totals for a paused lead campaign even when today is zero', async () => {
    ads.list.mockResolvedValue({ rows: [{
      id: 8, name: 'Paused launch', status: 'PAUSED', objective: 'LEAD_GENERATION', ad_account_id: 12,
      currency: 'INR', daily_budget: 100, last_checked_at: new Date().toISOString(), spend: 0,
      leads: 0, crm_leads: 12, impressions: 0, cpl: null,
      report: { from: '2026-11-18', to: '2026-12-17', refreshed_at: new Date().toISOString(), leads: 17, spend: 127.11, impressions: 1091 },
    }], page: 1, lastPage: 1, total: 1, perPage: 50 });
    ads.delivery.mockResolvedValue([]);
    renderPage();
    await screen.findByText('₹127.11');
    expect(screen.getByText('12 CRM leads · all time')).toBeTruthy();
    expect(screen.getByText('Meta leads · 17')).toBeTruthy();
    expect(screen.getByText('₹7.48')).toBeTruthy();
    expect(screen.getByText(/1,091 impressions/)).toBeTruthy();
  });

  it('shows matched CRM leads during delivery failure and calculates cost from Meta results alone', async () => {
    const user = userEvent.setup();
    ads.list.mockResolvedValue({ rows: [{
      id: 8, name: 'Local launch', status: 'ACTIVE', objective: 'LEAD_GENERATION', ad_account_id: 12,
      currency: 'INR', daily_budget: 100, cpl_threshold: 99, last_checked_at: null, spend: 0,
      leads: 0, crm_leads: 5, impressions: 0, cpl: null,
    }], page: 1, lastPage: 1, total: 1, perPage: 50 });
    ads.opportunities.mockResolvedValue({ score: 52, suggestions: [], checked_at: new Date().toISOString() });
    const row = { campaign_id: 8, ad_id: '123', ad_account: 'act_222', crm_leads: 5 };
    ads.delivery.mockResolvedValueOnce([{ ...row, error: 'permission', snapshot: null }])
      .mockResolvedValueOnce([{ ...row, crm_leads: 6, error: null, snapshot: {
        status: 'ACTIVE', checked_at: new Date().toISOString(), report_date: '2026-12-15',
        issues: [], impressions: 900, spend: 72.5, leads: 2,
      } }]);
    renderPage();
    await screen.findByText(/Meta denied access/);
    expect(screen.getByText('5 CRM leads · all time')).toBeTruthy();
    expect(screen.getByText('Sync pending')).toBeTruthy();
    expect(screen.getByLabelText('Account for recommendations')).toHaveValue('12');
    await user.click(screen.getByText('Refresh delivery'));
    await screen.findByText('6 CRM leads · all time');
    expect(screen.getByText('Meta ad leads · 2')).toBeTruthy();
    expect(screen.getByText('₹36.25')).toBeTruthy();
    expect(ads.launch).not.toHaveBeenCalled();
    expect(ads.pause).not.toHaveBeenCalled();
  });

  it('restores an unfinished form and intent with the client Page after saving', async () => {
    const user = userEvent.setup();
    const draft = { id: 5, name: 'Demo', updated_at: '2026-12-15T08:00:00Z' };
    ads.drafts.mockResolvedValue([draft]);
    ads.draft.mockResolvedValue({ ...draft, form: {
      campaign_name: draft.name, daily_budget: '100', facebook_page_id: 22, ai_intent: 'Schedule a demo or trial',
      instant_draft: { name: 'Trial', locale: 'EN_GB', mode: 'volume', otp: 'NOT_ENABLED', email: 'personal',
        privacy_url: null, questions: [{ label: 'Which day?', options: ['Monday', 'Tuesday'] }] },
    } });
    renderPage();
    await user.click(await screen.findByRole('button', { name: 'Continue' }));
    await screen.findByTestId('ad-asset-pickers');
    await user.click(screen.getByRole('button', { name: 'Next' }));
    await user.click(screen.getByRole('button', { name: 'Next' }));
    expect(await screen.findByDisplayValue('Which day?')).toBeTruthy();
    expect(screen.getByDisplayValue('Schedule a demo or trial')).toBeTruthy();
    expect(ads.publishForm).not.toHaveBeenCalled();
  });

  it('shows account-specific recommendations and uses the provider ID for funding', async () => {
    const user = userEvent.setup();
    ads.opportunities.mockImplementation(async (id: number) => ({ score: id === 12 ? 52 : 0,
      checked_at: '2026-12-15T07:00:00Z', suggestions: [{ title: 'Try music', points: 2 }] }));
    renderPage();
    await screen.findByText('0 / 100');
    await user.selectOptions(screen.getByLabelText('Account for recommendations'), '12');
    await screen.findByText('52 / 100');
    await user.click(screen.getByText(/View recommendations/));
    expect(screen.getByText('Try music')).toBeTruthy();
    await user.click(screen.getByText('Refresh score'));
    await waitFor(() => expect(ads.opportunities).toHaveBeenCalledWith(12, true));
    await user.click(screen.getByTestId('open-paid-campaign'));
    await screen.findByTestId('ad-asset-pickers');
    await user.selectOptions(screen.getByLabelText('Ad account'), '12');
    expect(screen.getByText('Add funds in Meta').getAttribute('href')).toContain('asset_id=222');
    expect(ads.launch).not.toHaveBeenCalled();
  });

  it('applies an appointment draft only on approval and keeps the selected fields and policy', async () => {
    const user = userEvent.setup();
    vi.mocked(aiService.autofill).mockResolvedValue({ provider: 'openai', draft: {
      headline: 'Book a haircut', primary_text: 'Get in touch to request a slot.', button: 'CONTACT_US',
      form: { name: 'Salon appointment', intro: 'Plan a haircut', description: 'We will call to arrange a time.',
        thanks: 'Thank you', questions: [{ label: 'Preferred time?', options: ['Morning', 'Evening'] }] },
    } });
    renderPage();
    await user.click(screen.getByTestId('open-paid-campaign'));
    await screen.findByTestId('ad-asset-pickers');
    await user.type(screen.getByPlaceholderText('Spring Lead Gen Push'), 'Haircuts');
    await user.type(screen.getByLabelText(/Daily Budget/), '100');
    await user.click(screen.getByRole('button', { name: 'Next' }));
    await user.click(screen.getByRole('button', { name: 'Next' }));
    await user.click(await screen.findByText('+ Create instant form'));
    await user.click(screen.getByText(/More contact and business fields/));
    await user.click(screen.getByLabelText('Company name'));
    await user.type(screen.getByPlaceholderText('https://yourbusiness.com/privacy'), 'https://example.org/privacy');
    await user.type(screen.getByLabelText(/Business \/ Product Name/), 'Cuts');
    await user.type(screen.getByLabelText(/Target Industry/), 'Salon');
    await user.selectOptions(screen.getByLabelText(/Desired action/), 'Request an appointment');
    await user.click(screen.getByText('Draft ad & instant form with AI'));
    expect(aiService.autofill).toHaveBeenCalledWith(expect.objectContaining({
      business_name: 'Cuts', target_industry: 'Salon', intent: 'Request an appointment', include_form: true,
    }));
    expect(screen.queryByDisplayValue('Salon appointment')).toBeNull();
    await user.click(await screen.findByText('Autofill ad & form'));
    expect(screen.getByDisplayValue('Salon appointment')).toBeTruthy();
    expect(screen.getByDisplayValue('Book a haircut')).toBeTruthy();
    expect(screen.getByDisplayValue('Preferred time?')).toBeTruthy();
    expect(screen.getByDisplayValue('https://example.org/privacy')).toBeTruthy();
    expect((screen.getByLabelText('Company name') as HTMLInputElement).checked).toBe(true);
    expect(ads.publishForm).not.toHaveBeenCalled();
    expect(ads.launch).not.toHaveBeenCalled();
  });

  it('previews a Hindi instant form and publishes only to the chosen Page without launching the ad', async () => {
    const user = userEvent.setup();
    ads.publishForm.mockResolvedValue({ id: '123456', name: 'Sai Crest Lead Form', status: 'CREATED' });
    renderPage();
    await user.click(screen.getByTestId('open-paid-campaign'));
    await screen.findByTestId('ad-asset-pickers');
    await user.selectOptions(screen.getByLabelText('Facebook Page'), '22');
    await user.type(screen.getByPlaceholderText('Spring Lead Gen Push'), 'Sai Crest');
    await user.type(screen.getByLabelText(/Daily Budget/), '100');
    await user.click(screen.getByRole('button', { name: 'Next' }));
    await user.click(screen.getByRole('button', { name: 'Next' }));
    await user.click(await screen.findByText('+ Create instant form'));
    await user.selectOptions(screen.getByLabelText('Standard field language'), 'HI_IN');
    await user.selectOptions(screen.getByLabelText('Form type'), 'quality');
    await user.click(screen.getByRole('button', { name: 'Site visit' }));
    await user.click(screen.getByText('Preview instant form'));
    expect(await screen.findByText(/public HTTPS privacy policy/)).toBeTruthy();
    ads.publishLanding.mockResolvedValue({ url: 'https://client.example.org/privacy' });
    await user.click(screen.getByText(/Host your privacy policy/));
    await user.type(screen.getByLabelText('Approved privacy policy'), 'Approved text');
    expect(ads.publishLanding).not.toHaveBeenCalled();
    await user.click(screen.getByText('Publish privacy policy'));
    expect(ads.publishLanding).toHaveBeenCalledWith(expect.objectContaining({ kind: 'privacy', facebook_page_id: 22, primary_text: 'Approved text' }));
    await waitFor(() => expect(screen.getByPlaceholderText('https://yourbusiness.com/privacy')).toHaveValue('https://client.example.org/privacy'));
    await user.click(screen.getByText('Preview instant form'));
    expect(screen.getByText('When would you like to visit?')).toBeVisible();
    expect(ads.publishForm).not.toHaveBeenCalled();
    await user.click(screen.getByText('Publish form to Meta'));
    expect(ads.publishForm).toHaveBeenCalledWith(22, expect.objectContaining({ locale: 'HI_IN', mode: 'quality', name: 'Sai Crest Lead Form' }));
    await waitFor(() => expect(screen.getByLabelText('Instant form')).toHaveValue('123456'));
    expect(ads.launch).not.toHaveBeenCalled();
    await user.click(screen.getByRole('button', { name: 'Back' }));
    await user.click(screen.getByRole('button', { name: 'Back' }));
    await user.selectOptions(screen.getByLabelText('Facebook Page'), '21');
    await user.click(screen.getByRole('button', { name: 'Next' }));
    await user.click(screen.getByRole('button', { name: 'Next' }));
    expect(screen.getByLabelText('Instant form')).toHaveValue('');
    expect(screen.queryByText('Sai Crest Lead Form')).toBeNull();
  });

  it('only shows the WhatsApp Business requirement for chat ads and rechecks the Page', async () => {
    const user = userEvent.setup();
    ads.assets.mockResolvedValue({ ...assets, whatsapp_configured: true });
    renderPage();
    await user.click(screen.getByTestId('open-paid-campaign'));
    await screen.findByText('Lead Ads Terms accepted.');
    await user.click(screen.getByText('Click to WhatsApp'));
    expect(await screen.findByText(/no linked WhatsApp Business number/)).toBeVisible();
    ads.pageSetup.mockResolvedValue({ leadgen_tos_accepted: true, has_whatsapp_business_number: true });
    await user.click(screen.getByText('Recheck Page'));
    expect(await screen.findByText(/Meta reports a Business number/)).toBeVisible();
    expect(ads.launch).not.toHaveBeenCalled();
  });

  it('reads the chosen ad account, lists the chosen Page’s forms and launches on both', async () => {
    ads.assets.mockResolvedValue({ ...assets, instagram: [
      { id: 31, name: 'Other profile', linked_page_id: 'p1', connected: true },
      { id: 32, name: 'Property profile', linked_page_id: 'p2', connected: true },
    ] });
    const user = userEvent.setup();
    renderPage();
    await user.click(screen.getByTestId('open-paid-campaign'));
    await screen.findByTestId('ad-asset-pickers');

    await user.selectOptions(screen.getByLabelText('Ad account'), '12');
    await waitFor(() => expect(within(screen.getByTestId('ad-account-info')).getByText('KGF')).toBeTruthy());
    expect(ads.account).toHaveBeenLastCalledWith(12);

    await user.selectOptions(screen.getByLabelText('Facebook Page'), '22');
    expect(await screen.findByText('Lead Ads Terms accepted.')).toBeVisible();
    expect(ads.pageSetup).toHaveBeenLastCalledWith(22);
    expect(screen.queryByText(/no linked WhatsApp Business number/)).toBeNull();
    expect(screen.queryByRole('option', { name: 'Other profile' })).toBeNull();
    await user.selectOptions(screen.getByRole('combobox', { name: 'Instagram profile' }), '32');

    await user.type(screen.getByPlaceholderText('Spring Lead Gen Push'), 'Sai Crest');
    await user.type(screen.getByLabelText(/Daily Budget/), '99');
    await user.click(screen.getByRole('button', { name: 'Next' }));
    await user.click(screen.getByRole('button', { name: 'Next' }));
    await user.type(screen.getByPlaceholderText('Get a Free Quote Today'), 'Book a visit');
    await user.type(screen.getByPlaceholderText('Tell people why they should tap your ad…'), 'Limited units');
    await waitFor(() => expect(screen.getByRole('option', { name: 'PR form' })).toBeTruthy());
    expect(ads.leadForms).toHaveBeenLastCalledWith(22);
    await user.selectOptions(screen.getByLabelText('Instant form'), '900');
    const launch = screen.getByRole('button', { name: /launch campaign/i });
    await user.click(launch);
    expect(screen.getByRole('alert')).toHaveTextContent('website address');
    const site = screen.getByLabelText('Website address');
    await user.type(site, 'https://www.facebook.com/property');
    await user.click(launch);
    expect(screen.getByRole('alert')).toHaveTextContent('external website');
    expect(ads.launch).not.toHaveBeenCalled();
    await user.clear(site);
    await user.paste('https://property.example.test/sai-crest');

    await user.click(screen.getByRole('button', { name: /launch campaign/i }));
    await waitFor(() => expect(ads.launch).toHaveBeenCalledTimes(1));
    expect(ads.launch.mock.calls[0][0]).toMatchObject({ ad_account_id: 12, facebook_page_id: 22, instagram_account_id: 32 });
    expect(ads.launch.mock.calls[0][0].creative).toMatchObject({
      link_url: 'https://property.example.test/sai-crest', lead_gen_form_id: '900',
    });
  });

  it('shows no pickers when only one ad account and one Page are connected', async () => {
    ads.assets.mockResolvedValue({ ad_accounts: [assets.ad_accounts[0]], pages: [assets.pages[0]] });
    const user = userEvent.setup();
    renderPage();
    await user.click(screen.getByTestId('open-paid-campaign'));
    await screen.findByTestId('ad-account-info');
    await waitFor(() => expect(ads.assets).toHaveBeenCalled());
    expect(screen.queryByTestId('ad-asset-pickers')).toBeNull();
  });
});

describe('Drafts', () => {
  it('retains a manual site if generation fails and never auto-publishes on a different objective', async () => {
    const user = userEvent.setup();
    const draft = { id: 2, name: 'Offer', updated_at: '2026-12-13T10:00:00Z' };
    ads.drafts.mockResolvedValue([draft]);
    ads.draft.mockResolvedValue({ ...draft, form: {
      campaign_name: draft.name, daily_budget: '100', headline: 'Visit today', primary_text: 'Ask for a quote',
      link_url: 'https://business.example.test', facebook_page_id: 22,
    } });
    ads.publishLanding.mockRejectedValueOnce(new Error('unavailable'));
    renderPage();
    await user.click(await screen.findByRole('button', { name: 'Continue' }));
    await screen.findByTestId('ad-asset-pickers');
    const next = () => user.click(screen.getByRole('button', { name: 'Next' }));
    await next();
    await next();
    await user.click(screen.getByRole('button', { name: 'Generate landing page' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('unchanged');
    expect(screen.getByLabelText('Website address')).toHaveValue('https://business.example.test');
    const back = () => user.click(screen.getByRole('button', { name: 'Back' }));
    await back();
    await back();
    await user.click(screen.getByText(/Awareness \(reach\)/));
    await next();
    await next();
    expect(screen.queryByRole('button', { name: 'Generate landing page' })).toBeNull();
    expect(ads.publishLanding).toHaveBeenCalledTimes(1);
    expect(ads.launch).not.toHaveBeenCalled();
  });

  it('only unpublishes after confirmation and refreshes the page list', async () => {
    const user = userEvent.setup();
    const item = { id: 4, headline: 'Sai Crest', brand: 'PR Property', url: 'https://example.test/landing/sai' };
    ads.landingPages.mockResolvedValueOnce({ data: [item], more: false }).mockResolvedValueOnce({ data: [], more: false });
    ads.unpublishLanding.mockResolvedValue({});
    vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true);
    renderPage();
    await user.click(await screen.findByRole('button', { name: /Published landing pages/ }));
    const remove = await screen.findByRole('button', { name: 'Unpublish' });
    await user.click(remove);
    expect(ads.unpublishLanding).not.toHaveBeenCalled();
    await user.click(remove);
    expect(ads.unpublishLanding).toHaveBeenCalledWith(4);
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Unpublish' })).toBeNull());
  });

  it('publishes only on demand, fills the draft URL and keeps the chosen Page and instant form', async () => {
    const user = userEvent.setup();
    const url = 'https://test.example/WebHubs/api/landing/sai-crest-123456789012345678901234';
    const draft = { id: 1, name: 'Private name', updated_at: '2026-12-13T10:00:00Z' };
    ads.drafts.mockResolvedValue([draft]);
    ads.draft.mockResolvedValue({ ...draft, form: {
      campaign_name: draft.name, daily_budget: '100', headline: 'Sai Crest', primary_text: 'WhatsApp: 9999999999',
      facebook_page_id: 22, lead_gen_form_id: '900', ad_account_id: 12,
    } });
    ads.publishLanding.mockResolvedValue({ url });
    ads.saveDraft.mockResolvedValue(draft);
    renderPage();
    await user.click(await screen.findByRole('button', { name: 'Continue' }));
    await screen.findByTestId('ad-asset-pickers');
    await user.click(screen.getByRole('button', { name: 'Next' }));
    await user.click(screen.getByRole('button', { name: 'Next' }));
    expect(ads.publishLanding).not.toHaveBeenCalled();
    await user.click(screen.getByRole('button', { name: 'Generate landing page' }));
    expect(ads.publishLanding).toHaveBeenCalledWith({
      facebook_page_id: 22, headline: 'Sai Crest', primary_text: 'WhatsApp: 9999999999',
      media_url: null, cover_url: null, whatsapp: '919999999999',
    });
    expect(ads.launch).not.toHaveBeenCalled();
    expect(await screen.findByRole('link', { name: 'Preview page' })).toHaveAttribute('href', url);
    expect(screen.getByLabelText('Website address')).toHaveValue(url);
    await user.click(screen.getByRole('button', { name: 'Save draft' }));
    expect(ads.saveDraft).toHaveBeenCalledWith(draft.name, expect.objectContaining({ link_url: url }), draft.id);
    await user.click(screen.getByRole('button', { name: /launch campaign/i }));
    expect(ads.launch.mock.calls[0][0]).toMatchObject({
      ad_account_id: 12, facebook_page_id: 22, creative: { link_url: url, lead_gen_form_id: '900' },
    });
  });

  it('recovers from a geocoding refusal by replacing only the neighborhood with a same-radius pin', async () => {
    const cities = [
      { key: '1038461', type: 'city', name: 'Panvel' },
      { key: '1045272', type: 'city', name: 'Thane' },
      { key: '1035921', type: 'city', name: 'Mumbai', radius_km: 17 },
    ];
    const area = { key: '2677293', type: 'neighborhood', name: 'Kamothe', region: 'Maharashtra', country_name: 'India', radius_km: 5 };
    const message = 'Meta refused the launch: Could Not Geocode Address';
    const draft = { id: 1, name: 'Sai Crest', last_error: message, updated_at: '2026-12-13T10:00:00Z' };
    ads.drafts.mockResolvedValue([draft]);
    ads.draft.mockResolvedValue({ ...draft, form: {
      campaign_name: draft.name, daily_budget: '99', locations: [...cities, area], headline: 'Visit', primary_text: 'Book now',
      link_url: 'https://property.example.test/sai-crest', lead_gen_form_id: '800',
    } });
    ads.saveDraft.mockResolvedValue(draft);
    ads.launch.mockRejectedValueOnce({ response: { status: 422, data: { message } } });
    vi.mocked(leadsService.previewFollowUp).mockResolvedValue({ count: 2, sender: '919999000000', token: 'preview' });
    const user = userEvent.setup();
    renderPage();
    expect(await screen.findByTestId('draft-last-error')).toHaveTextContent('Use coordinates');
    await user.click(screen.getByRole('button', { name: 'Continue' }));
    const next = () => user.click(screen.getByRole('button', { name: 'Next' }));
    const launch = () => user.click(screen.getByRole('button', { name: /launch campaign/i }));
    await screen.findByTestId('ad-asset-pickers');
    await next();
    await next();
    const offer = screen.getByLabelText(/Review a WhatsApp update/i);
    expect(offer).not.toBeChecked();
    await user.click(offer);
    await launch();
    await user.click(await screen.findByRole('button', { name: 'Use coordinates for Kamothe' }));
    expect(leadsService.previewFollowUp).not.toHaveBeenCalled();
    const input = screen.getByLabelText(/Paste latitude/);
    const replace = screen.getByRole('button', { name: 'Replace with 5 km pin' });
    await user.type(input, '91, 181');
    expect(replace).toBeDisabled();
    await user.clear(input);
    await user.paste('19.01, 73.10');
    await user.click(replace);
    expect(ads.launch).toHaveBeenCalledTimes(1);
    await next();
    await launch();
    expect(ads.launch.mock.calls[1][0].targeting_specs).toMatchObject({
      locations: cities,
      custom_locations: [{ latitude: 19.01, longitude: 73.1, radius_km: 5, name: 'Kamothe' }],
    });
    expect(await screen.findByText(/2 eligible numbers/)).toBeInTheDocument();
    expect(screen.getByLabelText('Message')).toHaveValue('Book now');
    expect(leadsService.sendFollowUp).not.toHaveBeenCalled();
  });

  it('saves the form as a draft, then continues it from the Drafts list', async () => {
    const saved: AdCampaignDraft = { id: 5, name: 'Sai Crest', form: {}, last_error: null, last_error_at: null, created_at: null, updated_at: '2026-12-13T10:00:00Z' };
    ads.saveDraft.mockImplementation((name: string, form: object) => Promise.resolve({ ...saved, name, form }));
    const user = userEvent.setup();
    const first = renderPage();
    await user.click(screen.getByTestId('open-paid-campaign'));
    await screen.findByTestId('ad-asset-pickers');
    await user.selectOptions(screen.getByLabelText('Facebook Page'), '22');
    await user.type(screen.getByPlaceholderText('Spring Lead Gen Push'), 'Sai Crest');

    await user.click(screen.getByTestId('save-ad-draft'));
    await waitFor(() => expect(screen.getByTestId('draft-note')).toHaveTextContent('Draft saved'));
    expect(ads.saveDraft).toHaveBeenCalledWith('Sai Crest', expect.objectContaining({ campaign_name: 'Sai Crest', facebook_page_id: 22 }), null);

    // The page lists it (with the last failure) and Continue opens the form filled from it.
    const form = ads.saveDraft.mock.calls[0][1];
    ads.drafts.mockResolvedValue([{ ...saved, form: undefined, last_error: 'Meta refused the launch: Locations overlap.' }]);
    ads.draft.mockResolvedValue({ ...saved, form: { ...form, unknown_field: 'x', headline: null } });
    first.unmount();
    renderPage();
    const list = await screen.findByTestId('ad-drafts');
    expect(within(list).getByTestId('draft-last-error')).toHaveTextContent('Locations overlap');
    await user.click(within(list).getByRole('button', { name: 'Continue' }));

    // Restored: the name and the chosen Page; an unknown field is dropped and a null falls back to the default.
    expect(((await screen.findByPlaceholderText('Spring Lead Gen Push')) as HTMLInputElement).value).toBe('Sai Crest');
    await waitFor(() => expect((screen.getByLabelText('Facebook Page') as HTMLSelectElement).value).toBe('22'));
    await user.click(screen.getByRole('button', { name: 'Save draft' }));
    await waitFor(() => expect(ads.saveDraft).toHaveBeenCalledTimes(2));
    const [, resaved, id] = ads.saveDraft.mock.calls[1];
    expect(id).toBe(5);
    expect(resaved).not.toHaveProperty('unknown_field');
    expect(resaved.headline).toBe('');
  });
});
