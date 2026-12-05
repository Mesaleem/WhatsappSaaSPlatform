import axiosInstance from '../core/api/axiosInstance';
import type { AdAccountInfo, AdCampaign, AdCampaignResponse, AdConversionEvent, AdLocation, AdObjective, AdPixel, AdPlacement, AdReachEstimate, AdTargetingCategory, AdTargetingOption, LaunchCampaignPayload, TargetingSpecs } from '../types/ads';

const BASE = '/social/ads';

/**
 * Social Media Marketing & Meta Ads Automation Expansion — Phase 3.
 * Axios service for the Meta Ads Launcher + Auto-Budget Guard.
 */
const adsService = {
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
  account() {
    return axiosInstance.get<{ data: AdAccountInfo }>(`${BASE}/account`).then((res) => res.data.data);
  },

  /** QA fixes (2026-10-14): the connected Page's instant (lead) forms. */
  leadForms() {
    return axiosInstance.get<{ data: import('../types/ads').AdLeadForm[] }>(`${BASE}/lead-forms`).then((res) => res.data.data);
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
    extra: { objective?: AdObjective; daily_budget?: number; pixel_id?: string; conversion_event?: AdConversionEvent } = {},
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
  pixels() {
    return axiosInstance.get<{ data: AdPixel[] }>(`${BASE}/pixels`).then((res) => res.data.data);
  },

  updateCplThreshold(id: number, cplThreshold: number | null) {
    return axiosInstance
      .patch<AdCampaignResponse>(`${BASE}/${id}/cpl-threshold`, { cpl_threshold: cplThreshold })
      .then((res) => res.data);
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
