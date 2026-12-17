/**
 * Social Media Marketing & Meta Ads Automation Expansion — Phase 3.
 * Mirrors backend-api's App\Models\AdCampaign + AdCampaignController's
 * JSON shape.
 */

/** Social/Ads Launcher Overhaul — Step 4 (Click-to-WhatsApp Ads). See backend AdCampaign::OBJECTIVES. */
export type AdObjective = 'LEAD_GENERATION' | 'MESSAGES' | 'TRAFFIC' | 'CLICK_TO_WHATSAPP' | 'SALES' | 'AWARENESS' | 'APP_PROMOTION' | 'ENGAGEMENT' | 'VIDEO_VIEWS';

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
  TRAFFIC: 'Traffic (website visits)',
  CLICK_TO_WHATSAPP: 'Click to WhatsApp',
  SALES: 'Sales (website purchases)',
  AWARENESS: 'Awareness (reach)',
  ENGAGEMENT: 'Post engagement',
  VIDEO_VIEWS: 'Video views',
  APP_PROMOTION: 'App promotion',
};

/** 2026-12-02 — what each objective is for, shown on the objective cards (like Facebook's "Choose a campaign objective"). */
export const AD_OBJECTIVE_HELP: Record<AdObjective, string> = {
  LEAD_GENERATION: 'Collect names and phone numbers in an instant form on Facebook / Instagram.',
  CLICK_TO_WHATSAPP: 'People tap the ad and start a WhatsApp chat with you.',
  MESSAGES: 'People tap the ad and message your Page on Messenger.',
  TRAFFIC: 'Send people to your website or landing page (site visits).',
  SALES: 'Get purchases or sign-ups on your website, counted by your Meta pixel.',
  AWARENESS: 'Show the ad to as many people as possible in your area.',
  ENGAGEMENT: 'Get more reactions, comments and shares on a post.',
  VIDEO_VIEWS: 'Optimise a video or slideshow for ThruPlay views.',
  APP_PROMOTION: 'Get app installs from Google Play or the Apple App Store.',
};

/** What a website ad needs: Traffic and Sales send people to the advertiser's site (creative.link_url). */
export const WEBSITE_OBJECTIVES: AdObjective[] = ['TRAFFIC', 'SALES'];

/** 2026-12-02 — the pixel events a Sales ad can optimise for (backend MetaAdsService::CONVERSION_EVENTS). */
export type AdConversionEvent =
  | 'PURCHASE' | 'ADD_TO_CART' | 'INITIATE_CHECKOUT' | 'ADD_PAYMENT_INFO' | 'LEAD' | 'COMPLETE_REGISTRATION'
  | 'CONTENT_VIEW' | 'CONTACT' | 'SUBSCRIBE' | 'SEARCH';

export const AD_CONVERSION_EVENT_LABELS: Record<AdConversionEvent, string> = {
  PURCHASE: 'Purchase',
  ADD_TO_CART: 'Add to cart',
  INITIATE_CHECKOUT: 'Start checkout',
  ADD_PAYMENT_INFO: 'Add payment info',
  LEAD: 'Lead (form on your website)',
  COMPLETE_REGISTRATION: 'Complete registration',
  CONTENT_VIEW: 'View content',
  CONTACT: 'Contact',
  SUBSCRIBE: 'Subscribe',
  SEARCH: 'Search',
};

/** GET /social/ads/pixels — a Meta pixel (dataset) of the ad account. */
export interface AdPixel {
  id: string;
  name: string;
  last_fired_time: string | null;
  is_unavailable: boolean;
}

/** Detailed targeting categories (backend MetaAdsService::TARGETING_SEARCH_TYPES). */
export type AdTargetingCategory = 'interests' | 'work_positions' | 'work_employers';

export const AD_TARGETING_CATEGORY_LABELS: Record<AdTargetingCategory, string> = {
  interests: 'Interests',
  work_positions: 'Job titles',
  work_employers: 'Employers',
};

/** A row of GET /social/ads/targeting-search. */
export interface AdTargetingOption {
  id: string;
  name: string;
  audience_lower?: number | null;
  audience_upper?: number | null;
  path?: string | null;
}

export type AdDetailedTargeting = Partial<Record<AdTargetingCategory, { id: string; name: string }[]>>;

/** A Meta targeting location from GET /social/ads/locations (backend MetaAdsService::searchLocations()). */
export interface AdLocation {
  key: string;
  name: string;
  /** 2026-12-02: zip = pincode, neighborhood = locality / area, subcity = part of a city. */
  type: 'country' | 'region' | 'city' | 'zip' | 'neighborhood' | 'subcity';
  country_code?: string | null;
  country_name?: string | null;
  region?: string | null;
  /** Cities only: people within this many km of the city (Meta allows 17-80). Unset = the city itself. */
  radius_km?: number | null;
}

/** A pinned point (e.g. the user's current location) with a radius — Meta custom_locations, 1-80 km. */
export interface AdCustomLocation {
  /** A pin (e.g. the user's current location)… */
  latitude?: number;
  longitude?: number;
  /** …or (2026-12-02) a typed area / address Meta finds itself, e.g. "Vikhroli, Mumbai". */
  address?: string;
  radius_km: number;
  name?: string | null;
}

/** 2026-12-02 — km choices around a locality / pincode / city area (Meta: 1-80 km around an address). */
export const AREA_RADIUS_OPTIONS = [1, 2, 3, 5, 8, 10, 15, 20, 25, 40, 80] as const;

export type AdGender = 'all' | 'male' | 'female';

export const AD_GENDER_LABELS: Record<AdGender, string> = { all: 'All', male: 'Men', female: 'Women' };

export const CITY_RADIUS_KM = { min: 17, max: 80 } as const;
export const PIN_RADIUS_KM = { min: 1, max: 80 } as const;

/** POST /social/ads/reach-estimate — Meta's estimated audience range, and (with objective + daily budget) the daily estimate. */
export interface AdReachEstimate {
  users_lower_bound: number | null;
  users_upper_bound: number | null;
  daily?: AdDailyEstimate | null;
}

/** 2026-12-02 — estimated people reached and results per day for the daily budget (Meta delivery estimate). */
export interface AdDailyEstimate {
  daily_reach: number;
  daily_results: number;
  /** e.g. "leads", "website visits (link clicks)". */
  result_label: string;
  daily_budget: number;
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
  | 'whatsapp_status'
  // 2026-12-02 — the rest of Meta's manual placements.
  | 'facebook_marketplace'
  | 'facebook_video_feeds'
  | 'facebook_right_column'
  | 'facebook_search'
  | 'facebook_instream_video'
  | 'instagram_explore'
  | 'instagram_profile_feed'
  | 'messenger_stories'
  | 'audience_network';

export const AD_PLACEMENT_LABELS: Record<AdPlacement, string> = {
  facebook_feed: 'Facebook Feed',
  facebook_stories: 'Facebook Stories',
  facebook_reels: 'Facebook Reels',
  instagram_feed: 'Instagram Feed',
  instagram_stories: 'Instagram Stories',
  instagram_reels: 'Instagram Reels',
  whatsapp_status: 'WhatsApp Status',
  facebook_marketplace: 'Facebook Marketplace',
  facebook_video_feeds: 'Facebook Video feeds',
  facebook_right_column: 'Facebook Right column (desktop)',
  facebook_search: 'Facebook Search results',
  facebook_instream_video: 'Facebook In-stream videos (video only)',
  instagram_explore: 'Instagram Explore',
  instagram_profile_feed: 'Instagram Profile feed',
  messenger_stories: 'Messenger Stories',
  audience_network: 'Audience Network (other apps & sites)',
};

/** Placement groups, as Facebook lists them. */
export const AD_PLACEMENT_GROUPS: { label: string; placements: AdPlacement[] }[] = [
  { label: 'Feeds', placements: ['facebook_feed', 'instagram_feed', 'facebook_marketplace', 'facebook_right_column', 'instagram_explore', 'instagram_profile_feed'] },
  { label: 'Stories & Status', placements: ['facebook_stories', 'instagram_stories', 'whatsapp_status'] },
  { label: 'Reels', placements: ['facebook_reels', 'instagram_reels'] },
  { label: 'In-stream videos', placements: ['facebook_instream_video'] },
  { label: 'Search results', placements: ['facebook_search'] },
  { label: 'Apps and sites', placements: ['audience_network'] },
];

/**
 * 2026-12-02 (owner: "what size should the image or video be") — Meta's recommended creative specs per
 * placement group. Ratios are width:height.
 */
export const AD_CREATIVE_SPECS: { group: string; ratio: string; image: string; video: string; placements: AdPlacement[] }[] = [
  { group: 'Feeds (Facebook, Instagram, Marketplace, Explore)', ratio: '1:1 square or 4:5 vertical', image: '1080 × 1080 px (1:1) or 1080 × 1350 px (4:5)', video: '1:1 or 4:5, 1 s – 241 min', placements: ['facebook_feed', 'instagram_feed', 'facebook_marketplace', 'instagram_explore', 'instagram_profile_feed'] },
  { group: 'Stories, Status and Reels', ratio: '9:16 vertical', image: '1080 × 1920 px', video: '9:16, up to 60 s (Stories) / 90 s (Reels); keep the top and bottom 14% free of text', placements: ['facebook_stories', 'instagram_stories', 'whatsapp_status', 'facebook_reels', 'instagram_reels'] },
  { group: 'Right column and Search', ratio: '1:1', image: '1080 × 1080 px (shown small)', video: 'Not shown', placements: ['facebook_right_column', 'facebook_search'] },
  { group: 'In-stream videos', ratio: '16:9 or 1:1', image: 'Not shown (video only)', video: '16:9 or 1:1, 5 s – 10 min', placements: ['facebook_instream_video'] },
  { group: 'Audience Network', ratio: '1:1 or 9:16', image: '1080 × 1080 px', video: '1:1 or 9:16', placements: ['audience_network'] },
];

/** General Meta file limits shown with the specs. */
export const AD_FILE_LIMITS = {
  image: 'JPG or PNG, at least 600 × 600 px, up to 30 MB. Little or no text on the image works best.',
  video: 'MP4 or MOV (H.264, AAC audio), at least 720 px wide, up to 4 GB. Add captions — most people watch without sound.',
  text: 'Primary text: up to 125 characters show before "See more". Headline: up to 40 characters.',
} as const;

/** The ad's button (Meta call_to_action.type). */
export type AdCallToAction =
  | 'INSTALL_MOBILE_APP'
  | 'SIGN_UP' | 'LEARN_MORE' | 'APPLY_NOW' | 'GET_QUOTE' | 'SUBSCRIBE' | 'DOWNLOAD' | 'GET_OFFER' | 'BOOK_TRAVEL'
  | 'CONTACT_US' | 'SHOP_NOW' | 'MESSAGE_PAGE' | 'WHATSAPP_MESSAGE' | 'BUY_NOW' | 'ORDER_NOW';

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
  BUY_NOW: 'Buy Now',
  ORDER_NOW: 'Order Now',
  INSTALL_MOBILE_APP: 'Install Now',
};

/** Buttons available per objective — mirrors backend MetaAdsService::CALL_TO_ACTIONS (first = default). */
export const AD_CTAS_BY_OBJECTIVE: Record<AdObjective, AdCallToAction[]> = {
  LEAD_GENERATION: ['SIGN_UP', 'LEARN_MORE', 'APPLY_NOW', 'GET_QUOTE', 'SUBSCRIBE', 'DOWNLOAD', 'GET_OFFER', 'BOOK_TRAVEL', 'CONTACT_US'],
  TRAFFIC: ['LEARN_MORE', 'SHOP_NOW', 'SIGN_UP', 'APPLY_NOW', 'GET_QUOTE', 'BOOK_TRAVEL', 'CONTACT_US', 'DOWNLOAD', 'GET_OFFER', 'SUBSCRIBE'],
  MESSAGES: ['LEARN_MORE', 'MESSAGE_PAGE', 'SHOP_NOW'],
  CLICK_TO_WHATSAPP: ['WHATSAPP_MESSAGE'],
  SALES: ['SHOP_NOW', 'BUY_NOW', 'ORDER_NOW', 'GET_OFFER', 'LEARN_MORE', 'SIGN_UP', 'BOOK_TRAVEL', 'SUBSCRIBE'],
  AWARENESS: ['LEARN_MORE', 'CONTACT_US', 'SHOP_NOW', 'SIGN_UP', 'BOOK_TRAVEL'],
  ENGAGEMENT: ['LEARN_MORE', 'CONTACT_US'],
  VIDEO_VIEWS: ['LEARN_MORE', 'SHOP_NOW'],
  APP_PROMOTION: ['INSTALL_MOBILE_APP'],
};

/** GET /social/ads/account — the connected Meta ad account, amounts in major units of its currency. */
export interface AdAccountInfo {
  provider_id?: string;
  checked_at?: string;
  is_prepay_account?: boolean | null;
  available_funds_display?: string | null;
  uncapped?: boolean;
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
  /** 2026-12-02 — interests / job titles / employers picked from Meta's search (exact ids). */
  detailed?: AdDetailedTargeting;
}

export type AdFormat = 'single' | 'carousel' | 'slideshow' | 'experience' | 'collection' | 'catalog' | 'post' | 'flexible';
export type CreativeLibrary = 'adimages' | 'advideos' | 'published_posts' | 'canvases';
export interface CreativeOptions {
  format?: AdFormat;
  application_id?: string;
  post_id?: string;
  canvas_id?: string;
  elements?: string[];
  assets?: string[];
  cards?: { headline: string; image_url: string; link_url?: string }[];
}
export interface AdCreative extends CreativeOptions {
  /** An image ad's image, or a video ad's cover (thumbnail). */
  image_url: string | null;
  /** 2026-12-02 — a video ad's video (uploaded file URL). */
  video_url?: string | null;
  /** 2026-12-02 — where a Traffic / Sales (optionally Awareness) ad sends people. */
  link_url?: string | null;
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

export interface InstantFormInput {
  extra_fields?: string[];
  consent?: { notice: string; checkbox: string; required: boolean };
  completion?: 'NONE' | 'CALL_BUSINESS' | 'VIEW_WEBSITE' | 'BOOK_ON_WEBSITE';
  business_phone?: string;
  name: string;
  locale: 'EN_GB' | 'EN_US' | 'HI_IN';
  mode: 'volume' | 'quality';
  intro: string;
  description: string;
  privacy_url: string;
  email: 'none' | 'personal' | 'work';
  city: boolean;
  otp: 'NOT_ENABLED' | 'OTP_OPTIONAL' | 'OTP_REQUIRED';
  questions: { label: string; options?: string[]; conditional_questions_group_id?: string }[];
  thanks: string;
  follow_up: string;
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
  pixel_id?: string | null;
  conversion_event?: AdConversionEvent | null;
  /** 2026-12-13 — the ad account / Page it ran on (social account ids). */
  ad_account_id?: number | null;
  facebook_page_id?: number | null;
  instagram_account_id?: number | null;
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
  /** 2026-12-02 — a Sales ad's pixel and the event it optimises for. */
  pixel_id?: string | null;
  conversion_event?: AdConversionEvent | null;
  /** 2026-12-13 — launching a saved draft: deleted once live, else it keeps the reason. */
  draft_id?: number | null;
  /** 2026-12-13 — the connected ad account / Facebook Page to use (social account ids; omitted = the first connected). */
  ad_account_id?: number | null;
  facebook_page_id?: number | null;
  instagram_account_id?: number | null;
}

/** 2026-12-13 — a connected ad account or Facebook Page the launch form can choose (GET /social/ads/assets). */
export interface AdAssetOption {
  id: number;
  name: string;
  provider_id: string;
  health_status: string | null;
}

export interface AdAssets {
  ad_accounts: AdAssetOption[];
  pages: (AdAssetOption & { webhooks_subscribed?: boolean | null })[];
  instagram?: { id: number; name: string; linked_page_id: string | null; connected: boolean }[];
  whatsapp_configured?: boolean;
}

export interface MetaCampaignReport {
  from: string;
  to: string;
  spend: number;
  impressions: number;
  leads: number;
  refreshed_at: string;
}

export interface AdDelivery {
  report?: MetaCampaignReport | null;
  campaign_id: number;
  crm_leads?: number | null;
  ad_id: string | null;
  ad_account: string | null;
  error: 'reconnect' | 'no_ad' | 'unavailable' | 'ad_access' | 'permission' | 'rate_limit' | null;
  snapshot: {
    status: string;
    checked_at: string;
    issues: string[];
    impressions: number | null;
    spend?: number | null;
    leads?: number | null;
    report_date: string | null;
    start_time: string | null;
    end_time: string | null;
  } | null;
}

/** 2026-12-13 — the launch form saved to finish and launch later (`form` = the form as left). */
export interface AdCampaignDraft {
  id: number;
  name: string;
  /** Only on GET /drafts/{id} (the list leaves it out to stay small). */
  form?: Record<string, unknown>;
  /** Why the last launch from this draft failed. */
  last_error: string | null;
  last_error_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface AdCampaign {
  report?: MetaCampaignReport | null;
  ad_account_id?: number | null;
  crm_leads?: number | null;
  objective_results?: number | null;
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
