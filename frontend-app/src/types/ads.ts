/**
 * Social Media Marketing & Meta Ads Automation Expansion — Phase 3.
 * Mirrors backend-api's App\Models\AdCampaign + AdCampaignController's
 * JSON shape.
 */

/** Social/Ads Launcher Overhaul — Step 4 (Click-to-WhatsApp Ads). See backend AdCampaign::OBJECTIVES. */
export type AdObjective = 'LEAD_GENERATION' | 'MESSAGES' | 'TRAFFIC' | 'CLICK_TO_WHATSAPP';

/**
 * Phase 10 Task 2 — lifecycle states (backend AdCampaign::STATUSES). Only ACTIVE
 * and PAUSED can be paused/resumed; UNCONFIRMED means Meta never confirmed the
 * launch (it is never resent automatically); UNAVAILABLE means Meta reports the
 * campaign no longer exists or cannot be loaded.
 */
export type AdCampaignStatus = 'LAUNCHING' | 'ACTIVE' | 'PAUSED' | 'FAILED' | 'UNCONFIRMED' | 'UNAVAILABLE';

export const AD_OBJECTIVE_LABELS: Record<AdObjective, string> = {
  LEAD_GENERATION: 'Lead Generation',
  MESSAGES: 'Messages',
  TRAFFIC: 'Traffic',
  CLICK_TO_WHATSAPP: 'Click to WhatsApp',
};

/** A Meta targeting location from GET /social/ads/locations (backend MetaAdsService::searchLocations()). */
export interface AdLocation {
  key: string;
  name: string;
  type: 'country' | 'region' | 'city';
  country_code?: string | null;
  country_name?: string | null;
  region?: string | null;
  /** Cities only: people within this many km of the city (Meta allows 17-80). Unset = the city itself. */
  radius_km?: number | null;
}

/** A pinned point (e.g. the user's current location) with a radius — Meta custom_locations, 1-80 km. */
export interface AdCustomLocation {
  latitude: number;
  longitude: number;
  radius_km: number;
  name?: string | null;
}

export type AdGender = 'all' | 'male' | 'female';

export const AD_GENDER_LABELS: Record<AdGender, string> = { all: 'All', male: 'Men', female: 'Women' };

export const CITY_RADIUS_KM = { min: 17, max: 80 } as const;
export const PIN_RADIUS_KM = { min: 1, max: 80 } as const;

/** POST /social/ads/reach-estimate — Meta's estimated audience range. */
export interface AdReachEstimate {
  users_lower_bound: number;
  users_upper_bound: number;
}

/** Manual placements (backend MetaAdsService::PLACEMENTS). None selected = automatic placements. */
export type AdPlacement =
  | 'facebook_feed'
  | 'facebook_stories'
  | 'facebook_reels'
  | 'instagram_feed'
  | 'instagram_stories'
  | 'instagram_reels'
  // 2026-10-15 — Click-to-WhatsApp only; Meta always runs it with Instagram Stories.
  | 'whatsapp_status';

export const AD_PLACEMENT_LABELS: Record<AdPlacement, string> = {
  facebook_feed: 'Facebook Feed',
  facebook_stories: 'Facebook Stories',
  facebook_reels: 'Facebook Reels',
  instagram_feed: 'Instagram Feed',
  instagram_stories: 'Instagram Stories',
  instagram_reels: 'Instagram Reels',
  whatsapp_status: 'WhatsApp Status',
};

/** The ad's button (Meta call_to_action.type). */
export type AdCallToAction =
  | 'SIGN_UP' | 'LEARN_MORE' | 'APPLY_NOW' | 'GET_QUOTE' | 'SUBSCRIBE' | 'DOWNLOAD' | 'GET_OFFER' | 'BOOK_TRAVEL'
  | 'CONTACT_US' | 'SHOP_NOW' | 'MESSAGE_PAGE' | 'WHATSAPP_MESSAGE';

export const AD_CTA_LABELS: Record<AdCallToAction, string> = {
  SIGN_UP: 'Sign Up',
  LEARN_MORE: 'Learn More',
  APPLY_NOW: 'Apply Now',
  GET_QUOTE: 'Get Quote',
  SUBSCRIBE: 'Subscribe',
  DOWNLOAD: 'Download',
  GET_OFFER: 'Get Offer',
  BOOK_TRAVEL: 'Book Now',
  CONTACT_US: 'Contact Us',
  SHOP_NOW: 'Shop Now',
  MESSAGE_PAGE: 'Send Message',
  WHATSAPP_MESSAGE: 'Send WhatsApp Message',
};

/** Buttons available per objective — mirrors backend MetaAdsService::CALL_TO_ACTIONS (first = default). */
export const AD_CTAS_BY_OBJECTIVE: Record<AdObjective, AdCallToAction[]> = {
  LEAD_GENERATION: ['SIGN_UP', 'LEARN_MORE', 'APPLY_NOW', 'GET_QUOTE', 'SUBSCRIBE', 'DOWNLOAD', 'GET_OFFER', 'BOOK_TRAVEL', 'CONTACT_US'],
  TRAFFIC: ['LEARN_MORE', 'SHOP_NOW', 'SIGN_UP', 'APPLY_NOW', 'GET_QUOTE', 'BOOK_TRAVEL', 'CONTACT_US', 'DOWNLOAD', 'GET_OFFER', 'SUBSCRIBE'],
  MESSAGES: ['LEARN_MORE', 'MESSAGE_PAGE', 'SHOP_NOW'],
  CLICK_TO_WHATSAPP: ['WHATSAPP_MESSAGE'],
};

/** GET /social/ads/account — the connected Meta ad account, amounts in major units of its currency. */
export interface AdAccountInfo {
  name: string | null;
  currency: string | null;
  account_status: number | null;
  account_status_label: string | null;
  runnable: boolean | null;
  amount_spent: number | null;
  spend_cap: number | null;
  remaining_spend_cap: number | null;
  balance: number | null;
}

/** Money in the ad account's own currency (INR when not known). */
export function formatAdMoney(value: number, currency?: string | null): string {
  const code = currency || 'INR';
  try {
    return new Intl.NumberFormat(code === 'INR' ? 'en-IN' : undefined, { style: 'currency', currency: code }).format(value);
  } catch {
    return `${code} ${value.toFixed(2)}`;
  }
}

export interface TargetingSpecs {
  /** ISO 3166-1 alpha-2 country codes (e.g. "IN", "US"). Optional when `locations` are given. */
  countries?: string[];
  /** Countries / regions / cities picked through the location search. */
  locations?: Pick<AdLocation, 'key' | 'type' | 'name' | 'radius_km'>[];
  /** Pinned points with a radius (e.g. "within 10 km of my shop"). */
  custom_locations?: AdCustomLocation[];
  gender?: AdGender;
  age_min: number;
  age_max: number;
  interests?: string[];
}

export interface AdCreative {
  image_url: string | null;
  headline: string;
  primary_text: string;
  call_to_action?: AdCallToAction;
  /** QA fixes (2026-10-14): the instant form a lead-generation ad opens. */
  lead_gen_form_id?: string | null;
  /** 2026-10-19 (Click-to-WhatsApp, like Connexxa): the first message the business sends after the click. */
  welcome_message?: string | null;
  /** 2026-10-19: the text pre-filled in the customer's WhatsApp chat box. */
  autofill_message?: string | null;
}

/** GET /api/social/ads/lead-forms — the connected Page's instant forms. */
export interface AdLeadForm {
  id: string;
  name: string;
  status: string;
}

/** POST /api/social/ads/launch — account_id is NOT sent; the tenant is resolved server-side (see AdCampaignController's docblock). */
/** Phase B — a daily budget, or a total (lifetime) budget for the whole schedule (needs an end date). */
export type AdBudgetType = 'daily' | 'lifetime';

/** What a campaign was launched with (stored for "Run again"). */
export interface AdLaunchSpec {
  objective: AdObjective;
  targeting_specs: TargetingSpecs & { countries?: string[] };
  placements?: AdPlacement[];
  creative: AdCreative;
  cpl_threshold?: number | null;
}

export interface LaunchCampaignPayload {
  campaign_name: string;
  objective: AdObjective;
  budget_type?: AdBudgetType;
  /** Required for a daily budget; omitted / null for a total budget. */
  daily_budget?: number | null;
  lifetime_budget?: number | null;
  /** ISO 8601; omitted = start now / run until stopped. A total budget needs end_time. */
  start_time?: string | null;
  end_time?: string | null;
  cpl_threshold?: number | null;
  targeting_specs: TargetingSpecs;
  creative: AdCreative;
  /** Empty / omitted = automatic placements. */
  placements?: AdPlacement[];
}

export interface AdCampaign {
  id: number;
  /** Null until Meta returns the campaign id (a launch rejected/lost at the first step). */
  meta_campaign_id: string | null;
  name: string;
  objective: AdObjective;
  status: AdCampaignStatus;
  daily_budget: number;
  budget_type?: AdBudgetType;
  lifetime_budget?: number | null;
  start_time?: string | null;
  end_time?: string | null;
  /** Its end date has passed — Meta delivers nothing more. */
  has_ended?: boolean;
  /** Meta's own status when the guard found it stopped there (COMPLETED = schedule finished). */
  meta_stop_status?: string | null;
  launch_spec?: AdLaunchSpec | null;
  /** The ad account's currency at launch (null = not known). */
  currency?: string | null;
  cpl_threshold: number | null;
  spend: number;
  impressions: number;
  leads: number;
  cpl: number | null;
  last_checked_at: string | null;
  auto_paused_at: string | null;
  auto_pause_reason: string | null;
  /** Phase 10 Task 2 — safe summary of the last Meta failure (never Meta's raw text). */
  last_provider_error?: string | null;
  last_provider_error_at?: string | null;
  created_at: string | null;
}

export interface AdCampaignResponse {
  message: string;
  data: AdCampaign;
}
