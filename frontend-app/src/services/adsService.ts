import axiosInstance from '../core/api/axiosInstance';
import type { AdAccountInfo, AdAssets, AdCampaign, AdCampaignDraft, AdCampaignResponse, AdConversionEvent, AdLocation, AdObjective, AdPixel, AdPlacement, AdReachEstimate, AdTargetingCategory, AdTargetingOption, LaunchCampaignPayload, TargetingSpecs } from '../types/ads';

const BASE = '/social/ads';

export interface OpportunitySnapshot {
  score: number | null;
  checked_at: string;
  suggestions: { title: string; description: string; points: number | null }[] | null;
}

export interface LandingCreative {
  kind?: 'privacy';
  facebook_page_id: number | null;
  headline: string;
  primary_text: string;
  media_url: string | null;
  cover_url: string | null;
}

export interface AdLandingPage {
  id: number;
  headline: string;
  brand: string;
  url: string;
}

/**
 * Social Media Marketing & Meta Ads Automation Expansion — Phase 3.
 * Axios service for the Meta Ads Launcher + Auto-Budget Guard.
 */
const adsService = {
  opportunities(adAccountId: number, refresh: boolean) {
    return axiosInstance.get<{ data: OpportunitySnapshot }>(`${BASE}/opportunities`, {
      params: { ad_account_id: adAccountId, refresh: refresh ? 1 : 0 },
    }).then(res => res.data.data);
  },
  publishLanding(input: LandingCreative & { whatsapp: string | null }) {
    return axiosInstance.post<{ data: AdLandingPage }>(`${BASE}/landing-pages`, input).then((r) => r.data.data);
  },

  landingPages(page: number) {
    return axiosInstance.get<{ data: AdLandingPage[]; more: boolean }>(`${BASE}/landing-pages`, { params: { page } }).then((r) => r.data);
  },

  unpublishLanding(id: number) {
    return axiosInstance.delete(`${BASE}/landing-pages/${id}`);
  },

  /** 2026-12-05: one page of campaigns (the server filters by name and status). */
  list(params: { page?: number; perPage?: number; search?: string; status?: string } = {}) {
    return axiosInstance
      .get<{ data: AdCampaign[]; current_page: number; last_page: number; total: number; per_page: number }>(BASE, {
        params: { page: params.page ?? 1, per_page: params.perPage ?? 50, search: params.search || undefined, status: params.status || undefined },
      })
      .then((res) => ({ rows: res.data.data, page: res.data.current_page, lastPage: res.data.last_page, total: res.data.total, perPage: res.data.per_page }));
  },

  /**
   * Phase 10 Task 2 — one Idempotency-Key per launch attempt: a repeat of the
   * SAME attempt (a lost response, a double submit) replays the stored launch
   * instead of creating a second campaign at Meta. The caller keeps the key
   * until it gets a definitive answer.
   */
  launch(payload: LaunchCampaignPayload, idempotencyKey: string = newLaunchKey()) {
    return axiosInstance
      .post<AdCampaignResponse>(`${BASE}/launch`, payload, { headers: { 'Idempotency-Key': idempotencyKey } })
      .then((res) => res.data);
  },

  pause(id: number) {
    return axiosInstance.post<AdCampaignResponse>(`${BASE}/${id}/pause`).then((res) => res.data);
  },

  resume(id: number) {
    return axiosInstance.post<AdCampaignResponse>(`${BASE}/${id}/resume`).then((res) => res.data);
  },

  /** The connected Meta ad account: currency, status, amount spent, spend cap, balance (read from Meta). */
  account(adAccountId?: number | null) {
    return axiosInstance
      .get<{ data: AdAccountInfo }>(`${BASE}/account`, { params: adAccountId ? { ad_account_id: adAccountId } : undefined })
      .then((res) => res.data.data);
  },

  /** 2026-12-13 — the connected ad accounts and Facebook Pages to choose from. */
  assets() {
    return axiosInstance.get<{ data: AdAssets }>(`${BASE}/assets`).then((res) => res.data.data);
  },

  pageSetup(pageId: number) {
    return axiosInstance.get<{ data: { leadgen_tos_accepted: boolean | null; has_whatsapp_business_number: boolean | null } }>(
      `${BASE}/page-setup`, { params: { facebook_page_id: pageId } },
    ).then(res => res.data.data);
  },

  delivery(ids: number[], refresh = false) {
    return axiosInstance.get<{ data: import('../types/ads').AdDelivery[] }>(`${BASE}/delivery`, {
      params: { ids: ids.join(','), refresh: refresh ? 1 : 0 },
    }).then((res) => res.data.data);
  },

  /** QA fixes (2026-10-14): the connected Page's instant (lead) forms. */
  leadForms(facebookPageId?: number | null) {
    return axiosInstance
      .get<{ data: import('../types/ads').AdLeadForm[] }>(`${BASE}/lead-forms`, { params: facebookPageId ? { facebook_page_id: facebookPageId } : undefined })
      .then((res) => res.data.data);
  },

  publishForm(page: number, form: import('../types/ads').InstantFormInput) {
    return axiosInstance.post<{ data: import('../types/ads').AdLeadForm }>(`${BASE}/lead-forms`,
      { ...form, facebook_page_id: page, publish: true }).then(res => res.data.data);
  },

  creativeAssets(connection: number, kind: import('../types/ads').CreativeLibrary) {
    return axiosInstance.get<{ data: { id: string; name: string }[] }>(`${BASE}/creative-assets`,
      { params: { connection, kind } }).then(res => res.data.data);
  },

  /** Meta location search (countries, regions, cities) for the launch form. */
  locations(q: string) {
    return axiosInstance.get<{ data: AdLocation[] }>(`${BASE}/locations`, { params: { q } }).then((res) => res.data.data);
  },

  /**
   * Meta's estimated audience for the targeting being built; null = Meta has no estimate. With an objective and
   * a daily budget (2026-12-02) the answer also has `daily`: estimated people reached and results per day.
   */
  reachEstimate(
    targeting_specs: TargetingSpecs,
    placements: AdPlacement[] = [],
    extra: { objective?: AdObjective; daily_budget?: number; pixel_id?: string; conversion_event?: AdConversionEvent; ad_account_id?: number; facebook_page_id?: number } = {},
  ) {
    const clean = Object.fromEntries(Object.entries(extra).filter(([, v]) => v !== undefined && v !== '' && v !== null));
    return axiosInstance
      .post<{ data: AdReachEstimate | null }>(`${BASE}/reach-estimate`, { targeting_specs, placements, ...clean })
      .then((res) => res.data.data);
  },

  /** 2026-12-02 — Meta's search for detailed targeting: interests, job titles, employers. */
  targetingSearch(category: AdTargetingCategory, q: string) {
    return axiosInstance
      .get<{ data: AdTargetingOption[] }>(`${BASE}/targeting-search`, { params: { category, q } })
      .then((res) => res.data.data);
  },

  /** 2026-12-02 — the ad account's Meta pixels, for a Sales ad. */
  pixels(adAccountId?: number | null) {
    return axiosInstance
      .get<{ data: AdPixel[] }>(`${BASE}/pixels`, { params: adAccountId ? { ad_account_id: adAccountId } : undefined })
      .then((res) => res.data.data);
  },

  updateCplThreshold(id: number, cplThreshold: number | null) {
    return axiosInstance
      .patch<AdCampaignResponse>(`${BASE}/${id}/cpl-threshold`, { cpl_threshold: cplThreshold })
      .then((res) => res.data);
  },

  /** 2026-12-13 — saved launch forms, newest first. */
  drafts() {
    return axiosInstance.get<{ data: AdCampaignDraft[] }>(`${BASE}/drafts`).then((res) => res.data.data);
  },

  /** One draft with its form, to continue it. */
  draft(id: number) {
    return axiosInstance.get<{ data: AdCampaignDraft }>(`${BASE}/drafts/${id}`).then((res) => res.data.data);
  },

  /** Save the form as a new draft, or over draft `id`. */
  saveDraft(name: string, form: object, id?: number | null) {
    const body = { name, form };
    const request = id ? axiosInstance.put<{ data: AdCampaignDraft }>(`${BASE}/drafts/${id}`, body) : axiosInstance.post<{ data: AdCampaignDraft }>(`${BASE}/drafts`, body);
    return request.then((res) => res.data.data);
  },

  deleteDraft(id: number) {
    return axiosInstance.delete(`${BASE}/drafts/${id}`).then(() => undefined);
  },

  /** Phase B — the campaign's daily or total budget (whichever it has), and optionally a new end date. */
  updateBudget(id: number, budget: number, endTime?: string | null) {
    return axiosInstance
      .patch<AdCampaignResponse>(`${BASE}/${id}/budget`, { budget, ...(endTime ? { end_time: endTime } : {}) })
      .then((res) => res.data);
  },
};

export function newLaunchKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return `adlaunch-${crypto.randomUUID()}`;
  }
  return `adlaunch-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;
}

export default adsService;
