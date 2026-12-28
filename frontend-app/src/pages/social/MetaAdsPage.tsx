import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import './metaAdsLayout.css';
import {
  AlertCircle,
  BarChart3,
  CalendarClock,
  ExternalLink,
  Loader2,
  Pause,
  Play,
  Rocket,
  Save,
  Share2,
  Sparkles,
  Trash2,
  UploadCloud,
  X,
} from 'lucide-react';
import { useAuth } from '../../core/context/AuthContext';
import { useTenant } from '../../core/context/TenantContext';
import adsService, { newLaunchKey } from '../../services/adsService';
import { AdDeliveryStatus } from '../../components/social/AdDeliveryStatus';
import { setupHint, useAdDelivery } from '../../components/social/useAdDelivery';
import SyncMetaReports from './SyncMetaReports';
import { AdPageSetup } from '../../components/social/AdPageSetup';
import socialService from '../../services/socialService';
import { GateNoticeModal, SelectClientNotice, type GateNoticeAction } from '../../components/common/ActionGate';
import { useClientGate } from '../../components/common/actionGateHooks';
import { connectionStatusOf, type SocialAccount } from '../../types/social';
import aiService from '../../services/aiService';
import AdAutofill from '../../components/social/AdAutofill';
import CampaignAssistant, { type CampaignPlan } from '../../components/social/CampaignAssistant';
import mediaService from '../../services/mediaService';
import LeadFollowUp, { useCanFollowUp, type FollowUpDraft } from './LeadFollowUp';
import { TableCard, inputClass } from '../../components/common/Card';
import { ClearFiltersButton, Pagination, SearchInput, StatusFilterSelect } from '../../components/common/DataTableControls';
import AdPreview from '../../components/social/AdPreview';
import OrganicPostModal from '../../components/social/OrganicPostModal';
import OrganicPostsPanel from '../../components/social/OrganicPostsPanel';
import type { OrganicPost } from '../../types/organic';
import { extractErrorCode, extractErrorMessage, extractFieldErrors } from '../../utils/apiError';
import { socialConnectionError, type SocialConnectionErrorInfo } from '../../utils/socialConnectionError';
import SocialReconnectNotice from '../../components/social/SocialReconnectNotice';
import { META_SETUP_ITEMS } from '../../components/social/MetaSetupGuide';
import MetaPaymentSteps, { metaBillingUrl } from '../../components/social/MetaPaymentSteps';
import MetaOpportunities, { AccountScore } from '../../components/social/MetaOpportunities';
import CampaignAdvice from '../../components/social/CampaignAdvice';
import { indigo, activeGradient } from '../../theme/signalIndigo';
import { AD_CONVERSION_EVENT_LABELS, AD_CTA_LABELS, AD_CTAS_BY_OBJECTIVE, AD_GENDER_LABELS, AD_OBJECTIVE_HELP, AD_OBJECTIVE_LABELS, AD_PLACEMENT_GROUPS, AD_PLACEMENT_LABELS, WEBSITE_OBJECTIVES, formatAdMoney } from '../../types/ads';
import type { AdAccountInfo, AdAssets, AdBudgetType, AdCallToAction, AdCampaign, AdCampaignDraft,AdConversionEvent, AdCustomLocation, AdDetailedTargeting, AdGender, AdLocation, AdObjective, AdPixel, AdPlacement, LaunchCampaignPayload, TargetingSpecs } from '../../types/ads';
import AdDetailedTargetingPicker from '../../components/social/AdDetailedTargetingPicker';
import AdCreativeSpecs from '../../components/social/AdCreativeSpecs';
import AdLocationPicker from '../../components/social/AdLocationPicker';
import { LandingGenerator, PublishedPages } from '../../components/social/AdLandingPages';
import InstantFormBuilder from '../../components/social/InstantFormBuilder';
import CreativeFormatPicker from '../../components/social/CreativeFormatPicker';
import { creativeOptions, formatError, isExperience, usesUpload, formats } from '../../components/social/creativeOptions';
import type { AdDelivery, CreativeOptions, InstantFormInput } from '../../types/ads';
import AdAudienceEstimate from '../../components/social/AdAudienceEstimate';
import { AD_COPY_TONES, TARGET_GOAL_LABELS } from '../../types/ai';
import type { AdCopyTone, AdCopyVariant, TargetGoal } from '../../types/ai';
import type { MediaType } from '../../types/media';
import DismissibleAlert from '../../components/common/DismissibleAlert';

const STATUS_BADGE: Record<AdCampaign['status'], string> = {
  LAUNCHING: 'bg-sky-50 text-sky-700 ring-sky-600/20',
  ACTIVE: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
  PAUSED: 'bg-slate-100 text-slate-600 ring-slate-500/20',
  FAILED: 'bg-red-50 text-red-700 ring-red-600/20',
  UNCONFIRMED: 'bg-amber-50 text-amber-700 ring-amber-600/20',
  UNAVAILABLE: 'bg-slate-100 text-slate-500 ring-slate-400/20',
};

/** Global Table Filters refactor — Meta Ads had no filter controls at all before this. */
const CAMPAIGN_STATUS_OPTIONS = [
  { value: 'ACTIVE', label: 'Campaign enabled' },
  { value: 'PAUSED', label: 'Paused' },
  { value: 'LAUNCHING', label: 'Launching' },
  { value: 'FAILED', label: 'Failed' },
  { value: 'UNCONFIRMED', label: 'Unconfirmed' },
  { value: 'UNAVAILABLE', label: 'Unavailable' },
];

/** Phase 10 Task 2 — only these can be paused/resumed (backend MetaAdsService::changeStatus()). */
function canToggle(campaign: AdCampaign): boolean {
  return campaign.status === 'ACTIVE' || campaign.status === 'PAUSED';
}

const OUTCOME_UNKNOWN_LAUNCH =
  'Meta did not confirm the launch. It was not resent automatically — check Meta Ads Manager before launching again.';
const OUTCOME_UNKNOWN_CHANGE =
  'Meta did not confirm the change, so the status was left unchanged. Check Meta Ads Manager; repeating the action is safe.';

function errorStatus(err: unknown): number | undefined {
  return (err as { response?: { status?: number } } | null)?.response?.status;
}

/** The campaign row a 409/502 campaign-state error carries (backend AdCampaignConflict). */
function errorCampaign(err: unknown): AdCampaign | undefined {
  return (err as { response?: { data?: { data?: AdCampaign } } } | null)?.response?.data?.data;
}

/** Owner request (2026-09-30): the ad account's own currency (INR when not known), no longer a hard-coded "$". */
function formatMoney(value: number, currency?: string | null): string {
  return formatAdMoney(value, currency);
}

function formatDate(value: string | null): string {
  if (!value) return '—';
  return new Date(value).toLocaleString();
}

/** Parses a comma-separated free-text field into a trimmed, de-duplicated string list. */
function parseList(value: string): string[] {
  return Array.from(
    new Set(
      value
        .split(',')
        .map((v) => v.trim())
        .filter(Boolean),
    ),
  );
}

interface WizardState {
  objective: AdObjective;
  /** Phase B: per day, or one total amount for the whole schedule. */
  budget_type: AdBudgetType;
  daily_budget: string;
  lifetime_budget: string;
  /** datetime-local values ("" = start now / no end date). */
  start_time: string;
  end_time: string;
  cpl_threshold: string;
  /** Countries / states / cities from Meta's location search (owner request 2026-09-30). */
  locations: AdLocation[];
  /** Pinned points with a radius, e.g. the user's current location (Phase A, 2026-10-15). */
  custom_locations: AdCustomLocation[];
  gender: AdGender;
  age_min: string;
  age_max: string;
  interests: string;
  /** 2026-12-02 — interests / job titles / employers picked from Meta's search. */
  detailed: AdDetailedTargeting;
  aiInterestIds?: string[];
  interestSuggestions?: string[];
  /** Uploaded creative — see mediaService/SocialMediaController. Replaces the prior free-text "Image URL" field. */
  media_url: string | null;
  media_type: MediaType | null;
  /** 2026-12-02 — a video ad's cover image (optional; Meta's own thumbnail otherwise). */
  cover_url: string | null;
  /** The uploaded image's pixel size, to check it against the placements. */
  image_size: { width: number; height: number } | null;
  /** 2026-12-02 — where a Traffic / Sales / Awareness ad sends people. */
  link_url: string;
  /** 2026-12-02 — a Sales ad's pixel and the event it optimises for. */
  pixel_id: string;
  conversion_event: AdConversionEvent;
  campaign_name: string;
  /** Social/Ads Launcher Overhaul — Step 1. Separate from campaign_name on purpose: the AI prompt needs the actual business/product being advertised, not the campaign's internal label (the two were previously conflated — see the module audit). */
  business_name: string;
  target_industry: string;
  ai_language: string;
  ai_intent: string;
  ai_custom: string;
  ai_audience: string;
  /** Free text, e.g. "50% off", "New 2BHK flat batch opening" — optional AI-prompt token. */
  offer_details: string;
  /** Shapes AI copy style only (organic engagement vs paid conversion framing) — launching from THIS wizard always creates a paid Meta campaign regardless of this value; see the Target Goal field's inline note. */
  target_goal: TargetGoal;
  headline: string;
  primary_text: string;
  /** automatic = Advantage+ placements (every Facebook / Instagram placement). */
  placement_mode: 'automatic' | 'manual';
  placements: AdPlacement[];
  /** The ad's button (owner request 2026-09-30). */
  call_to_action: AdCallToAction;
  /** QA fixes (2026-10-14): the instant form a lead ad opens. */
  lead_gen_form_id: string;
  instant_draft?: InstantFormInput;
  options: CreativeOptions;
  /** 2026-10-19 (Click-to-WhatsApp): greeting + pre-filled customer message. */
  welcome_message: string;
  autofill_message: string;
  /** 2026-12-13 — the connected ad account / Facebook Page to use (null = the first connected). */
  ad_account_id: number | null;
  facebook_page_id: number | null;
  instagram_account_id: number | null;
}

function targetingFromForm(form: WizardState): TargetingSpecs {
  return {
    locations: form.locations.map(({ key, type, name, radius_km, region, country_name }) => {
      // 2026-12-02: an area with a km radius goes to Meta as its address, so send the full name (area, state, country).
      const area = type === 'zip' || type === 'neighborhood' || type === 'subcity';
      const fullName = area && radius_km ? [name, region, country_name].filter(Boolean).join(', ') : name;
      return { key, type, name: fullName, ...((type === 'city' || area) && radius_km ? { radius_km } : {}) };
    }),
    custom_locations: form.custom_locations,
    gender: form.gender,
    age_min: Number(form.age_min),
    age_max: Number(form.age_max),
    interests: parseList(form.interests),
    ...(Object.values(form.detailed).some((list) => (list ?? []).length > 0) ? { detailed: form.detailed } : {}),
  };
}

/** The targeting to estimate, or null while the form cannot describe a valid audience yet. */
function estimableTargeting(form: WizardState): TargetingSpecs | null {
  const ageMin = Number(form.age_min);
  const ageMax = Number(form.age_max);
  const agesOk = Number.isInteger(ageMin) && Number.isInteger(ageMax) && ageMin >= 13 && ageMax <= 65 && ageMin <= ageMax;
  const pinsOk = form.custom_locations.every((pin) => pin.radius_km >= 1 && pin.radius_km <= 80);

  return agesOk && pinsOk && (form.locations.length > 0 || form.custom_locations.length > 0) ? targetingFromForm(form) : null;
}

/**
 * 2026-12-05 (owner: "₹100 dalu to Facebook jaise dikhe kitne log dekhenge") — the per-day amount Meta's estimate is
 * read at: the daily budget, or a total budget spread over the campaign's days (needs an end date). Null = no estimate yet.
 */
function estimateBudget(form: WizardState): { daily: number; days: number | null } | null {
  if (form.budget_type === 'daily') {
    const daily = Number(form.daily_budget);
    return Number.isFinite(daily) && daily >= 1 ? { daily, days: null } : null;
  }
  const total = Number(form.lifetime_budget);
  const start = form.start_time ? new Date(form.start_time) : new Date();
  const end = form.end_time ? new Date(form.end_time) : null;
  if (!Number.isFinite(total) || total <= 0 || !end || Number.isNaN(start.getTime()) || Number.isNaN(end.getTime()) || end <= start) return null;
  const days = Math.max(1, Math.ceil((end.getTime() - start.getTime()) / 86_400_000));
  const daily = Math.round((total / days) * 100) / 100;
  return daily >= 1 ? { daily, days } : null;
}

const WIZARD_DEFAULTS: WizardState = {
  options: {},
  objective: 'LEAD_GENERATION',
  lead_gen_form_id: '',
  welcome_message: '',
  autofill_message: '',
  budget_type: 'daily',
  daily_budget: '',
  lifetime_budget: '',
  start_time: '',
  end_time: '',
  cpl_threshold: '',
  locations: [{ key: 'IN', name: 'India', type: 'country', country_code: 'IN', country_name: 'India' }],
  custom_locations: [],
  gender: 'all',
  age_min: '18',
  age_max: '65',
  interests: '',
  detailed: {},
  media_url: null,
  media_type: null,
  cover_url: null,
  image_size: null,
  link_url: '',
  pixel_id: '',
  conversion_event: 'PURCHASE',
  campaign_name: '',
  business_name: '',
  ai_language: 'English',
  ai_intent: 'Qualified enquiry',
  ai_custom: '',
  ai_audience: '',
  target_industry: '',
  offer_details: '',
  target_goal: 'PAID_LEAD_AD',
  headline: '',
  primary_text: '',
  placement_mode: 'automatic',
  placements: [],
  call_to_action: 'SIGN_UP',
  ad_account_id: null,
  facebook_page_id: null,
  instagram_account_id: null,
};

/** Which wizard step owns a backend validation field (422 `errors` keys). */
function stepOfField(field: string): number {
  if (field === 'pixel_id' || field === 'conversion_event') return 0;
  if (field.startsWith('targeting_specs') || field.startsWith('placements')) return 1;
  if (field.startsWith('creative')) return 2;
  return 0;
}

const WIZARD_STEPS = ['Objective & Budget', 'Audience Targeting', 'Creative & Hook Copy'] as const;

const goalUnits: Partial<Record<AdObjective, string>> = { APP_PROMOTION: 'install', VIDEO_VIEWS: 'ThruPlay', ENGAGEMENT: 'engagement' };

function CampaignResults({ campaign, row, failed }: { campaign: AdCampaign; row?: AdDelivery; failed: boolean }) {
  const unit = goalUnits[campaign.objective];
  const leadAd = campaign.objective === 'LEAD_GENERATION';
  const crm = row?.crm_leads === undefined ? campaign.crm_leads : row.crm_leads;
  const latest = !row?.report || (campaign.report && campaign.report.refreshed_at > row.report.refreshed_at) ? campaign.report : row.report;
  const report = leadAd ? latest : null;
  const hasGuardData = (!leadAd && !!campaign.last_checked_at) || campaign.spend > 0 || campaign.leads > 0 || campaign.impressions > 0;
  // If the guard has never synced, use only paired figures from the linked ad's own daily report.
  const ad = !report && !hasGuardData && leadAd && row?.snapshot?.spend != null ? row.snapshot : null;
  const spend = report ? report.spend : ad ? ad.spend : hasGuardData ? campaign.spend : null;
  const count = report ? report.leads : ad ? ad.leads : unit ? campaign.objective_results : hasGuardData ? campaign.leads : null;
  const cost = report || ad || unit ? (count && spend != null ? spend / count : null) : hasGuardData ? campaign.cpl : null;
  const pending = !report && !hasGuardData && !ad && (campaign.status === 'ACTIVE' || campaign.status === 'PAUSED');
  return <>
    <td data-label="Spend" className="px-4 py-3 text-slate-700">
      {spend != null ? formatMoney(spend, campaign.currency) : pending ? 'Sync pending' : '—'}
      {report && <span className="block text-xs text-slate-500" title={'Last record updated ' + formatDate(report.refreshed_at)}>
        {report.from} to {report.to}<br />{report.impressions.toLocaleString('en-IN')} impressions
      </span>}
      {leadAd && !report && hasGuardData && <span className="block text-xs text-slate-500">Last daily check</span>}
      {ad && <span className="block text-xs text-slate-500">{failed || row?.error ? 'Last known ad' : 'Ad'} · {ad.report_date || formatDate(ad.checked_at)}</span>}
    </td>
    <td data-label="Results" className="px-4 py-3 text-slate-700">
      {leadAd && crm != null && <p className="whitespace-nowrap font-medium text-emerald-800">{crm} CRM {crm === 1 ? 'lead' : 'leads'} · all time</p>}
      {leadAd && crm === null && row?.ad_id && <p className="text-xs text-slate-500">CRM match unavailable</p>}
      {leadAd ? <span className="text-xs text-slate-600">{ad ? 'Meta ad' : 'Meta'} leads · {count ?? '—'}</span> : <>
        {count ?? '—'}
        <span className="block text-xs text-slate-500">{unit ? unit + (count === 1 ? '' : 's') : ['MESSAGES', 'CLICK_TO_WHATSAPP'].includes(campaign.objective) ? 'chats' : 'leads'}</span>
      </>}
    </td>
    <td data-label="Cost per result" className="px-4 py-3 text-slate-700">{cost !== null ? formatMoney(cost, campaign.currency) : '—'}</td>
  </>;
}

const GEOCODE_HELP = 'In Audience Targeting, choose “Use coordinates” on the affected area to keep its radius, or select “Area only” to target the neighborhood without a radius.';

/**
 * Social Media Marketing & Meta Ads Automation Expansion — Phase 3.
 * 3-step campaign creation wizard (spec item 3). All three steps' fields
 * are kept in ONE piece of state (rather than three separate forms) so
 * Back/Next never loses what the tenant already typed — Next only
 * validates the CURRENT step's fields, not the whole form, so a tenant
 * can move forward without having touched a later step yet.
 */
function LaunchWizardModal({
  onClose,
  onLaunched,
  canManageSocialAccounts = false,
  initial = null,
  draftId: initialDraftId = null,
  onDraftSaved,
}: {
  onClose: () => void;
  onLaunched: (draft?: FollowUpDraft) => void;
  canManageSocialAccounts?: boolean;
  /** Phase B "Run again": the form starts from an earlier campaign. */
  initial?: Partial<WizardState> | null;
  /** 2026-12-13 — the draft this form was opened from (saved over; deleted once launched). */
  draftId?: number | null;
  onDraftSaved?: () => void;
}) {
  const [step, setStep] = useState(0);
  const canFollowUp = useCanFollowUp();
  const [shareOffer, setShareOffer] = useState(false);
  const [assistant, setAssistant] = useState(false);
  const [building, setBuilding] = useState(false);
  const [form, setForm] = useState<WizardState>(() => ({ ...WIZARD_DEFAULTS, ...initial }));
  const format = form.options?.format ?? 'single';
  const upload = usesUpload(format);
  const existingPost = format === 'post';
  const appAd = form.objective === 'APP_PROMOTION';
  const showWebsite = !existingPost && !isExperience(format) && !['MESSAGES', 'CLICK_TO_WHATSAPP'].includes(form.objective);
  const leadAd = form.objective === 'LEAD_GENERATION';
  const needsWebsite = leadAd || appAd || WEBSITE_OBJECTIVES.includes(form.objective);
  // 2026-12-13 (owner): save the form as a draft at any step, to launch it later.
  const [draftId, setDraftId] = useState<number | null>(initialDraftId);
  const [isSavingDraft, setIsSavingDraft] = useState(false);
  const [draftNote, setDraftNote] = useState<{ ok: boolean; text: string } | null>(null);
  const saveDraft = (quiet = false): Promise<void> => {
    if (!quiet) {
      setIsSavingDraft(true);
      setDraftNote(null);
    }
    return adsService
      .saveDraft(form.campaign_name.trim(), form, draftId)
      .then((draft) => {
        setDraftId(draft.id);
        if (!quiet) setDraftNote({ ok: true, text: `Draft saved at ${new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}. Find it under Drafts to launch later.` });
        onDraftSaved?.();
      })
      .catch((err: unknown) => {
        if (!quiet) setDraftNote({ ok: false, text: extractErrorMessage(err, 'Could not save the draft.') });
      })
      .finally(() => {
        if (!quiet) setIsSavingDraft(false);
      });
  };
  const [stepError, setStepError] = useState<string | null>(null);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [publishing, setPublishing] = useState(false);
  const [preparingMedia, setPreparingMedia] = useState(false);
  const [submitError, setSubmitError] = useState<string | null>(null);
  // Phase 9 Task 2 — the Ad Account connection expired/was revoked: shown
  // with a reconnect link; the wizard (and everything typed) stays open.
  const [connectionError, setConnectionError] = useState<SocialConnectionErrorInfo | null>(null);
  // Phase 10 Task 2 — one Idempotency-Key per launch attempt, kept until a
  // definitive answer: a lost response or double submit replays the stored
  // launch instead of creating a second campaign at Meta.
  const launchKey = useRef<string | null>(null);
  // Owner request (2026-09-30): errors shown where they belong — per field, and
  // at the top of the form with the view scrolled to them.
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const topRef = useRef<HTMLDivElement>(null);
  const showTop = () => topRef.current?.scrollIntoView?.({ behavior: 'smooth', block: 'start' });
  const fieldError = (...prefixes: string[]) => Object.entries(fieldErrors).find(([k]) => prefixes.some((p) => k === p || k.startsWith(`${p}.`)))?.[1] ?? null;
  // The connected ad account: its currency (INR for an Indian ad account), status and spend cap.
  const [accountInfo, setAccountInfo] = useState<AdAccountInfo | null>(null);
  const [accountInfoError, setAccountInfoError] = useState<string | null>(null);
  const [billingRefresh, setBillingRefresh] = useState(0);
  useEffect(() => {
    let cancelled = false;
    Promise.resolve()
      .then(() => (form.ad_account_id ? adsService.account(form.ad_account_id) : adsService.account()))
      .then((info) => {
        if (!cancelled) setAccountInfo(info);
      })
      .catch((err: unknown) => {
        if (!cancelled) setAccountInfoError(extractErrorMessage(err, 'Could not read the Meta ad account.'));
      });
    return () => {
      cancelled = true;
    };
  }, [form.ad_account_id, billingRefresh]);
  const currency = accountInfo?.currency ?? 'INR';

  // 2026-12-13 (owner): a client may have several ad accounts / Pages connected — the form lets them choose.
  // Until one is chosen the server uses the first connected one, which the pickers show as selected.
  const [assets, setAssets] = useState<AdAssets | null>(null);
  useEffect(() => {
    let cancelled = false;
    Promise.resolve()
      .then(() => adsService.assets())
      .then((rows) => {
        if (!cancelled && rows && Array.isArray(rows.ad_accounts) && Array.isArray(rows.pages)) setAssets(rows);
      })
      .catch(() => undefined);
    return () => {
      cancelled = true;
    };
  }, []);
  const selectedAdAccountId = form.ad_account_id ?? assets?.ad_accounts[0]?.id ?? null;
  const selectedAdAccount = assets?.ad_accounts.find(a => a.id === selectedAdAccountId);
  const selectedPageId = form.facebook_page_id ?? assets?.pages[0]?.id ?? null;
  const selectedPage = assets?.pages.find(p => p.id === selectedPageId);
  const usesInstagram = form.placement_mode === 'automatic' || form.placements.some(p =>
    p.startsWith('instagram_') || (p === 'whatsapp_status' && form.objective === 'CLICK_TO_WHATSAPP'));
  const profiles = assets?.instagram?.filter(ig => ig.linked_page_id === selectedPage?.provider_id && ig.connected) ?? [];

  const [tone, setTone] = useState<AdCopyTone>('Professional');
  const [aiVariants, setAiVariants] = useState<AdCopyVariant[]>([]);
  const [aiProvider, setAiProvider] = useState<string | null>(null);
  const [isGeneratingAi, setIsGeneratingAi] = useState(false);
  const [aiError, setAiError] = useState<string | null>(null);

  // Media Upload API (Step 2). fileInputRef lets the dropzone's whole
  // clickable area open the native file picker via a hidden <input>,
  // rather than relying on the browser's own (visually inconsistent)
  // file-input chrome.
  const fileInputRef = useRef<HTMLInputElement>(null);
  const [isUploadingMedia, setIsUploadingMedia] = useState(false);
  const [uploadProgress, setUploadProgress] = useState(0);
  const [mediaError, setMediaError] = useState<string | null>(null);

  // QA fixes (2026-10-14): the Page's instant forms for a lead-generation ad.
  const [leadForms, setLeadForms] = useState<{ id: string; name: string }[] | null>(null);
  const [formListError, setFormListError] = useState(false);
  useEffect(() => {
    if (form.objective !== 'LEAD_GENERATION' || leadForms !== null) return;
    let current = true;
    Promise.resolve()
      .then(() => (form.facebook_page_id ? adsService.leadForms(form.facebook_page_id) : adsService.leadForms()))
      .then((rows) => { if (current) { setFormListError(false); setLeadForms(rows ?? []); } })
      .catch(() => { if (current) { setFormListError(true); setLeadForms([]); } });
    return () => { current = false; };
  }, [form.objective, form.facebook_page_id, leadForms]);

  // 2026-12-02: the ad account's pixels, for a Sales ad.
  const [pixels, setPixels] = useState<AdPixel[] | null>(null);
  const [pixelsError, setPixelsError] = useState<string | null>(null);
  useEffect(() => {
    if (form.objective !== 'SALES' || pixels !== null) return;
    Promise.resolve()
      .then(() => (form.ad_account_id ? adsService.pixels(form.ad_account_id) : adsService.pixels()))
      .then((rows) => {
        setPixels(rows);
        if (rows.length === 1) setForm((prev) => (prev.pixel_id ? prev : { ...prev, pixel_id: rows[0].id }));
      })
      .catch((err: unknown) => {
        setPixels([]);
        setPixelsError(extractErrorMessage(err, 'Could not read the pixels of the ad account.'));
      });
  }, [form.objective, form.ad_account_id, pixels]);

  // A form belongs to one Page and a pixel to one ad account: changing either reloads its list.
  const chooseAdAccount = (id: number) => {
    if (id === selectedAdAccountId) return;
    update({ ad_account_id: id, pixel_id: '', options: { ...form.options, assets: undefined, application_id: undefined } });
    setAccountInfo(null);
    setAccountInfoError(null);
    setPixels(null);
    setPixelsError(null);
  };
  const choosePage = (id: number) => {
    if (id === selectedPageId) return;
    update({ facebook_page_id: id, lead_gen_form_id: '', instagram_account_id: null, instant_draft: undefined,
      options: { ...form.options, post_id: undefined, canvas_id: undefined, elements: undefined } });
    setLeadForms(null);
  };

  const update = (patch: Partial<WizardState>) => setForm((prev) => {
    const next = { ...prev, ...patch };
    if (patch.objective && patch.objective !== prev.objective) {
      next.options = {};
      if (next.objective === 'APP_PROMOTION' || prev.objective === 'APP_PROMOTION') next.link_url = '';
    }
    // A button the new objective does not offer falls back to that objective's default.
    if (!AD_CTAS_BY_OBJECTIVE[next.objective].includes(next.call_to_action)) next.call_to_action = AD_CTAS_BY_OBJECTIVE[next.objective][0];
    return next;
  });

  function fillCampaign({ draft, locations, targeting, language, start, media, website, privacy }: CampaignPlan) {
    const manual = (form.detailed.interests ?? []).filter(item => !form.aiInterestIds?.includes(item.id));
    const added = targeting.interests.filter(item => !manual.some(old => old.id === item.id)).slice(0, Math.max(0, 50 - manual.length));
    // Only whitelist creative and planning fields. Keep the user's account, spend controls and identity.
    update({
      detailed: { ...form.detailed, interests: [...manual, ...added] },
      aiInterestIds: added.map(item => item.id), interestSuggestions: targeting.unmatched,
      campaign_name: draft.campaign_name, business_name: draft.business_name, target_industry: draft.industry,
      ai_language: language, headline: draft.headline, primary_text: draft.primary_text, call_to_action: draft.button,
      locations, custom_locations: [], start_time: form.start_time || start,
      ...(website && showWebsite && !form.link_url ? { link_url: website } : {}),
      ...(media && form.objective !== 'VIDEO_VIEWS' ? {
        media_url: media.url, media_type: media.type, image_size: null, cover_url: null,
      } : {}),
      ...(draft.greeting ? { welcome_message: draft.greeting, autofill_message: draft.customer_message ?? '' } : {}),
      ...(leadAd && draft.form && selectedPageId ? {
        facebook_page_id: selectedPageId, lead_gen_form_id: '',
        instant_draft: {
          locale: language === 'Hindi' ? 'HI_IN' : 'EN_GB', mode: 'volume',
          email: 'none', city: false, otp: 'NOT_ENABLED', follow_up: '',
          ...form.instant_draft, ...draft.form,
          privacy_url: form.instant_draft?.privacy_url || privacy || '',
        },
      } : {}),
    });
    setStepError(null);
    setFieldErrors({});
    if (media && form.objective !== 'VIDEO_VIEWS') readDimensions(media.url);
  }

  const handleGenerateAi = () => {
    if (!form.business_name.trim() || !form.target_industry.trim()) {
      setAiError('Enter a business name and a target industry above before generating.');
      return;
    }
    setAiError(null);
    setIsGeneratingAi(true);
    aiService
      .generate({
        business_name: form.business_name.trim(),
        target_industry: form.target_industry.trim(),
        offer_details: form.offer_details.trim(),
        target_goal: form.target_goal,
        tone,
      })
      .then((result) => {
        setAiVariants(result.variants);
        setAiProvider(result.provider);
      })
      .catch((err: unknown) => setAiError(extractErrorMessage(err, 'Failed to generate ad copy.')))
      .finally(() => setIsGeneratingAi(false));
  };

  const applyAiVariant = (variant: AdCopyVariant) => {
    update({ headline: variant.hook, primary_text: `${variant.caption}\n\n${variant.cta}` });
  };

  function readDimensions(url: string) {
    if (typeof Image === 'undefined') return;
    const img = new Image();
    img.onload = () => setForm(prev => prev.media_url === url
      ? { ...prev, image_size: { width: img.naturalWidth, height: img.naturalHeight } } : prev);
    img.src = url;
  }

  const handleFileSelected = (file: File | undefined | null) => {
    if (!file) return;

    setMediaError(null);
    setIsUploadingMedia(true);
    setUploadProgress(0);

    mediaService
      .upload(file, setUploadProgress)
      .then((uploaded) => {
        update({ media_url: uploaded.url, media_type: uploaded.type, image_size: null });
        // 2026-12-02: read the image's pixel size to check it against the placements (AdCreativeSpecs).
        if (uploaded.type !== 'video') readDimensions(uploaded.url);
      })
      .catch((err: unknown) => setMediaError(extractErrorMessage(err, 'Failed to upload media.')))
      .finally(() => setIsUploadingMedia(false));
  };

  // 2026-12-02 — a video ad's cover image.
  const coverInputRef = useRef<HTMLInputElement>(null);
  const [isUploadingCover, setIsUploadingCover] = useState(false);
  const handleCoverSelected = (file: File | undefined | null) => {
    if (!file) return;
    setMediaError(null);
    setIsUploadingCover(true);
    mediaService
      .upload(file, () => undefined)
      .then((uploaded) => {
        if (uploaded.type === 'video') {
          setMediaError('The cover must be an image (JPG or PNG).');
          return;
        }
        update({ cover_url: uploaded.url });
      })
      .catch((err: unknown) => setMediaError(extractErrorMessage(err, 'Failed to upload the cover image.')))
      .finally(() => setIsUploadingCover(false));
  };

  const handleRemoveMedia = () => {
    update({ media_url: null, media_type: null, cover_url: null, image_size: null });
    setMediaError(null);
    if (fileInputRef.current) fileInputRef.current.value = '';
  };

  const validateStep = (): string | null => {
    if (step === 0) {
      if (!form.campaign_name.trim()) return 'Campaign name is required.';
      const lifetime = form.budget_type === 'lifetime';
      const budgetText = lifetime ? form.lifetime_budget : form.daily_budget;
      const budget = Number(budgetText);
      if (!budgetText || Number.isNaN(budget) || budget <= 0) return lifetime ? 'Enter a total budget greater than 0.' : 'Enter a daily budget greater than 0.';
      const start = form.start_time ? new Date(form.start_time) : null;
      const end = form.end_time ? new Date(form.end_time) : null;
      if (start && start.getTime() < Date.now() - 10 * 60_000) return 'The start date cannot be in the past.';
      if (lifetime && !end) return 'A total budget needs an end date.';
      if (end && end.getTime() <= Math.max(Date.now(), start?.getTime() ?? 0)) return 'The end date must be after the start date and in the future.';
      if (!lifetime && end && end.getTime() - (start?.getTime() ?? Date.now()) <= 24 * 3_600_000) return 'With a daily budget the campaign must run for more than 24 hours. Pick a later end date, or use a total budget.';
      if (form.cpl_threshold && Number.isNaN(Number(form.cpl_threshold))) return 'CPL threshold must be a number.';
      if (form.objective === 'SALES' && !form.pixel_id) return 'Choose the Meta pixel installed on your website (Sales ads count purchases with it).';
      if (accountInfo?.runnable === false) return `The connected Meta ad account is ${accountInfo.account_status_label ?? 'not active'}, so campaigns cannot run. Resolve it in Meta Ads Manager first.`;
      if (form.objective === 'CLICK_TO_WHATSAPP' && assets?.whatsapp_configured === false) return 'Configure a WhatsApp Business number in WhatsApp Setup first.';
      if (usesInstagram && form.instagram_account_id && assets?.instagram && !profiles.some(ig => ig.id === form.instagram_account_id)) return 'Choose an available Instagram profile for this Page or select Automatic.';
      if (accountInfo?.remaining_spend_cap != null && budget > accountInfo.remaining_spend_cap) {
        return `The ${lifetime ? 'total' : 'daily'} budget is more than the ${formatMoney(accountInfo.remaining_spend_cap, currency)} left before the ad account's spend cap.`;
      }
    }
    if (step === 1) {
      if (form.locations.length === 0 && form.custom_locations.length === 0) return 'Choose at least one location (country, state, city or your current location).';
      if (form.custom_locations.some((pin) => !Number.isInteger(pin.radius_km) || pin.radius_km < 1 || pin.radius_km > 80)) return 'The radius around a pinned location must be 1 to 80 km.';
      if (form.placement_mode === 'manual' && form.placements.length === 0) return 'Choose at least one placement, or use automatic placements.';
      const ageMin = Number(form.age_min);
      const ageMax = Number(form.age_max);
      if (!Number.isInteger(ageMin) || ageMin < 13 || ageMin > 65) return 'Minimum age must be between 13 and 65.';
      if (!Number.isInteger(ageMax) || ageMax < 13 || ageMax > 65) return 'Maximum age must be between 13 and 65.';
      if (ageMax < ageMin) return 'Maximum age cannot be less than minimum age.';
    }
    if (step === 2) {
      if (!existingPost && !form.headline.trim()) return 'Headline is required.';
      if (!existingPost && !form.primary_text.trim()) return 'Primary text is required.';
      const link = showWebsite ? form.link_url.trim() : '';
      const problem = formatError(form.options, form.objective, link, form.media_url, form.media_type);
      if (problem) return problem;
      if (leadAd) {
        let host = '';
        try {
          host = new URL(link).hostname.replace(/\.+$/, '');
        } catch {
          return 'Enter the advertiser’s website address or generate a landing page below the primary text.';
        }
        if (/(^|\.)(facebook\.com|fb\.com|fb\.me|instagram\.com)$/i.test(host)) {
          return 'Use an external website or landing page for this lead ad, not a Facebook or Instagram link.';
        }
      }
      if (leadAd && form.instant_draft) return 'Publish the new form or discard its draft before launching.';
      if (leadAd && !form.lead_gen_form_id) return 'Choose or create an instant form for this Page.';
      if (showWebsite && WEBSITE_OBJECTIVES.includes(form.objective) && !link) return 'Enter the website address people go to when they tap the ad.';
      if (link && !/^https?:\/\/[^\s.]+\.[^\s]+$/i.test(link)) return 'The website address must start with https:// (e.g. https://www.yoursite.com/offer).';
    }
    return null;
  };

  const goNext = () => {
    const error = validateStep();
    if (error) {
      setStepError(error);
      showTop();
      return;
    }
    setStepError(null);
    setStep((s) => Math.min(s + 1, WIZARD_STEPS.length - 1));
  };

  const goBack = () => {
    setStepError(null);
    setStep((s) => Math.max(s - 1, 0));
  };

  const handleLaunch = () => {
    const error = validateStep();
    if (error) {
      setStepError(error);
      showTop();
      return;
    }

    const payload: LaunchCampaignPayload = {
      campaign_name: form.campaign_name.trim(),
      objective: form.objective,
      budget_type: form.budget_type,
      daily_budget: form.budget_type === 'daily' ? Number(form.daily_budget) : null,
      lifetime_budget: form.budget_type === 'lifetime' ? Number(form.lifetime_budget) : null,
      start_time: form.start_time ? toOffsetIso(form.start_time) : null,
      end_time: form.end_time ? toOffsetIso(form.end_time) : null,
      cpl_threshold: form.cpl_threshold ? Number(form.cpl_threshold) : null,
      targeting_specs: targetingFromForm(form),
      creative: {
        // Populated by the upload dropzone (mediaService/SocialMediaController)
        // rather than typed by hand — see the module audit's gap analysis,
        // item [C]-1. Field name kept as image_url on the wire: the
        // backend (AdCampaignController/MetaAdsService) is unchanged by
        // this refactor and still expects that key.
        // 2026-12-02: a video ad sends the video (and its optional cover as image_url).
        ...creativeOptions(form.options, form.objective),
        image_url: !upload ? null : form.media_type === 'video' ? form.cover_url : form.media_url,
        video_url: upload && form.media_type === 'video' ? form.media_url : null,
        link_url: showWebsite ? form.link_url.trim() || null : null,
        headline: existingPost ? form.campaign_name.trim() : form.headline.trim(),
        primary_text: existingPost ? 'Existing Page post ' + form.options.post_id : form.primary_text.trim(),
        call_to_action: form.call_to_action,
        lead_gen_form_id: form.objective === 'LEAD_GENERATION' ? form.lead_gen_form_id || null : null,
        welcome_message: form.objective === 'CLICK_TO_WHATSAPP' ? form.welcome_message.trim() || null : null,
        autofill_message: form.objective === 'CLICK_TO_WHATSAPP' ? form.autofill_message.trim() || null : null,
      },
      placements: form.placement_mode === 'manual' ? form.placements.filter((p) => p !== 'whatsapp_status' || form.objective === 'CLICK_TO_WHATSAPP') : [],
      ...(form.objective === 'SALES' ? { pixel_id: form.pixel_id, conversion_event: form.conversion_event } : {}),
      ...(draftId ? { draft_id: draftId } : {}),
      ...(form.ad_account_id ? { ad_account_id: form.ad_account_id } : {}),
      ...(form.facebook_page_id ? { facebook_page_id: form.facebook_page_id } : {}),
      ...(usesInstagram && form.instagram_account_id ? { instagram_account_id: form.instagram_account_id } : {}),
    };

    setSubmitError(null);
    setDraftNote(null);
    setConnectionError(null);
    setFieldErrors({});
    setIsSubmitting(true);

    launchKey.current ??= newLaunchKey();

    adsService
      .launch(payload, launchKey.current)
      .then(() => {
        launchKey.current = null;
        onLaunched(canFollowUp && shareOffer ? {
          audience: { audience: 'all' },
          text: existingPost ? '' : form.primary_text.trim(),
          image: upload && form.media_type === 'image' ? form.media_url : null,
        } : undefined);
      })
      .catch((err: unknown) => {
        const code = extractErrorCode(err);
        const status = errorStatus(err);
        // Keep the key when the outcome is not definitive (no response, the
        // launch still running, Meta never confirmed it) so a repeat cannot
        // launch twice; a definitive refusal starts a fresh attempt next time.
        const definitive = status !== undefined && status < 500 && code !== 'AD_LAUNCH_IN_PROGRESS';
        if (definitive) launchKey.current = null;
        // 2026-12-13: a launch from a draft keeps the draft up to date with what was just tried.
        if (draftId) void saveDraft(true);

        const connection = socialConnectionError(err);
        const fields = extractFieldErrors(err);
        if (connection) {
          setConnectionError(connection);
        } else if (code === 'AD_PROVIDER_OUTCOME_UNKNOWN') {
          setSubmitError(OUTCOME_UNKNOWN_LAUNCH);
        } else if (Object.keys(fields).length > 0) {
          // Take the user to the step that holds the first invalid field.
          setFieldErrors(fields);
          setStep(Math.min(...Object.keys(fields).map(stepOfField)));
          setSubmitError('Some details need attention — see the highlighted fields.');
        } else {
          const message = extractErrorMessage(err, 'Failed to launch the campaign.');
          if (status === 422 && /geocode/i.test(message)) {
            setStep(1);
            setSubmitError(`${message} ${GEOCODE_HELP}`);
          } else {
            setSubmitError(message);
          }
        }
        showTop();
      })
      .finally(() => setIsSubmitting(false));
  };

  // Owner request (2026-09-30): an in-page form instead of a modal, so the whole
  // form and its errors are visible and the page can scroll normally.
  return (
    <section className="ads-wizard scroll-mt-4 w-full" data-testid="launch-wizard" ref={topRef}>
      <div className="ads-panel w-full rounded-2xl border bg-white p-6 shadow-sm" style={{ borderColor: indigo.border }}>
        <div className="flex items-center justify-between">
          <h2 className="font-display text-base font-bold" style={{ color: indigo.ink }}>
            Launch Meta Ads Campaign
          </h2>
          <button onClick={onClose} disabled={building || publishing || preparingMedia || isSubmitting} className="flex shrink-0 items-center whitespace-nowrap gap-1 rounded-md px-2 py-1 text-sm text-slate-500 hover:bg-slate-100 hover:text-slate-700" aria-label="Close">
            <X className="h-4 w-4" /> Cancel
          </button>
        </div>

        <div className="ads-steps mt-5 border-b border-slate-100 pb-5 flex items-center gap-2">
          {WIZARD_STEPS.map((label, i) => (
            <div key={label} aria-current={step === i ? 'step' : undefined} className="flex flex-1 items-center gap-2">
              <div
                className="flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full text-xs font-semibold"
                style={
                  i <= step
                    ? { background: activeGradient, color: '#fff' }
                    : { background: indigo.track, color: indigo.muted }
                }
              >
                {i + 1}
              </div>
              <span className="ads-step-long text-xs font-medium" style={{ color: i <= step ? indigo.ink : indigo.muted }}>
                {label}
              </span>
                <span className="ads-step-short text-xs font-medium">{['Setup', 'Audience', 'Creative'][i]}</span>
              {i < WIZARD_STEPS.length - 1 && <div className="h-px flex-1" style={{ background: indigo.border }} />}
            </div>
          ))}
        </div>

        <div className="mt-6 space-y-4">
          {stepError && (
            <DismissibleAlert className="flex items-start gap-2 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700" role="alert">
              <AlertCircle className="mt-0.5 h-4 w-4 flex-shrink-0" />
              {stepError}
            </DismissibleAlert>
          )}

          {connectionError && <SocialReconnectNotice info={connectionError} canManageSocialAccounts={canManageSocialAccounts} />}

          {submitError && (
            <DismissibleAlert className="flex items-start gap-2 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700" role="alert" data-testid="launch-submit-error">
              <AlertCircle className="mt-0.5 h-4 w-4 flex-shrink-0" />
              <div>
                <p>{submitError}</p>
                {setupHint(submitError) && <p className="mt-1 font-medium">{setupHint(submitError)}</p>}
                {Object.keys(fieldErrors).length > 0 && (
                  <ul className="mt-1 list-disc pl-4 text-xs">
                    {Object.entries(fieldErrors).map(([k, m]) => (
                      <li key={k}>{m}</li>
                    ))}
                  </ul>
                )}
              </div>
            </DismissibleAlert>
          )}

          {step === 0 && (
            <div className="ads-setup grid items-start gap-6">
              <div className="min-w-0 space-y-5">
                <div role="group" aria-label="Campaign setup" className="ads-mode flex gap-1 rounded-xl border border-slate-200 bg-slate-50 p-1 text-sm font-semibold">
                  {[false, true].map(ai => <button key={String(ai)} type="button" aria-pressed={assistant === ai}
                    disabled={building} onClick={() => setAssistant(ai)}
                    className={`flex-1 rounded-lg px-2 py-2 ${assistant === ai ? 'bg-emerald-700 text-white shadow-sm' : 'text-slate-700'}`}>
                    {ai ? 'Create with AI' : 'Manual setup'}
                  </button>)}
                </div>
                <details className="ads-goal group rounded-xl border border-slate-200 text-sm">
                  <summary className="flex cursor-pointer items-center justify-between gap-3 p-4">
                    <span>
                      <span className="block text-xs font-medium text-slate-500">Campaign objective</span>
                      <strong className="block py-1 text-slate-900 group-open:hidden">{AD_OBJECTIVE_LABELS[form.objective]}</strong>
                      <span className="block text-xs text-slate-600 group-open:hidden">{AD_OBJECTIVE_HELP[form.objective]}</span>
                    </span>
                    <span className="shrink-0 font-semibold text-emerald-700">
                      <span className="group-open:hidden">Change</span>
                      <span className="hidden group-open:inline">Done</span>
                    </span>
                  </summary>
                  <fieldset disabled={building} className="px-4 pb-4 text-sm text-slate-700" data-testid="ad-objective">
                    <legend className="font-medium">
                      What do you want from this ad? <span className="text-red-500">*</span>
                    </legend>
                    <div className="mt-1 grid grid-cols-1 gap-2 sm:grid-cols-2">
                      {(Object.keys(AD_OBJECTIVE_LABELS) as AdObjective[]).map((obj) => (
                        <label
                          key={obj}
                          className={`cursor-pointer focus-within:ring-2 focus-within:ring-emerald-600 rounded-xl border px-3 py-2 ${form.objective === obj ? 'border-emerald-500 bg-emerald-50 ring-1 ring-emerald-500' : 'border-slate-200 hover:bg-slate-50'}`}
                        >
                          <input type="radio" name="objective" value={obj} checked={form.objective === obj}
                            onChange={() => update({ objective: obj })}
                            onClick={(e) => {
                              // Keep the choices open when navigating with the arrow keys.
                              const picker = e.currentTarget.closest('details');
                              if (picker && e.detail > 0) {
                                picker.open = false;
                                picker.querySelector('summary')?.focus();
                              }
                            }}
                            className="sr-only" />
                          <span className="block font-semibold text-slate-800">{AD_OBJECTIVE_LABELS[obj]}</span>
                          <span className="mt-0.5 block text-xs text-slate-500">{AD_OBJECTIVE_HELP[obj]}</span>
                        </label>
                      ))}
                    </div>
                  </fieldset>
                </details>
                {form.objective === 'SALES' && (
                  <div className="grid grid-cols-1 gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3 sm:grid-cols-2" data-testid="ad-sales-tracking">
                    <label className="block text-sm font-medium text-slate-700">
                      Meta pixel <span className="text-red-500">*</span>
                      <select aria-label="Meta pixel" className={inputClass} value={form.pixel_id} onChange={(e) => update({ pixel_id: e.target.value })} disabled={pixels === null || pixels.length === 0}>
                        <option value="">{pixels === null ? 'Loading pixels…' : pixels.length === 0 ? 'No pixel in this ad account' : 'Choose the pixel on your website'}</option>
                        {(pixels ?? []).map((p) => (
                          <option key={p.id} value={p.id}>
                            {p.name}
                            {p.last_fired_time ? '' : ' (no activity yet)'}
                          </option>
                        ))}
                      </select>
                      {pixels !== null && pixels.length === 0 && (
                        <span className="mt-1 block text-xs font-normal text-slate-500">
                          {pixelsError ?? 'Create a pixel in Meta Events Manager, add it to your website, then reopen this form.'}{' '}
                          <a href="https://business.facebook.com/events_manager2" target="_blank" rel="noopener noreferrer" className="font-semibold text-emerald-700 underline">
                            Open Events Manager
                          </a>
                        </span>
                      )}
                      {fieldError('pixel_id') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('pixel_id')}</p>}
                    </label>
                    <label className="block text-sm font-medium text-slate-700">
                      What counts as a sale <span className="text-red-500">*</span>
                      <select aria-label="Conversion event" className={inputClass} value={form.conversion_event} onChange={(e) => update({ conversion_event: e.target.value as AdConversionEvent })}>
                        {(Object.keys(AD_CONVERSION_EVENT_LABELS) as AdConversionEvent[]).map((ev) => (
                          <option key={ev} value={ev}>
                            {AD_CONVERSION_EVENT_LABELS[ev]}
                          </option>
                        ))}
                      </select>
                      <span className="mt-1 block text-xs font-normal text-slate-500">Meta shows the ad to people most likely to do this on your website.</span>
                      {fieldError('conversion_event') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('conversion_event')}</p>}
                    </label>
                  </div>
                )}
                {assets && (assets.ad_accounts.length > 1 || assets.pages.length > 1) && (
                  <div className="grid grid-cols-1 gap-4 sm:grid-cols-2" data-testid="ad-asset-pickers">
                    {assets.ad_accounts.length > 1 && (
                      <label className="block text-sm font-medium text-slate-700">
                        Ad account <span className="text-red-500">*</span>
                        <select
                          aria-label="Ad account"
                          disabled={building}
                          className={inputClass}
                          value={selectedAdAccountId ?? ''}
                          onChange={(e) => chooseAdAccount(Number(e.target.value))}
                        >
                          {assets.ad_accounts.map((a) => (
                            <option key={a.id} value={a.id}>
                              {a.name} ({a.provider_id.replace(/^act_/, '')})
                            </option>
                          ))}
                        </select>
                      </label>
                    )}
                    {assets.pages.length > 1 && (
                      <label className="block text-sm font-medium text-slate-700">
                        Facebook Page <span className="text-red-500">*</span>
                        <select aria-label="Facebook Page" disabled={building} className={inputClass} value={selectedPageId ?? ''} onChange={(e) => choosePage(Number(e.target.value))}>
                          {assets.pages.map((p) => (
                            <option key={p.id} value={p.id}>
                              {p.name}
                            </option>
                          ))}
                        </select>
                      </label>
                    )}
                  </div>
                )}
                {assistant && (format === 'single' ? (
                  <CampaignAssistant objective={form.objective} pageId={selectedPage?.id ?? null}
                    hasForm={!!form.lead_gen_form_id || !!form.instant_draft} language={form.ai_language}
                    busy={building} setBusy={setBuilding} apply={fillCampaign} />
                ) : <p className="text-sm">This creative has its own assets. Use the copy tools in step 3 or start a new single-image campaign.</p>)}
                <label className="block text-sm font-medium text-slate-700">
                  Campaign Name <span className="text-red-500">*</span>
                  <input
                    type="text"
                    disabled={building}
                    className={inputClass}
                    value={form.campaign_name}
                    onChange={(e) => update({ campaign_name: e.target.value })}
                    placeholder={assistant ? 'AI will fill the campaign name' : 'Spring Lead Gen Push'}
                  />
                  {fieldError('campaign_name') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('campaign_name')}</p>}
                </label>
                {selectedPage && assets && (
                  <AdPageSetup key={selectedPage.id} page={selectedPage} assets={assets} objective={form.objective}
                    canConnect={canManageSocialAccounts} usesInstagram={usesInstagram} profiles={profiles}
                    selected={form.instagram_account_id} choose={id => update({ instagram_account_id: id })} />
                )}
              </div>

              <div className="ads-budget min-w-0 space-y-4 rounded-xl bg-slate-50 p-5">
                <h3 className="font-semibold text-slate-900">Budget &amp; schedule</h3>
                <details className="rounded-lg border border-slate-200 bg-white px-3 text-xs text-slate-600"
                  open={!!accountInfoError || accountInfo?.runnable === false || (accountInfo?.remaining_spend_cap != null && accountInfo.remaining_spend_cap <= 0) || undefined}
                  data-testid="ad-account-info">
                  <summary className="cursor-pointer py-3 font-medium text-slate-800">
                    Billing &amp; account details
                    {accountInfo?.is_prepay_account && accountInfo.available_funds_display && (
                      <span className="ml-2 text-emerald-700">{accountInfo.available_funds_display} available</span>
                    )}
                  </summary>
                  <div className="border-t border-slate-100 py-3">
                      {accountInfo ? (
                        <div className="grid grid-cols-2 gap-3">
                          <div>
                            <p className="font-medium text-slate-500">{accountInfo.is_prepay_account ? 'Prepaid ad account' : 'Ad account'}</p>
                            <p className="text-sm font-semibold text-slate-800">{accountInfo.name ?? '—'}</p>
                            <p className={accountInfo.runnable === false ? 'text-red-600' : 'text-emerald-700'}>{accountInfo.account_status_label ?? 'status unknown'}</p>
                          </div>
                          {accountInfo.is_prepay_account !== false && <div>
                            <p className="font-medium text-slate-500">Available funds</p>
                            {accountInfo.available_funds_display
                              ? <p className="text-sm font-semibold text-emerald-800">{accountInfo.available_funds_display}</p>
                              : <a className="font-semibold text-emerald-800 underline" href={metaBillingUrl(accountInfo.provider_id ?? selectedAdAccount?.provider_id)} target="_blank" rel="noopener noreferrer">Check in Meta</a>}
                          </div>}
                          <div>
                            <p className="font-medium text-slate-500">{accountInfo.spend_cap != null ? 'Spent toward limit' : 'Account spend'}</p>
                            <p className="text-sm font-semibold text-slate-800">{accountInfo.amount_spent !== null ? formatMoney(accountInfo.amount_spent, currency) : '—'}</p>
                          </div>
                          <div>
                            <p className="font-medium text-slate-500">Remaining spending limit</p>
                            <p className="text-sm font-semibold text-slate-800">{accountInfo.remaining_spend_cap != null ? formatMoney(accountInfo.remaining_spend_cap, currency) : accountInfo.uncapped ? 'No cap' : 'Unavailable'}</p>
                            {accountInfo.spend_cap != null && <span>Account limit · {formatMoney(accountInfo.spend_cap, currency)}</span>}
                          </div>
                          <div>
                            <p className="font-medium text-slate-500">Unpaid bill</p>
                            <p className="text-sm font-semibold text-slate-800">{accountInfo.balance !== null ? formatMoney(accountInfo.balance, currency) : '—'}</p>
                          </div>
                        </div>
                      ) : (
                        <p>{accountInfoError ? `${accountInfoError} Amounts are assumed to be in INR.` : 'Reading the Meta ad account…'}</p>
                      )}
                      <p className="mt-2 text-xs text-slate-600">The spending limit applies across this account. Prepaid funds and unpaid bills are separate.
                        {accountInfo?.is_prepay_account && !accountInfo.available_funds_display && ' Meta did not provide a readable prepaid amount.'}
                        {accountInfo?.checked_at && <> Checked {formatDate(accountInfo.checked_at)}.</>}</p>
                      <MetaPaymentSteps adAccountId={accountInfo?.provider_id ?? selectedAdAccount?.provider_id} onRefresh={() => {
                        setAccountInfo(null); setAccountInfoError(null); setBillingRefresh(n => n + 1);
                      }} startOpen={accountInfo?.runnable === false || (accountInfo?.remaining_spend_cap != null && accountInfo.remaining_spend_cap <= 0)} />
                      {selectedAdAccount && <div className="mt-3 border-t pt-3"><AccountScore key={selectedAdAccount.id} asset={selectedAdAccount} /></div>}
                  </div>
                </details>
                <fieldset className="text-sm text-slate-700" data-testid="ad-budget-type">
                  <legend className="font-medium">How much do you want to spend?</legend>
                  <div className="mt-1 inline-flex rounded-lg bg-white border border-slate-200 p-0.5">
                    {(['daily', 'lifetime'] as AdBudgetType[]).map((type) => (
                      <label
                        key={type}
                        className={`cursor-pointer rounded-md px-3 py-1.5 text-sm font-medium ${form.budget_type === type ? 'bg-emerald-600 text-white' : 'text-slate-700 hover:bg-slate-50'}`}
                      >
                        <input type="radio" name="budget_type" value={type} checked={form.budget_type === type} onChange={() => update({ budget_type: type })} className="sr-only" />
                        {type === 'daily' ? 'Per day' : 'Total for the campaign'}
                      </label>
                    ))}
                  </div>
                </fieldset>
                {form.budget_type === 'daily' ? (
                  <label className="block text-sm font-medium text-slate-700">
                    Daily Budget ({currency}) <span className="text-red-500">*</span>
                    <input
                      type="number"
                      min="1"
                      step="0.01"
                      className={inputClass}
                      value={form.daily_budget}
                      onChange={(e) => update({ daily_budget: e.target.value })}
                      placeholder={currency === 'INR' ? '500.00' : '25.00'}
                    />
                    {fieldError('daily_budget') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('daily_budget')}</p>}
                  </label>
                ) : (
                  <label className="block text-sm font-medium text-slate-700">
                    Total Budget ({currency}) <span className="text-red-500">*</span>
                    <input
                      type="number"
                      min="1"
                      step="0.01"
                      className={inputClass}
                      value={form.lifetime_budget}
                      onChange={(e) => update({ lifetime_budget: e.target.value })}
                      placeholder={currency === 'INR' ? '5000.00' : '250.00'}
                    />
                    <span className="mt-1 block text-xs font-normal text-slate-500">Meta spreads this amount over the dates below and stops at the end date.</span>
                    {fieldError('lifetime_budget') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('lifetime_budget')}</p>}
                  </label>
                )}
                <details className="rounded-lg border border-slate-200 bg-white px-3 text-sm"
                  open={form.budget_type === 'lifetime' || !!form.start_time || !!form.end_time || !!form.cpl_threshold || undefined}>
                  <summary className="cursor-pointer py-3 font-medium text-slate-800">
                    Schedule &amp; auto-pause
                    {form.budget_type === 'daily' && !form.start_time && !form.end_time && (
                      <span className="mt-1 block text-xs font-normal text-slate-500">Starts on launch · No end date</span>
                    )}
                  </summary>
                  <div className="space-y-3 border-t border-slate-100 py-3">
                    <div className="ads-dates grid gap-3">
                      <label className="block text-sm font-medium text-slate-700">
                        Start (optional)
                        <input type="datetime-local" disabled={building} className={inputClass} value={form.start_time} onChange={(e) => update({ start_time: e.target.value })} />
                        <span className="mt-1 block text-xs font-normal text-slate-500">Empty = starts right after launch.</span>
                        {fieldError('start_time') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('start_time')}</p>}
                      </label>
                      <label className="block text-sm font-medium text-slate-700">
                        End {form.budget_type === 'lifetime' ? <span className="text-red-500">*</span> : '(optional)'}
                        <input type="datetime-local" className={inputClass} value={form.end_time} onChange={(e) => update({ end_time: e.target.value })} />
                        <span className="mt-1 block text-xs font-normal text-slate-500">{form.budget_type === 'lifetime' ? 'Required for a total budget.' : 'Empty = runs until you pause it.'}</span>
                        {fieldError('end_time') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('end_time')}</p>}
                      </label>
                    </div>
                    <label className="block text-sm font-medium text-slate-700">
                      {goalUnits[form.objective] ? 'Cost per ' + goalUnits[form.objective] : 'CPL'} Auto-Pause Threshold ({currency}, optional)
                      <input
                        type="number"
                        min="0"
                        step="0.01"
                        className={inputClass}
                        value={form.cpl_threshold}
                        onChange={(e) => update({ cpl_threshold: e.target.value })}
                        placeholder="e.g. 5.00 — leave blank to set later"
                      />
                    </label>
                  </div>
                </details>
                {estimateBudget(form) ? (
                  <AdAudienceEstimate
                    targeting={estimableTargeting(form)}
                    placements={form.placement_mode === 'manual' ? form.placements : []}
                    objective={form.objective}
                    dailyBudget={estimateBudget(form)?.daily ?? null}
                    campaignDays={estimateBudget(form)?.days ?? null}
                    currency={currency}
                    pixelId={form.objective === 'SALES' ? form.pixel_id || null : null}
                    conversionEvent={form.objective === 'SALES' ? form.conversion_event : null}
                  adAccountId={form.ad_account_id}
                  pageId={form.facebook_page_id}
                  />
                ) : (
                  <p className="text-xs text-slate-500" data-testid="ad-estimate-hint">
                    {form.budget_type === 'lifetime'
                      ? 'Enter the total budget and an end date to see how many people Meta estimates it reaches.'
                      : 'Enter a daily budget to see how many people Meta estimates it reaches each day.'}
                  </p>
                )}
              </div>
            </div>
          )}

          {step === 1 && (
            <div className="w-full space-y-5">
              <div className="ads-audience grid grid-cols-1 gap-5">
                <div className="space-y-5">
                  <div className="block text-sm font-medium text-slate-700">
                    Locations <span className="text-red-500">*</span>
                    <AdLocationPicker
                      value={form.locations}
                      onChange={(locations) => update({ locations })}
                      customLocations={form.custom_locations}
                      onCustomChange={(custom_locations) => update({ custom_locations })}
                      invalid={Boolean(fieldError('targeting_specs.locations', 'targeting_specs.countries'))}
                    />
                    {fieldError('targeting_specs.locations', 'targeting_specs.countries') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('targeting_specs.locations', 'targeting_specs.countries')}</p>}
                  </div>
                  <fieldset className="text-sm text-slate-700" data-testid="ad-gender">
                    <legend className="font-medium">Gender</legend>
                    <div className="mt-1 inline-flex rounded-lg border border-slate-200 p-0.5">
                      {(Object.keys(AD_GENDER_LABELS) as AdGender[]).map((gender) => (
                        <label
                          key={gender}
                          className={`cursor-pointer rounded-md px-3 py-1.5 text-sm font-medium ${form.gender === gender ? 'bg-emerald-600 text-white' : 'text-slate-700 hover:bg-slate-50'}`}
                        >
                          <input type="radio" name="gender" value={gender} checked={form.gender === gender} onChange={() => update({ gender })} className="sr-only" />
                          {AD_GENDER_LABELS[gender]}
                        </label>
                      ))}
                    </div>
                  </fieldset>
                  <div className="grid grid-cols-2 gap-3">
                    <label className="block text-sm font-medium text-slate-700">
                      Min Age <span className="text-red-500">*</span>
                      <input
                        type="number"
                        min="13"
                        max="65"
                        className={inputClass}
                        value={form.age_min}
                        onChange={(e) => update({ age_min: e.target.value })}
                      />
                    </label>
                    <label className="block text-sm font-medium text-slate-700">
                      Max Age <span className="text-red-500">*</span>
                      <input
                        type="number"
                        min="13"
                        max="65"
                        className={inputClass}
                        value={form.age_max}
                        onChange={(e) => update({ age_max: e.target.value })}
                      />
                    </label>
                  </div>
                </div>
                <div className="space-y-5">
                  <div className="block text-sm font-medium text-slate-700">
                    Detailed targeting (optional)
                    <span className="mb-1 block text-xs font-normal text-slate-500">Leave blank to reach everyone in your chosen locations.</span>
                    <AdDetailedTargetingPicker value={form.detailed} suggestions={form.interestSuggestions}
                      onChange={detailed => update({ detailed, aiInterestIds: form.aiInterestIds?.filter(id => detailed.interests?.some(item => item.id === id)) })} />
                    {fieldError('targeting_specs.detailed') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('targeting_specs.detailed')}</p>}
                  </div>
                  <label className="block text-sm font-medium text-slate-700">
                    Other interests (typed, comma-separated, optional)
                    <input
                      type="text"
                      className={inputClass}
                      value={form.interests}
                      onChange={(e) => update({ interests: e.target.value })}
                      placeholder="Fitness, Home Loans"
                    />
                    <span className="mt-1 block text-xs font-normal text-slate-500">Meta matches these at launch and skips unknown terms.</span>
                  </label>
                  <fieldset className="text-sm text-slate-700" data-testid="ad-placements">
                    <legend className="font-medium">Placements</legend>
                    <div className="mt-1 flex flex-wrap gap-4">
                      <label className="flex items-center gap-2">
                        <input type="radio" name="placement_mode" checked={form.placement_mode === 'automatic'} onChange={() => update({ placement_mode: 'automatic' })} />
                        Automatic (recommended — Meta shows the ad wherever it performs best)
                      </label>
                      <label className="flex items-center gap-2">
                        <input type="radio" name="placement_mode" checked={form.placement_mode === 'manual'} onChange={() => update({ placement_mode: 'manual' })} />
                        Choose placements
                      </label>
                    </div>
                    {form.placement_mode === 'manual' && (
                      <div className="mt-2 space-y-3">
                        {AD_PLACEMENT_GROUPS.map((group) => (
                        <div key={group.label}>
                        <p className="mb-1 text-xs font-semibold uppercase tracking-wide text-slate-500">{group.label}</p>
                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 2xl:grid-cols-3">
                        {group.placements
                          // WhatsApp Status runs only on Click-to-WhatsApp ads (Meta Placement targeting).
                          .filter((placement) => placement !== 'whatsapp_status' || form.objective === 'CLICK_TO_WHATSAPP')
                          .map((placement) => (
                            <label key={placement} className="flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2">
                              <input
                                type="checkbox"
                                checked={form.placements.includes(placement)}
                                onChange={(e) => {
                                  const next = e.target.checked ? [...form.placements, placement] : form.placements.filter((p) => p !== placement);
                                  // Meta never runs WhatsApp Status on its own: Instagram Stories comes with it.
                                  if (e.target.checked && placement === 'whatsapp_status' && !next.includes('instagram_stories')) next.push('instagram_stories');
                                  update({ placements: next });
                                }}
                              />
                              {AD_PLACEMENT_LABELS[placement]}
                            </label>
                          ))}
                        </div>
                        </div>
                        ))}
                      </div>
                    )}
                    {form.placement_mode === 'manual' && form.placements.includes('whatsapp_status') && (
                      <p className="mt-1 text-xs text-slate-500">WhatsApp Status ads always run together with Instagram Stories (Meta&apos;s rule). Use a 9:16 image.</p>
                    )}
                    <p className="mt-1 text-xs text-slate-500">Stories and Reels show vertical (9:16) media best.</p>
                    {fieldError('placements') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('placements')}</p>}
                  </fieldset>
                </div>
              </div>
              <AdAudienceEstimate
                targeting={estimableTargeting(form)}
                placements={form.placement_mode === 'manual' ? form.placements : []}
                objective={form.objective}
                dailyBudget={estimateBudget(form)?.daily ?? null}
                campaignDays={estimateBudget(form)?.days ?? null}
                currency={currency}
                pixelId={form.objective === 'SALES' ? form.pixel_id || null : null}
                conversionEvent={form.objective === 'SALES' ? form.conversion_event : null}
                adAccountId={form.ad_account_id}
                pageId={form.facebook_page_id}
              />
            </div>
          )}

          {step === 2 && (
            <div className="ads-creative grid grid-cols-1 gap-6">
              <div className="space-y-4">
                <details className="rounded-xl border border-emerald-100 bg-emerald-50/50 px-4 open:pb-4">
                  <summary className="cursor-pointer py-3 text-sm font-semibold text-emerald-800">
                    <Sparkles className="mx-1 inline h-4 w-4" />
                    Generate with AI
                  </summary>
                  <p className="mt-1 text-xs" style={{ color: indigo.muted }}>
                    Describe this business and what makes its offer useful. Use public details only.
                  </p>
                  <div className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <label className="block text-xs font-medium text-slate-700">
                      Business / Product Name <span className="text-red-500">*</span>
                      <input
                        type="text"
                        className={inputClass}
                        value={form.business_name}
                        onChange={(e) => update({ business_name: e.target.value })}
                        placeholder={selectedPage?.name || 'Your brand or product'}
                      />
                    </label>
                    <label className="block text-xs font-medium text-slate-700">
                      Target Industry <span className="text-red-500">*</span>
                      <input
                        type="text"
                        className={inputClass}
                        value={form.target_industry}
                        onChange={(e) => update({ target_industry: e.target.value })}
                        placeholder="e.g. Retail, beauty, education, travel, B2B services"
                      />
                    </label>
                    <label className="block text-xs font-medium text-slate-700 sm:col-span-2">
                      Offer Details (optional)
                      <input
                        type="text"
                        className={inputClass}
                        value={form.offer_details}
                        onChange={(e) => update({ offer_details: e.target.value })}
                        maxLength={500}
                        placeholder="Product or service, benefit, price, service area and next step"
                      />
                    </label>
                    <label className="block text-xs font-medium text-slate-700">
                      Tone
                      <select className={inputClass} value={tone} onChange={(e) => setTone(e.target.value as AdCopyTone)}>
                        {AD_COPY_TONES.map((t) => (
                          <option key={t} value={t}>
                            {t}
                          </option>
                        ))}
                      </select>
                    </label>
                  </div>
                  <AdAutofill
                    key={String(selectedPageId) + form.objective}
                    disabled={publishing || isSubmitting || isGeneratingAi}
                    name={form.business_name.trim() || selectedPage?.name || ''}
                    industry={form.target_industry} offer={form.offer_details} tone={tone}
                    settings={form} edit={update}
                    objective={form.objective} locations={form.locations.map(l => l.name)}
                    format={form.options.format ?? 'single'} cards={form.options.cards?.length}
                    includeForm={leadAd && !!selectedPage && (!!form.instant_draft || !form.lead_gen_form_id)}
                    apply={(draft, language) => {
                      update({
                        headline: draft.headline, primary_text: draft.primary_text, call_to_action: draft.button,
                        ...(draft.greeting ? { welcome_message: draft.greeting, autofill_message: draft.customer_message ?? '' } : {}),
                        ...(draft.card_headlines ? { options: { ...form.options, cards: form.options.cards?.map((card, i) =>
                          ({ ...card, headline: draft.card_headlines![i] })) } } : {}),
                        ...(draft.form ? { facebook_page_id: selectedPageId, instant_draft: {
                          locale: language === 'Hindi' ? 'HI_IN' : 'EN_GB', mode: 'volume', privacy_url: '',
                          email: 'personal', city: false, otp: 'NOT_ENABLED', follow_up: '',
                          ...form.instant_draft, ...draft.form,
                        } } : {}),
                      });
                    }}
                  />
                  <details className="text-xs text-slate-700">
                    <summary className="cursor-pointer font-semibold">More copy ideas · generate headline and caption variants</summary>
                    <label className="mt-3 block font-medium">Copy style for extra variants
                      <select className={inputClass} value={form.target_goal} onChange={e => update({ target_goal: e.target.value as TargetGoal })}>
                        {(Object.keys(TARGET_GOAL_LABELS) as TargetGoal[]).map(g => <option key={g} value={g}>{TARGET_GOAL_LABELS[g]}</option>)}
                      </select>
                    </label>
                  {form.target_goal === 'ORGANIC_POST' && (
                    <p className="mt-2 text-[11px] italic" style={{ color: indigo.muted }}>
                      Note: launching from this wizard always creates a paid Meta campaign — "Organic Post" here only
                      shapes the AI copy's tone for a more engagement-first style.
                    </p>
                  )}
                  <button
                    type="button"
                    onClick={handleGenerateAi}
                    disabled={isGeneratingAi}
                    className="mt-3 flex items-center gap-2 rounded-lg px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-60"
                    style={{ background: activeGradient }}
                  >
                    {isGeneratingAi ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Sparkles className="h-3.5 w-3.5" />}
                    {isGeneratingAi ? 'Generating…' : aiVariants.length > 0 ? '✨ Regenerate with AI' : '✨ Generate with AI'}
                  </button>

                  {aiError && (
                    <DismissibleAlert className="mt-3 flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">
                      <AlertCircle className="mt-0.5 h-3.5 w-3.5 flex-shrink-0" />
                      {aiError}
                    </DismissibleAlert>
                  )}

                  {aiVariants.length > 0 && (
                    <div className="mt-3 space-y-2">
                      {aiProvider && (
                        <p className="text-[11px] uppercase tracking-wide" style={{ color: indigo.muted }}>
                          Source: {aiProvider}
                        </p>
                      )}
                      {aiVariants.map((variant, i) => (
                        <button
                          key={i}
                          type="button"
                          onClick={() => applyAiVariant(variant)}
                          className="block w-full rounded-lg border border-slate-200 bg-white p-3 text-left text-xs hover:border-emerald-300 hover:bg-emerald-50/40"
                        >
                          <p className="font-semibold text-slate-900">{variant.hook}</p>
                          <p className="mt-1 text-slate-600">{variant.caption}</p>
                          <p className="mt-1 font-medium" style={{ color: indigo.accentSolid }}>
                            {variant.cta}
                          </p>
                        </button>
                      ))}
                    </div>
                  )}
                  </details>
                </details>

                <CreativeFormatPicker key={String(selectedPageId) + '-' + selectedAdAccountId} options={form.options}
                  objective={form.objective} account={selectedAdAccountId} page={selectedPageId}
                  busy={preparingMedia || isUploadingMedia || isUploadingCover || isSubmitting} setBusy={setPreparingMedia}
                  change={options => update({ options })}
                  setVideo={url => update({ media_type: 'video', media_url: url, cover_url: null, image_size: null })} />
                {upload && <div>
                  <label className="block text-sm font-medium text-slate-700">{format === 'slideshow' || form.objective === 'VIDEO_VIEWS' ? 'Video' : isExperience(format) ? 'Cover image or video' : 'Image or video (optional)'}</label>
                  <input
                    ref={fileInputRef}
                    type="file"
                    accept={format === 'slideshow' || form.objective === 'VIDEO_VIEWS' ? 'video/mp4,video/quicktime' : 'image/jpeg,image/png,image/webp,image/gif,video/mp4,video/quicktime'}
                    className="hidden"
                    data-testid="ad-media-input"
                    onChange={(e) => handleFileSelected(e.target.files?.[0])}
                  />
                  <input
                    ref={coverInputRef}
                    type="file"
                    accept="image/jpeg,image/png,image/webp"
                    className="hidden"
                    data-testid="ad-cover-input"
                    onChange={(e) => handleCoverSelected(e.target.files?.[0])}
                  />
                  {form.media_url ? (
                    <div className="mt-1 flex items-center gap-3 rounded-xl border border-slate-200 p-2">
                      {form.media_type === 'video' ? (
                        // eslint-disable-next-line jsx-a11y/media-has-caption
                        <video src={form.media_url} className="h-16 w-16 flex-shrink-0 rounded-lg bg-black object-cover" muted />
                      ) : (
                        <img src={form.media_url} alt="Uploaded creative" className="h-16 w-16 flex-shrink-0 rounded-lg object-cover" />
                      )}
                      <div className="min-w-0 flex-1">
                        <p className="truncate text-xs font-medium text-slate-700">
                          {form.media_type === 'video' ? 'Video uploaded' : 'Image uploaded'}
                          {form.image_size ? ` · ${form.image_size.width} × ${form.image_size.height} px` : ''}
                        </p>
                        <button
                          type="button"
                          onClick={() => fileInputRef.current?.click()}
                          className="text-xs font-semibold"
                          style={{ color: indigo.accentSolid }}
                        >
                          Replace
                        </button>
                      </div>
                      <button
                        type="button"
                        onClick={handleRemoveMedia}
                        className="flex-shrink-0 rounded-lg p-1.5 text-slate-400 hover:bg-red-50 hover:text-red-600"
                        aria-label="Remove media"
                      >
                        <Trash2 className="h-4 w-4" />
                      </button>
                    </div>
                  ) : (
                    <button
                      type="button"
                      onClick={() => fileInputRef.current?.click()}
                      disabled={isUploadingMedia || preparingMedia}
                      className="mt-1 flex w-full flex-col items-center justify-center gap-1.5 rounded-xl border-2 border-dashed border-slate-200 px-4 py-6 text-center hover:border-emerald-300 hover:bg-emerald-50/30 disabled:opacity-60"
                    >
                      {isUploadingMedia ? (
                        <>
                          <Loader2 className="h-5 w-5 animate-spin" style={{ color: indigo.accentSolid }} />
                          <span className="text-xs font-medium text-slate-600">Uploading… {uploadProgress}%</span>
                        </>
                      ) : (
                        <>
                          <UploadCloud className="h-5 w-5" style={{ color: indigo.muted }} />
                          <span className="text-xs font-medium text-slate-600">Click to upload an image or a video</span>
                          <span className="text-[11px] text-slate-400">JPG, PNG, WEBP, GIF or MP4 / MOV video. See the sizes below.</span>
                        </>
                      )}
                    </button>
                  )}
                  {form.media_type === 'video' && (
                    <div className="mt-2 flex items-center gap-3 rounded-xl border border-slate-200 p-2 text-xs" data-testid="ad-video-cover">
                      {form.cover_url ? (
                        <img src={form.cover_url} alt="Video cover" className="h-12 w-12 rounded-lg object-cover" />
                      ) : (
                        <div className="flex h-12 w-12 items-center justify-center rounded-lg bg-slate-100 text-[10px] text-slate-400">No cover</div>
                      )}
                      <div className="flex-1 text-slate-600">
                        <p className="font-medium text-slate-700">Cover image (thumbnail, optional)</p>
                        <p>Shown before the video plays. Without one, Meta uses a frame of the video.</p>
                      </div>
                      <button type="button" onClick={() => coverInputRef.current?.click()} disabled={isUploadingCover} className="font-semibold disabled:opacity-60" style={{ color: indigo.accentSolid }}>
                        {isUploadingCover ? 'Uploading…' : form.cover_url ? 'Replace' : 'Add cover'}
                      </button>
                    </div>
                  )}
                  {mediaError && <p className="mt-1.5 text-xs font-medium text-red-600">{mediaError}</p>}
                  <div className="mt-2">
                    <AdCreativeSpecs placements={form.placement_mode === 'manual' ? form.placements : []} imageSize={form.image_size} mediaType={form.media_type} />
                  </div>
                </div>}
                {showWebsite && (
                  <label className="block text-sm font-medium text-slate-700">
                    {appAd ? 'App store URL' : 'Website address'} {needsWebsite ? <span className="text-red-500">*</span> : <span className="font-normal text-slate-400">(optional)</span>}
                    <input
                      type="url"
                      aria-label={appAd ? 'App store URL' : 'Website address'}
                      disabled={publishing}
                      className={inputClass}
                      value={form.link_url}
                      onChange={(e) => update({ link_url: e.target.value })}
                      placeholder={appAd ? 'https://play.google.com/store/apps/details?id=…' : 'https://www.yoursite.com/offer'}
                    />
                    <span className="mt-1 block text-xs font-normal text-slate-500">
                      {appAd ? 'Paste the full Google Play or Apple App Store listing URL.' : leadAd
                        ? 'Enter your external website or generate a landing page below Primary Text. The ad button still opens your selected instant form.'
                        : form.objective === 'AWARENESS' ? 'Where the button goes. Empty = your Facebook Page.' : 'People who tap the ad land here (your website or landing page).'}
                    </span>
                    {fieldError('creative.link_url') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('creative.link_url')}</p>}
                  </label>
                )}

                {!existingPost && <>
                <label className="block text-sm font-medium text-slate-700">
                  Headline <span className="text-red-500">*</span>
                  <input
                    type="text"
                    className={inputClass}
                    value={form.headline}
                    onChange={(e) => update({ headline: e.target.value })}
                    placeholder="Get a Free Quote Today"
                  />
                  {fieldError('creative.headline') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('creative.headline')}</p>}
                </label>
                {format !== 'catalog' && <label className="block text-sm font-medium text-slate-700">
                  Button
                  <select
                    aria-label="Button"
                    className={inputClass}
                    value={form.call_to_action}
                    onChange={(e) => update({ call_to_action: e.target.value as AdCallToAction })}
                    disabled={AD_CTAS_BY_OBJECTIVE[form.objective].length === 1}
                  >
                    {AD_CTAS_BY_OBJECTIVE[form.objective].map((cta) => (
                      <option key={cta} value={cta}>
                        {AD_CTA_LABELS[cta]}
                      </option>
                    ))}
                  </select>
                  {form.objective === 'CLICK_TO_WHATSAPP' && <span className="mt-1 block text-xs font-normal text-slate-500">Click-to-WhatsApp ads always use this button.</span>}
                  {fieldError('creative.call_to_action') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('creative.call_to_action')}</p>}
                </label>}
                {form.objective === 'LEAD_GENERATION' && (
                  <div className="space-y-2">
                  <label className="block text-sm font-medium text-slate-700">
                    Instant form <span className="text-red-500">*</span>
                    <select
                      aria-label="Instant form"
                      className={inputClass}
                      value={form.lead_gen_form_id}
                      onChange={(e) => update({ lead_gen_form_id: e.target.value })}
                      disabled={publishing || leadForms === null || leadForms.length === 0}
                    >
                      <option value="">{leadForms === null ? 'Loading forms…' : formListError ? 'Could not read this Page’s forms' : leadForms.length === 0 ? 'No instant forms on your Page' : 'Choose the form people fill in'}</option>
                      {form.lead_gen_form_id && !leadForms?.some(f => f.id === form.lead_gen_form_id) && <option value={form.lead_gen_form_id}>Saved form · {form.lead_gen_form_id} (unconfirmed)</option>}
                      {(leadForms ?? []).map((f) => (
                        <option key={f.id} value={f.id}>
                          {f.name}
                        </option>
                      ))}
                    </select>
                    {leadForms !== null && leadForms.length === 0 && (
                      <span className="mt-1 block text-xs font-normal text-slate-500">{formListError ? 'Could not load forms. Check Page permissions and refresh.' : 'Create a form below or refresh after publishing one in Meta.'}</span>
                    )}
                    {fieldError('creative.lead_gen_form_id') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('creative.lead_gen_form_id')}</p>}
                  </label>
                  <button type="button" disabled={publishing || leadForms === null} className="text-xs font-medium text-emerald-800 underline" onClick={() => setLeadForms(null)}>Refresh forms</button>
                  {selectedPage && <InstantFormBuilder key={selectedPage.id} page={selectedPage} campaign={form.campaign_name} headline={form.headline}
                    website={form.link_url} draft={form.instant_draft} change={instant_draft => update({ instant_draft, facebook_page_id: selectedPage.id })}
                    busy={publishing || isSubmitting} setBusy={setPublishing} created={created => {
                      setLeadForms(rows => [created, ...(rows ?? []).filter(row => row.id !== created.id)]);
                      setFormListError(false);
                      update({ lead_gen_form_id: created.id, facebook_page_id: selectedPage.id, instant_draft: undefined });
                    }} />}
                  </div>
                )}
                <label className="block text-sm font-medium text-slate-700">
                  Primary Text <span className="text-red-500">*</span>
                  <textarea
                    className={inputClass}
                    rows={3}
                    value={form.primary_text}
                    onChange={(e) => update({ primary_text: e.target.value })}
                    placeholder="Tell people why they should tap your ad…"
                  />
                  {fieldError('creative.primary_text') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('creative.primary_text')}</p>}
                </label>
                </>}
                {leadAd && (
                  <LandingGenerator
                    key={selectedPageId ?? 'none'}
                    creative={{
                      facebook_page_id: selectedPageId,
                      headline: form.headline.trim(),
                      primary_text: form.primary_text.trim(),
                      media_url: form.media_url,
                      cover_url: form.cover_url,
                    }}
                    url={form.link_url}
                    busy={publishing}
                    onBusy={setPublishing}
                    disabled={isSubmitting || isSavingDraft || isUploadingMedia || isUploadingCover || isGeneratingAi}
                    onLink={(link_url) => {
                      update({ link_url });
                      setStepError(null);
                      setFieldErrors((prev) => {
                        const next = { ...prev };
                        delete next['creative.link_url'];
                        return next;
                      });
                    }}
                  />
                )}
                {form.objective === 'CLICK_TO_WHATSAPP' && (
                  <div className="space-y-3 rounded-xl border border-emerald-100 bg-emerald-50/40 p-3">
                    <p className="text-xs font-semibold text-emerald-800">When someone taps the ad, WhatsApp opens with:</p>
                    <label className="block text-sm font-medium text-slate-700">
                      Welcome greeting <span className="font-normal text-slate-400">(optional)</span>
                      <textarea
                        className={inputClass}
                        rows={2}
                        maxLength={500}
                        value={form.welcome_message}
                        onChange={(e) => update({ welcome_message: e.target.value })}
                        placeholder="Hi! How can we help you today?"
                      />
                      <span className="mt-1 block text-xs font-normal text-slate-500">The first message your business sends in the chat.</span>
                      {fieldError('creative.welcome_message') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('creative.welcome_message')}</p>}
                    </label>
                    <label className="block text-sm font-medium text-slate-700">
                      Customer's pre-filled message <span className="font-normal text-slate-400">(optional)</span>
                      <input
                        className={inputClass}
                        maxLength={200}
                        value={form.autofill_message}
                        onChange={(e) => update({ autofill_message: e.target.value })}
                        placeholder="I would like to know more."
                      />
                      <span className="mt-1 block text-xs font-normal text-slate-500">Typed into the customer's chat box — they just tap Send. Your journey keywords can match it.</span>
                      {fieldError('creative.autofill_message') && <p className="mt-1 text-xs font-medium text-red-600">{fieldError('creative.autofill_message')}</p>}
                    </label>
                  </div>
                )}
              </div>

              <div className="ads-preview min-w-0 self-start">
                <p className="mb-2 text-xs font-semibold uppercase tracking-wide" style={{ color: indigo.muted }}>
                  Live Preview
                </p>
                {existingPost || format === 'catalog' || format === 'flexible' ? (
                  <p className="rounded-xl border p-4 text-sm text-slate-600">{formats[format]} · {existingPost ? 'Post ' + (form.options.post_id || 'not selected') : format === 'catalog' ? 'Storefront ' + (form.options.canvas_id || 'not selected') : (form.options.assets?.length ?? 0) + ' assets selected'}. Meta renders this preview using your connected assets.</p>
                ) : format === 'carousel' ? <div className="flex max-w-full snap-x gap-3 overflow-x-auto pb-3">
                  {form.options.cards?.map((card, i) => <div key={i} className="w-48 shrink-0 snap-start overflow-hidden rounded-xl border bg-white">
                    {card.image_url && <img src={card.image_url} alt="" className="aspect-square w-full object-cover" />}
                    <p className="p-3 text-sm font-semibold">{card.headline || 'Card ' + (i + 1)}</p>
                  </div>)}
                </div> : <AdPreview
                  businessName={form.business_name}
                  headline={form.headline}
                  primaryText={form.primary_text}
                  ctaLabel={AD_CTA_LABELS[form.call_to_action]}
                  mediaUrl={form.media_url}
                  mediaType={form.media_type}
                  isSponsored={form.target_goal === 'PAID_LEAD_AD'}
                  whatsappChat={form.objective === 'CLICK_TO_WHATSAPP' ? { greeting: form.welcome_message, autofill: form.autofill_message } : null}
                />}
              </div>
            </div>
          )}

        </div>

        {canFollowUp && step === WIZARD_STEPS.length - 1 && (
          <label className="mt-4 flex items-start gap-2 rounded-lg bg-emerald-50 p-3 text-sm text-emerald-900">
            <input type="checkbox" className="mt-1 accent-emerald-700" checked={shareOffer} disabled={isSubmitting} onChange={e => setShareOffer(e.target.checked)} />
            Review a WhatsApp update for all opted-in, unconverted leads after Meta accepts this submission. Confirm recipients and message before sending.
          </label>
        )}
        {draftNote && (
          <p className={`mt-4 text-sm ${draftNote.ok ? 'text-emerald-700' : 'text-red-600'}`} role="status" data-testid="draft-note">
            {draftNote.text}
          </p>
        )}

        <div className="ads-footer sticky bottom-0 z-10 mt-6 border-t border-slate-200 bg-white pt-4 flex items-center justify-between">
          <button
            type="button"
            onClick={goBack}
            disabled={step === 0 || isSubmitting || publishing || preparingMedia}
            className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-40"
          >
            Back
          </button>
          <div className="flex items-center gap-2">
          <button
            type="button"
            onClick={() => void saveDraft()}
            disabled={building || isSavingDraft || isSubmitting || publishing || preparingMedia}
            data-testid="save-ad-draft"
            title="Save everything filled in so far and launch it later"
            className="flex items-center gap-2 rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60"
          >
            {isSavingDraft ? <Loader2 className="h-4 w-4 animate-spin" /> : <Save className="h-4 w-4" />}
            {draftId ? 'Save draft' : 'Save as draft'}
          </button>
          {step < WIZARD_STEPS.length - 1 ? (
            <button
              type="button"
              onClick={goNext}
              disabled={building}
              className="rounded-lg px-4 py-2 text-sm font-semibold text-white"
              style={{ background: activeGradient }}
            >
              Next
            </button>
          ) : (
            <button
              type="button"
              onClick={handleLaunch}
              disabled={isSubmitting || publishing || preparingMedia || isUploadingMedia || isUploadingCover}
              className="flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold text-white disabled:opacity-60"
              style={{ background: activeGradient }}
            >
              {isSubmitting ? <Loader2 className="h-4 w-4 animate-spin" /> : <Rocket className="h-4 w-4" />}
              Launch Campaign
            </button>
          )}
          </div>
        </div>
      </div>
    </section>
  );
}

/** Auto-Pause Rule Settings (spec item 3) — inline per-campaign CPL threshold editor in the performance table. */
function CplThresholdEditor({ campaign, onSaved }: { campaign: AdCampaign; onSaved: (c: AdCampaign) => void }) {
  const [value, setValue] = useState(campaign.cpl_threshold !== null ? String(campaign.cpl_threshold) : '');
  const [isSaving, setIsSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const dirty = value !== (campaign.cpl_threshold !== null ? String(campaign.cpl_threshold) : '');

  const save = () => {
    const parsed = value.trim() === '' ? null : Number(value);
    if (parsed !== null && (Number.isNaN(parsed) || parsed < 0)) {
      setError('Invalid value');
      return;
    }
    setError(null);
    setIsSaving(true);
    adsService
      .updateCplThreshold(campaign.id, parsed)
      .then((res) => onSaved(res.data))
      .catch(() => setError('Save failed'))
      .finally(() => setIsSaving(false));
  };

  return (
    <div className="flex items-center gap-1.5">
      <span className="text-xs" style={{ color: indigo.muted }}>
        {campaign.currency ?? 'INR'}
      </span>
      <input
        type="number"
        min="0"
        step="0.01"
        value={value}
        onChange={(e) => setValue(e.target.value)}
        className="w-20 rounded-lg border border-slate-300 px-2 py-1 text-xs text-slate-900 outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100"
        placeholder="none"
      />
      {dirty && (
        <button
          type="button"
          onClick={save}
          disabled={isSaving}
          className="rounded-md px-2 py-1 text-xs font-semibold text-white disabled:opacity-60"
          style={{ background: activeGradient }}
        >
          {isSaving ? '…' : 'Save'}
        </button>
      )}
      {error && <span className="text-xs text-red-600">{error}</span>}
    </div>
  );
}

const META_AD_ACCOUNTS_URL = 'https://business.facebook.com/settings/ad-accounts';

/**
 * 2026-12-13 — a saved draft back into the form. Only known fields are taken; empty values
 * (the API turns "" into null) fall back to the form's defaults.
 */
function wizardFromDraft(saved: Record<string, unknown>): Partial<WizardState> {
  const result: Partial<WizardState> = {};
  for (const key of Object.keys(WIZARD_DEFAULTS) as (keyof WizardState)[]) {
    const value = saved[key];
    if (value === null || value === undefined) continue;
    const fallback = WIZARD_DEFAULTS[key];
    // Keep the type of each field: a stored value of another kind is ignored.
    if (fallback !== null && typeof fallback !== typeof value) continue;
    (result as Record<string, unknown>)[key] = value;
  }
  // Instant forms are optional nested drafts, absent from the scalar defaults above.
  // The draft API stores partial input and normalizes empty strings to null.
  if (result.facebook_page_id && saved.instant_draft) result.instant_draft = restoreInstantForm(saved.instant_draft);
  return result;
}

function restoreInstantForm(value: unknown): InstantFormInput | undefined {
  if (!value || typeof value !== 'object') return;
  const raw = value as Partial<InstantFormInput>;
  const text = (v: unknown) => typeof v === 'string' ? v : '';
  if (!Array.isArray(raw.questions) || !raw.locale || !raw.mode || !raw.email || !raw.otp) return;
  if (![raw.locale, raw.mode, raw.email, raw.otp].every(v => typeof v === 'string')) return;
  return {
    name: text(raw.name), locale: raw.locale, mode: raw.mode, email: raw.email, otp: raw.otp,
    intro: text(raw.intro), description: text(raw.description), thanks: text(raw.thanks),
    privacy_url: text(raw.privacy_url), follow_up: text(raw.follow_up), city: raw.city === true,
    completion: typeof raw.completion === 'string' ? raw.completion : undefined,
    business_phone: text(raw.business_phone),
    extra_fields: Array.isArray(raw.extra_fields) ? raw.extra_fields.map(text) : [],
    consent: raw.consent ? { notice: text(raw.consent.notice), checkbox: text(raw.consent.checkbox), required: raw.consent.required === true } : undefined,
    questions: raw.questions.map(q => ({ label: text(q?.label), options: Array.isArray(q?.options) ? q.options.map(text) : undefined })),
  };
}

/** Phase B "Run again": a new launch form filled from what the campaign was launched with (dates left empty). */
function wizardFromCampaign(campaign: AdCampaign): Partial<WizardState> {
  const spec = campaign.launch_spec;
  const lifetime = campaign.budget_type === 'lifetime';
  const base: Partial<WizardState> = {
    campaign_name: `${campaign.name} (copy)`,
    objective: campaign.objective,
    budget_type: lifetime ? 'lifetime' : 'daily',
    daily_budget: lifetime ? '' : String(campaign.daily_budget),
    lifetime_budget: lifetime && campaign.lifetime_budget != null ? String(campaign.lifetime_budget) : '',
    cpl_threshold: campaign.cpl_threshold != null ? String(campaign.cpl_threshold) : '',
  };
  if (!spec) return base;

  const targeting = spec.targeting_specs;
  const countries: AdLocation[] = (targeting.countries ?? []).map((code) => ({ key: code, name: code, type: 'country', country_code: code }));
  const locations: AdLocation[] = (targeting.locations ?? []).map((l) => ({ key: l.key, name: l.name ?? l.key, type: l.type, radius_km: l.radius_km ?? null }));
  const placements = (spec.placements ?? []).filter((p): p is AdPlacement => p in AD_PLACEMENT_LABELS);

  return {
    ...base,
    locations: [...countries, ...locations],
    custom_locations: targeting.custom_locations ?? [],
    gender: targeting.gender ?? 'all',
    age_min: String(targeting.age_min),
    age_max: String(targeting.age_max),
    interests: (targeting.interests ?? []).join(', '),
    detailed: targeting.detailed ?? {},
    placement_mode: placements.length > 0 ? 'manual' : 'automatic',
    placements,
    media_url: spec.creative.video_url ?? spec.creative.image_url,
    options: creativeOptions(spec.creative, spec.objective),
    media_type: spec.creative.video_url ? 'video' : spec.creative.image_url ? 'image' : null,
    cover_url: spec.creative.video_url ? spec.creative.image_url : null,
    link_url: isExperience(spec.creative.format ?? 'single') ? '' : spec.creative.link_url ?? '',
    ...(spec.pixel_id ? { pixel_id: spec.pixel_id } : {}),
    ...(spec.conversion_event ? { conversion_event: spec.conversion_event } : {}),
    ad_account_id: spec.ad_account_id ?? null,
    facebook_page_id: spec.facebook_page_id ?? null,
    instagram_account_id: spec.instagram_account_id ?? null,
    headline: spec.creative.headline,
    primary_text: spec.creative.primary_text,
    ...(spec.creative.call_to_action ? { call_to_action: spec.creative.call_to_action } : {}),
    lead_gen_form_id: spec.creative.lead_gen_form_id ?? '',
    welcome_message: spec.creative.welcome_message ?? '',
    autofill_message: spec.creative.autofill_message ?? '',
  };
}

function budgetSummary(campaign: AdCampaign): string {
  return campaign.budget_type === 'lifetime'
    ? `${formatMoney(campaign.lifetime_budget ?? 0, campaign.currency)} total`
    : `${formatMoney(campaign.daily_budget, campaign.currency)} / day`;
}

const scheduleFormat = new Intl.DateTimeFormat('en-IN', {
  timeZone: 'Asia/Kolkata', day: 'numeric', month: 'short', year: 'numeric',
  hour: 'numeric', minute: '2-digit', hour12: true,
});

function scheduleTime(iso: string) {
  const date = new Date(iso);
  if (!Number.isFinite(date.getTime())) return 'Time unavailable';
  return <time dateTime={iso}>{scheduleFormat.format(date)} IST</time>;
}

function CampaignSchedule({ campaign }: { campaign: AdCampaign }) {
  if (campaign.status !== 'ACTIVE' && campaign.status !== 'PAUSED') return null;
  return (
    <div className="mt-1.5 flex items-start gap-1.5 text-xs leading-5 text-slate-600">
      <CalendarClock aria-hidden="true" className="mt-0.5 h-4 w-4 shrink-0" />
      <div>
        {campaign.start_time ? (
          <p>Scheduled start: {scheduleTime(campaign.start_time)}</p>
        ) : (
          <p>No scheduled start{campaign.created_at && <> · Submitted {scheduleTime(campaign.created_at)}</>}</p>
        )}
        <p>{campaign.end_time ? <>Scheduled end: {scheduleTime(campaign.end_time)}</> : 'No end date'}</p>
      </div>
    </div>
  );
}

/** Why a paused campaign is not delivering, in plain words — or null. */
function stopNote(campaign: AdCampaign): string | null {
  if (campaign.has_ended || campaign.meta_stop_status === 'COMPLETED') return 'Finished — its end date has passed. Extend it with Edit budget, or Run again.';
  if (campaign.meta_stop_status) return `Stopped on Meta (${campaign.meta_stop_status.replace(/_/g, ' ').toLowerCase()}). Press Resume to start it again.`;
  return null;
}

/** datetime-local value for an ISO string, in the browser's time zone. */
/**
 * 2026-12-13 (owner: "India ke hisab se"): a datetime-local value as local time with its offset,
 * e.g. 2026-12-14T12:00:00+05:30 in India — the same moment as UTC "…06:30:00Z", but readable.
 */
function toOffsetIso(local: string): string {
  const d = new Date(local);
  const pad = (n: number) => String(Math.trunc(Math.abs(n))).padStart(2, '0');
  const offset = -d.getTimezoneOffset();
  const sign = offset >= 0 ? '+' : '-';
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}${sign}${pad(offset / 60)}:${pad(offset % 60)}`;
}

function toLocalInput(iso: string | null | undefined): string {
  if (!iso) return '';
  const d = new Date(iso);
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

/** Phase B — change a campaign's daily / total budget and, optionally, move its end date. */
function BudgetEditModal({ campaign, onClose, onSaved }: { campaign: AdCampaign; onClose: () => void; onSaved: (c: AdCampaign) => void }) {
  const lifetime = campaign.budget_type === 'lifetime';
  const [amount, setAmount] = useState(String(lifetime ? campaign.lifetime_budget ?? '' : campaign.daily_budget));
  const [endTime, setEndTime] = useState(toLocalInput(campaign.end_time));
  const [isSaving, setIsSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const save = () => {
    const value = Number(amount);
    if (!amount || Number.isNaN(value) || value <= 0) {
      setError('Enter an amount greater than 0.');
      return;
    }
    if (lifetime && !endTime) {
      setError('A total budget needs an end date.');
      return;
    }
    const changedEnd = endTime && endTime !== toLocalInput(campaign.end_time) ? toOffsetIso(endTime) : null;
    setError(null);
    setIsSaving(true);
    adsService
      .updateBudget(campaign.id, value, changedEnd)
      .then((res) => onSaved(res.data))
      .catch((err: unknown) => setError(extractErrorMessage(err, 'Could not update the budget.')))
      .finally(() => setIsSaving(false));
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4" role="dialog" aria-modal="true" aria-labelledby="budget-edit-title">
      <div className="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl" data-testid="budget-edit">
        <div className="flex items-start justify-between gap-3">
          <h2 id="budget-edit-title" className="text-base font-semibold text-slate-900">
            Edit budget — {campaign.name}
          </h2>
          <button type="button" onClick={onClose} className="text-slate-400 hover:text-slate-600" aria-label="Close">
            <X className="h-4 w-4" />
          </button>
        </div>
        <div className="mt-4 space-y-3">
          <label className="block text-sm font-medium text-slate-700">
            {lifetime ? 'Total budget' : 'Daily budget'} ({campaign.currency ?? 'INR'}) <span className="text-red-500">*</span>
            <input type="number" min="1" step="0.01" className={inputClass} value={amount} onChange={(e) => setAmount(e.target.value)} />
          </label>
          <label className="block text-sm font-medium text-slate-700">
            End {lifetime ? <span className="text-red-500">*</span> : '(optional)'}
            <input type="datetime-local" className={inputClass} value={endTime} onChange={(e) => setEndTime(e.target.value)} />
            <span className="mt-1 block text-xs font-normal text-slate-500">Move it later to keep a finished campaign running.</span>
          </label>
          {error && <p className="text-sm text-red-600" role="alert">{error}</p>}
        </div>
        <div className="mt-5 flex justify-end gap-2">
          <button type="button" onClick={onClose} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
            Cancel
          </button>
          <button type="button" onClick={save} disabled={isSaving} className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60">
            {isSaving ? 'Saving…' : 'Save'}
          </button>
        </div>
      </div>
    </div>
  );
}

interface LaunchNotice {
  title: string;
  message: ReactNode;
  action: GateNoticeAction | null;
  /** A second button (e.g. "Check again" after creating the missing Page). */
  continueAnyway: (() => void) | null;
  continueLabel?: string;
}

/**
 * Final hardening §23 — the two launch actions are always clickable. A click
 * walks the prerequisites the backend itself enforces (MetaAdsService:
 * a connected `meta_ad_account` is required; a `facebook_page` is used when
 * present) and, when one is missing, explains it and links to the Social
 * Accounts connect flow with `returnTo` so the launcher reopens afterwards.
 * This is guidance only — the backend re-checks everything on launch/publish
 * (module, permission, tenant, provider state) and its error is still shown.
 */
export default function MetaAdsPage() {
  const { user, isSuperAdmin, hasPermission, hasModule, isReadOnly } = useAuth();
  const { selectedAccountId } = useTenant();
  const superAdmin = isSuperAdmin();
  // Phase 10 Task 6 — a suspended account / lapsed subscription keeps read access, but the backend
  // (SocialTargetGate) rejects every Ads write, so the write controls are not offered.
  const readOnly = typeof isReadOnly === 'function' && isReadOnly();
  // Owner request (2026-09-30): with its own Platform account a Super Admin needs no client here.
  const noTenantSelected = superAdmin && selectedAccountId === null && !user?.platform_crm_account;
  const { guard, openPicker, picker } = useClientGate({ platformFallback: true });
  const [searchParams, setSearchParams] = useSearchParams();
  const [checking, setChecking] = useState<'paid' | 'organic' | null>(null);
  const [notice, setNotice] = useState<LaunchNotice | null>(null);
  // Phase 9 Task 6 — the Social Accounts routes also require the `social` capability (capability.guard:social);
  // absent capability map = no invented denial, same as ProtectedRoute.
  const hasSocialCapability = user?.capabilities ? Boolean(user.capabilities.social) : true;
  const canManageSocialAccounts = superAdmin || (hasPermission('manage-social-accounts') && hasModule('social_accounts') && hasSocialCapability);
  // Phase 10 Task 3 — the page is open to social_ads.view (read-only) as well; each action
  // follows its own backend permission (routes/api.php, social/ads group).
  const canLaunchAds = !readOnly && (superAdmin || hasPermission('launch-meta-ads') || hasPermission('social_ads.launch'));
  const canToggleAds = !readOnly && (superAdmin || hasPermission('launch-meta-ads'));
  const canEditBudget = !readOnly && (superAdmin || hasPermission('launch-meta-ads') || hasPermission('social_ads.edit_budget'));
  const canPostOrganic = superAdmin || hasPermission('launch-meta-ads') || canManageSocialAccounts;
  // Phase 9 Task 4 — insights: view-social-analytics + social_accounts module + social capability
  // (absent capability map = no invented denial, same as ProtectedRoute). The backend re-checks all of it.
  const canViewSocialInsights =
    superAdmin || (hasPermission('view-social-analytics') && hasModule('social_accounts') && hasSocialCapability);

  const [campaigns, setCampaigns] = useState<AdCampaign[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [pageError, setPageError] = useState<string | null>(null);
  const [isWizardOpen, setIsWizardOpen] = useState(false);
  // Social/Ads Launcher Overhaul — Step 3. Mode Toggle: two independent
  // modals (organic has no budget/targeting/objective steps, so it is
  // NOT folded into LaunchWizardModal's 3-step paid flow — see
  // OrganicPostModal's docblock) rather than one shared wizard with a
  // branching first step.
  const [isOrganicModalOpen, setIsOrganicModalOpen] = useState(false);
  // Phase 9 Task 3 — bumped after a post is published/scheduled so the Organic Posts panel reloads.
  const [organicRefreshKey, setOrganicRefreshKey] = useState(0);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [toast, setToast] = useState<string | null>(null);
  // Phase B: "Run again" opens the launch form filled from an earlier campaign; budget edits open a modal.
  const [wizardInitial, setWizardInitial] = useState<Partial<WizardState> | null>(null);
  // 2026-12-13 — saved launch forms, and the one the open form came from.
  const [drafts, setDrafts] = useState<AdCampaignDraft[]>([]);
  const [wizardDraftId, setWizardDraftId] = useState<number | null>(null);
  const [deletingDraftId, setDeletingDraftId] = useState<number | null>(null);
  const [editingBudget, setEditingBudget] = useState<AdCampaign | null>(null);
  // Phase B: the ad account's own state, so "no money / payment due" is said up front.
  const [adAccountInfo, setAdAccountInfo] = useState<AdAccountInfo | null>(null);
  const [billingAccountId, setBillingAccountId] = useState<number>();

  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  // 2026-12-05 elephant test: campaigns come one page at a time, filtered on the server.
  const [campaignPage, setCampaignPage] = useState(1);
  const [campaignPerPage, setCampaignPerPage] = useState(50);
  const [campaignLastPage, setCampaignLastPage] = useState(1);
  const [campaignTotal, setCampaignTotal] = useState(0);

  const showToast = useCallback((message: string) => {
    setToast(message);
    setTimeout(() => setToast(null), 4000);
  }, []);

  // Phase 10 Task 2 — a response for a previously selected client never lands on the current one.
  const loadSeq = useRef(0);

  const loadCampaigns = useCallback(() => {
    const seq = ++loadSeq.current;

    if (noTenantSelected) {
      setCampaigns([]);
      setIsLoading(false);
      return;
    }

    setIsLoading(true);
    setPageError(null);
    adsService
      .list({ page: campaignPage, perPage: campaignPerPage, search: search.trim(), status: statusFilter })
      .then((res) => {
        if (seq !== loadSeq.current) return;
        setCampaigns(res.rows);
        setCampaignLastPage(res.lastPage);
        setCampaignTotal(res.total);
      })
      .catch((err: unknown) => {
        if (seq === loadSeq.current) setPageError(extractErrorMessage(err, 'Failed to load campaigns.'));
      })
      .finally(() => {
        if (seq === loadSeq.current) setIsLoading(false);
      });
  }, [noTenantSelected, campaignPage, campaignPerPage, search, statusFilter]);

  // Phase 10 Task 2 — switching client clears everything that belonged to the previous one.
  useEffect(() => {
    setBillingAccountId(undefined);
    setCampaigns([]);
    setCampaignPage(1);
    setIsWizardOpen(false);
    setIsOrganicModalOpen(false);
    setBusyId(null);
  }, [selectedAccountId]);

  useEffect(() => {
    loadCampaigns();
  }, [loadCampaigns, selectedAccountId]);

  const draftSeq = useRef(0);
  const loadDrafts = useCallback(() => {
    const seq = ++draftSeq.current;
    if (noTenantSelected || !canLaunchAds) {
      setDrafts([]);
      return;
    }
    Promise.resolve()
      .then(() => adsService.drafts())
      .then((rows) => {
        if (seq === draftSeq.current) setDrafts(Array.isArray(rows) ? rows : []);
      })
      .catch(() => {
        if (seq === draftSeq.current) setDrafts([]);
      });
  }, [noTenantSelected, canLaunchAds]);

  useEffect(() => {
    setDrafts([]);
    loadDrafts();
  }, [loadDrafts, selectedAccountId]);

  useEffect(() => {
    setAdAccountInfo(null);
    if (noTenantSelected || !canLaunchAds || isWizardOpen) return undefined;
    let cancelled = false;
    Promise.resolve()
      .then(() => adsService.account(billingAccountId))
      .then((info) => {
        if (!cancelled) setAdAccountInfo(info ?? null);
      })
      .catch(() => {
        // No ad account / not readable — the launch flow explains it when needed.
      });
    return () => {
      cancelled = true;
    };
  }, [noTenantSelected, canLaunchAds, selectedAccountId, billingAccountId, isWizardOpen]);

  const accountProblem = useMemo(() => {
    if (!adAccountInfo) return null;
    if (adAccountInfo.runnable === false) {
      return adAccountInfo.account_status === 3 || adAccountInfo.account_status === 8
        ? 'Your Meta ad account has a payment due, so no ads are running. Pay the due amount or update the payment method in Meta, then resume your campaigns here.'
        : `Your Meta ad account is ${adAccountInfo.account_status_label ?? 'not active'}, so no ads are running. Resolve it in Meta, then resume your campaigns here.`;
    }
    if (adAccountInfo.remaining_spend_cap !== null && adAccountInfo.remaining_spend_cap <= 0) {
      return 'Your Meta ad account has used up its spending limit, so no ads are running. Raise or remove the limit in Meta, then resume your campaigns here.';
    }
    return null;
  }, [adAccountInfo]);

  const connectAction = (mode: 'paid' | 'organic'): GateNoticeAction | null =>
    canManageSocialAccounts ? { label: 'Connect Meta Account', to: `/social/accounts?returnTo=${encodeURIComponent(`/social/ads?open=${mode}`)}` } : null;
  const askAdmin = canManageSocialAccounts ? '' : ' Ask a team member with access to Social Accounts to connect it.';

  const openPaidWithPrerequisites = useCallback(() => {
    setChecking('paid');
    socialService
      .listAccounts()
      .then((accounts: SocialAccount[]) => {
        const adAccount = accounts.find((a) => a.asset_type === 'meta_ad_account');
        const page = accounts.find((a) => a.asset_type === 'facebook_page');

        if (!adAccount) {
          setNotice({
            title: 'Connect a Meta Ad Account first',
            message: (
              <>
                <p>{`A paid campaign is created in a Meta Ad Account, and none is connected for this account yet. Connect your Meta account and select the Ad Account (and the Facebook Page) to use; the launcher reopens afterwards.${askAdmin}`}</p>
                <div className="mt-3 rounded-lg border border-slate-200 bg-slate-50 p-3" data-testid="ads-create-ad-account-help">
                  <p className="font-medium text-slate-800">No Ad Account yet? WapHub can create one for you:</p>
                  <ol className="mt-1 list-decimal space-y-0.5 pl-5">
                    {META_SETUP_ITEMS.meta_ad_account.steps.map((step) => (
                      <li key={step}>{step}</li>
                    ))}
                  </ol>
                  {canManageSocialAccounts && (
                    <a
                      href={META_AD_ACCOUNTS_URL}
                      target="_blank"
                      rel="noopener noreferrer"
                      className="mt-2 inline-flex items-center gap-1 font-semibold text-emerald-700 underline hover:text-emerald-800"
                    >
                      Create an Ad Account in Meta <ExternalLink className="h-3.5 w-3.5" />
                    </a>
                  )}
                  <p className="mt-1 text-xs text-slate-500">Then come back and connect again, ticking the new Ad Account.</p>
                </div>
              </>
            ),
            action: connectAction('paid'),
            continueAnyway: null,
          });
        } else if (connectionStatusOf(adAccount) !== 'connected') {
          // Phase 9 Task 2 — connection_status also covers a token past its expiry.
          const expired = connectionStatusOf(adAccount) === 'expired';
          setNotice({
            title: 'Reconnect your Meta Ad Account',
            message: `${expired ? 'The Meta Ad Account connection has expired' : 'Access to the Meta Ad Account was revoked'} (${adAccount.status_reason ?? (expired ? 'its access token expired' : 'Meta no longer accepts the connection')}). Reconnect it before launching a campaign.${askAdmin}`,
            action: connectAction('paid'),
            continueAnyway: null,
          });
        } else if (!page) {
          // 2026-12-02 (owner: "logged in but no Page made → error / warning: make a Page first, then refresh"):
          // every Meta ad runs from a Facebook Page and the launch is refused without one, so there is no
          // "continue anyway" any more — create the Page, reconnect (tick it), then check again.
          setNotice({
            title: 'Create a Facebook Page first',
            message: (
              <div data-testid="ads-no-page-warning">
                <p className="font-medium text-amber-800">Your Meta account is connected, but it has no Facebook Page. Every Facebook / Instagram ad runs from a Page, so a campaign cannot start without one.</p>
                <ol className="mt-2 list-decimal space-y-0.5 pl-5">
                  {META_SETUP_ITEMS.facebook_page.steps.map((step) => (
                    <li key={step}>{step}</li>
                  ))}
                  <li>Come back here, click “Connect Meta Account” and tick the new Page.</li>
                  <li>Then click “Check again” (or refresh this page) — the ad form opens.</li>
                </ol>
                <a
                  href="https://www.facebook.com/pages/create"
                  target="_blank"
                  rel="noopener noreferrer"
                  className="mt-2 inline-flex items-center gap-1 font-semibold text-emerald-700 underline hover:text-emerald-800"
                >
                  Create a Facebook Page <ExternalLink className="h-3.5 w-3.5" />
                </a>
                {askAdmin && <p className="mt-2 text-xs text-slate-500">{askAdmin.trim()}</p>}
              </div>
            ),
            action: connectAction('paid'),
            continueAnyway: () => {
              setNotice(null);
              recheckPaid.current?.();
            },
            continueLabel: 'Check again',
          });
        } else {
          setIsWizardOpen(true);
        }
      })
      // The check is a convenience: if it cannot run (e.g. no access to the
      // Social Accounts list), the wizard opens and the backend decides on launch.
      .catch(() => setIsWizardOpen(true))
      .finally(() => setChecking(null));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [canManageSocialAccounts]);

  // "Check again" in the no-Page notice re-runs the same check.
  const recheckPaid = useRef<(() => void) | null>(null);
  recheckPaid.current = openPaidWithPrerequisites;

  const openOrganicWithPrerequisites = useCallback(() => {
    setChecking('organic');
    socialService
      .listAccounts()
      .then((accounts: SocialAccount[]) => {
        const publishable = accounts.filter((a) => a.asset_type === 'facebook_page' || a.asset_type === 'instagram' || a.asset_type === 'linkedin_page');
        if (publishable.length === 0) {
          setNotice({
            title: 'Connect a Page or Instagram account first',
            message: `Organic posts are published to a connected Facebook Page or Instagram account, and none is connected yet.${askAdmin}`,
            action: connectAction('organic'),
            continueAnyway: null,
          });
        } else if (publishable.every((a) => connectionStatusOf(a) !== 'connected')) {
          // Phase 9 Task 2 — every publishing connection is expired/revoked.
          setNotice({
            title: 'Reconnect your Page or Instagram account',
            message: `Every connected Page / Instagram account needs to be reconnected (expired or access revoked) before a post can be published.${askAdmin}`,
            action: connectAction('organic'),
            continueAnyway: null,
          });
        } else {
          setIsOrganicModalOpen(true);
        }
      })
      .catch(() => setIsOrganicModalOpen(true))
      .finally(() => setChecking(null));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [canManageSocialAccounts]);

  const startPaid = () => {
    setWizardInitial(null);
    setWizardDraftId(null);
    guard(openPaidWithPrerequisites, 'launch a paid Meta ad campaign');
  };
  const runAgain = (campaign: AdCampaign) => {
    setWizardInitial(wizardFromCampaign(campaign));
    setWizardDraftId(null);
    guard(openPaidWithPrerequisites, 'launch a paid Meta ad campaign');
  };
  const [openingDraftId, setOpeningDraftId] = useState<number | null>(null);
  const continueDraft = (draft: AdCampaignDraft) => {
    setOpeningDraftId(draft.id);
    Promise.resolve()
      .then(() => adsService.draft(draft.id))
      .then((full) => {
        setWizardInitial(wizardFromDraft(full.form ?? {}));
        setWizardDraftId(full.id);
        guard(openPaidWithPrerequisites, 'launch a paid Meta ad campaign');
      })
      .catch((err: unknown) => {
        showToast(extractErrorMessage(err, 'Could not open the draft.'));
        loadDrafts();
      })
      .finally(() => setOpeningDraftId(null));
  };
  const deleteDraft = (draft: AdCampaignDraft) => {
    if (!window.confirm(`Delete the draft "${draft.name}"? This cannot be undone.`)) return;
    setDeletingDraftId(draft.id);
    adsService
      .deleteDraft(draft.id)
      .then(() => {
        setDrafts((prev) => prev.filter((d) => d.id !== draft.id));
        showToast('Draft deleted.');
      })
      .catch((err: unknown) => showToast(extractErrorMessage(err, 'Could not delete the draft.')))
      .finally(() => setDeletingDraftId(null));
  };
  const startOrganic = () => guard(openOrganicWithPrerequisites, 'publish an organic post');

  // Returning from the Social Accounts connect flow (?open=paid|organic):
  // re-run the same prerequisite check once, then drop the parameter.
  const requestedOpen = searchParams.get('open');
  useEffect(() => {
    if (noTenantSelected || (requestedOpen !== 'paid' && requestedOpen !== 'organic')) return;
    const next = new URLSearchParams(searchParams);
    next.delete('open');
    setSearchParams(next, { replace: true });
    // Phase 10 Task 3 — a read-only user is never dropped into a flow they cannot complete.
    if (requestedOpen === 'paid') {
      if (canLaunchAds) openPaidWithPrerequisites();
    } else if (canPostOrganic) openOrganicWithPrerequisites();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [requestedOpen, noTenantSelected]);

  const [followUp, setFollowUp] = useState<{ account: typeof selectedAccountId; draft: FollowUpDraft } | null>(null);
  useEffect(() => setFollowUp(null), [selectedAccountId]);
  const handleLaunched = (draft?: FollowUpDraft) => {
    if (draft) setFollowUp({ account: selectedAccountId, draft });
    setIsWizardOpen(false);
    setWizardInitial(null);
    setWizardDraftId(null);
    showToast('Submitted to Meta. Delivery is not yet confirmed.');
    loadCampaigns();
    loadDrafts();
  };

  const handlePublished = (posts: OrganicPost[]) => {
    const allScheduled = posts.length > 0 && posts.every((p) => p.status === 'scheduled');
    showToast(allScheduled ? 'Post scheduled.' : 'Post published.');
    setOrganicRefreshKey((k) => k + 1);
  };

  const toggleStatus = (campaign: AdCampaign) => {
    if (!canToggle(campaign)) return;
    setBusyId(campaign.id);
    const action = campaign.status === 'ACTIVE' ? adsService.pause(campaign.id) : adsService.resume(campaign.id);

    action
      .then((res) => {
        setCampaigns((prev) => prev.map((c) => (c.id === campaign.id ? res.data : c)));
        showToast(res.message || (campaign.status === 'ACTIVE' ? 'Campaign paused.' : 'Campaign resumed.'));
      })
      .catch((err: unknown) => {
        // Phase 10 Task 2 — a campaign-state error carries the current row (e.g. now UNAVAILABLE).
        const current = errorCampaign(err);
        if (current) setCampaigns((prev) => prev.map((c) => (c.id === current.id ? current : c)));
        showToast(extractErrorCode(err) === 'AD_PROVIDER_OUTCOME_UNKNOWN' ? OUTCOME_UNKNOWN_CHANGE : extractErrorMessage(err, 'Action failed.'));
      })
      .finally(() => setBusyId(null));
  };

  const updateCampaignInPlace = (updated: AdCampaign) => {
    setCampaigns((prev) => prev.map((c) => (c.id === updated.id ? updated : c)));
  };

  // A filtered or later page with no rows still "has campaigns" (shows "no match", not the empty state).
  const hasCampaigns = useMemo(() => campaigns.length > 0 || search !== '' || statusFilter !== '' || campaignPage > 1, [campaigns, search, statusFilter, campaignPage]);

  const filteredCampaigns = useMemo(() => {
    const term = search.trim().toLowerCase();
    return campaigns.filter((c) => {
      if (statusFilter && c.status !== statusFilter) return false;
      if (term && !c.name.toLowerCase().includes(term)) return false;
      return true;
    });
  }, [campaigns, search, statusFilter]);

  const delivery = useAdDelivery(filteredCampaigns, selectedAccountId, !noTenantSelected && !isWizardOpen && !isLoading && !pageError);
  const activeAccounts = new Set(filteredCampaigns.filter(c => c.status === 'ACTIVE' && c.ad_account_id).map(c => c.ad_account_id));
  const preferredAccount = activeAccounts.size === 1 ? [...activeAccounts][0] : undefined;

  const hasActiveFilters = search !== '' || statusFilter !== '';
  const clearFilters = () => {
    setSearch('');
    setStatusFilter('');
    setCampaignPage(1);
  };

  // Metrics are only as fresh as the last CheckAdPerformanceRules cron
  // tick (every 15 min) — see AdCampaignController's docblock on why the
  // list endpoint serves cached figures instead of a live Meta call per
  // page load. Surfaced here so the tenant isn't misled into thinking
  // spend/leads are real-time.
  const lastRefreshedAt = useMemo(() => {
    const timestamps = campaigns.map((c) => c.last_checked_at).filter((t): t is string => t !== null);
    if (timestamps.length === 0) return null;
    return timestamps.reduce((latest, t) => (t > latest ? t : latest));
  }, [campaigns]);

  return (
    <div className="ads-launcher px-3 py-4 sm:p-6">
      <div className="w-full">
        {!isWizardOpen && (
          <div className="ads-header mb-5 flex flex-wrap items-center justify-between gap-4">
            <div>
              <h1 className="font-display text-lg font-bold" style={{ color: indigo.ink }}>
                Meta Ads Launcher
              </h1>
              <p className="mt-1 text-sm" style={{ color: indigo.muted }}>
                Manage campaigns, track delivery and monitor spend.
              </p>
            </div>
            <div className="ads-actions flex items-center gap-2">
              <Link
                to="/social/ads/dashboard"
                data-testid="open-ads-dashboard"
                className="flex items-center gap-2 rounded-lg border px-4 py-2 text-sm font-semibold"
                style={{ borderColor: indigo.border, color: indigo.ink }}
              >
                <BarChart3 className="h-4 w-4" />
                Dashboard
              </Link>
              {canPostOrganic && (
              <button
                onClick={startOrganic}
                aria-busy={checking === 'organic'}
                title={noTenantSelected ? 'You will be asked which client to post for.' : undefined}
                data-testid="open-organic-post"
                className="flex items-center gap-2 rounded-lg border px-4 py-2 text-sm font-semibold"
                style={{ borderColor: indigo.border, color: indigo.ink }}
              >
                {checking === 'organic' ? <Loader2 className="h-4 w-4 animate-spin" /> : <Share2 className="h-4 w-4" />}
                Organic Post
              </button>
              )}
              {canLaunchAds && (
              <button
                onClick={startPaid}
                aria-busy={checking === 'paid'}
                title={noTenantSelected ? 'You will be asked which client to launch it for.' : undefined}
                data-testid="open-paid-campaign"
                className="flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold text-white"
                style={{ background: activeGradient }}
              >
                {checking === 'paid' ? <Loader2 className="h-4 w-4 animate-spin" /> : <Rocket className="h-4 w-4" />}
                Paid Meta Ad Campaign
              </button>
              )}
            </div>
          </div>
        )}

        {followUp && followUp.account === selectedAccountId && <LeadFollowUp draft={followUp.draft} close={() => setFollowUp(null)} />}
        {isWizardOpen ? (
          <LaunchWizardModal
            onClose={() => {
              setIsWizardOpen(false);
              setWizardInitial(null);
              setWizardDraftId(null);
              // Phase 10 Task 2 — a failed or unconfirmed launch is a stored row too.
              loadCampaigns();
              loadDrafts();
            }}
            onLaunched={handleLaunched}
            canManageSocialAccounts={canManageSocialAccounts}
            initial={wizardInitial}
            draftId={wizardDraftId}
            onDraftSaved={loadDrafts}
          />
        ) : noTenantSelected ? (
          <SelectClientNotice message="Ad campaigns belong to a client. Select one to view or launch their campaigns." onSelect={() => openPicker('view or launch ad campaigns')} />
        ) : (
          <>
            {pageError && (
              <DismissibleAlert className="mb-4 flex items-start gap-2 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                <AlertCircle className="mt-0.5 h-4 w-4 flex-shrink-0" />
                {pageError}
              </DismissibleAlert>
            )}

            {accountProblem && (
              <div className="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="alert" data-testid="ads-account-problem">
                <span className="flex items-start gap-2">
                  <AlertCircle className="mt-0.5 h-4 w-4 flex-shrink-0" />
                  {adAccountInfo?.name && <strong>{adAccountInfo.name}</strong>} {accountProblem}
                </span>
                <MetaPaymentSteps startOpen adAccountId={adAccountInfo?.provider_id} />
              </div>
            )}

            {canLaunchAds && (
              <div className="mb-5 flex flex-wrap items-start gap-x-6 gap-y-2">
                <details className="min-w-0 open:w-full">
                  <summary className="cursor-pointer text-sm font-semibold text-emerald-800">
                    Meta recommendations &amp; campaign library
                  </summary>
                  <div className="mt-3">
                    <MetaOpportunities key={`opportunities-${selectedAccountId ?? 'own'}`} preferred={preferredAccount} onAccount={setBillingAccountId} />
                  </div>
                </details>
                <PublishedPages key={`landing-${selectedAccountId ?? 'own'}`} />
              </div>
            )}
            {canLaunchAds && drafts.length > 0 && (
              <div className="mb-6" data-testid="ad-drafts">
                <h2 className="mb-2 text-sm font-semibold text-slate-900">Drafts ({drafts.length})</h2>
                <TableCard>
                  <ul className="divide-y divide-slate-100">
                    {drafts.map((draft) => (
                      <li key={draft.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm">
                        <div className="min-w-0">
                          <p className="truncate font-medium text-slate-900">{draft.name}</p>
                          <p className="text-xs text-slate-500">Saved {formatDate(draft.updated_at)}</p>
                          {draft.last_error && (
                            <p className="mt-1 text-xs text-red-600" data-testid="draft-last-error">
                              Last launch failed: {draft.last_error}
                              {/geocode/i.test(draft.last_error) && <span className="block">{GEOCODE_HELP}</span>}
                            </p>
                          )}
                        </div>
                        <div className="flex items-center gap-1.5">
                          <button
                            type="button"
                            onClick={() => continueDraft(draft)}
                            disabled={openingDraftId === draft.id}
                            className="rounded-lg border border-emerald-200 px-3 py-1.5 text-xs font-semibold text-emerald-800 hover:bg-emerald-50"
                          >
                            Continue
                          </button>
                          <button
                            type="button"
                            onClick={() => deleteDraft(draft)}
                            disabled={deletingDraftId === draft.id}
                            aria-label={`Delete draft ${draft.name}`}
                            className="rounded-lg border border-red-200 px-2 py-1.5 text-red-600 hover:bg-red-50 disabled:opacity-60"
                          >
                            {deletingDraftId === draft.id ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Trash2 className="h-3.5 w-3.5" />}
                          </button>
                        </div>
                      </li>
                    ))}
                  </ul>
                </TableCard>
              </div>
            )}

            {hasCampaigns && (
              <div className="mb-3 flex flex-wrap items-center gap-2 text-xs text-slate-600">
                {delivery.visible && <>
                  <button type="button" className="rounded-lg border border-emerald-200 bg-white px-3 py-1.5 font-medium text-emerald-800 disabled:opacity-60"
                    onClick={delivery.refresh} disabled={delivery.loading}>
                    {delivery.loading ? 'Checking Meta…' : 'Refresh delivery'}
                  </button>
                </>}
                {canLaunchAds && <>
                  <SyncMetaReports key={selectedAccountId} query={{ range: '30d' }} onDone={loadCampaigns} />
                </>}
                <details className="open:w-full">
                  <summary className="cursor-pointer py-2 font-medium">About metrics</summary>
                  <p>Delivery refreshes every minute. Report sync covers the last 30 days including today across all linked campaigns.</p>
                  <p className="mt-2 text-xs" style={{ color: indigo.muted }}>
                    {lastRefreshedAt ? 'Last Auto-Budget Guard check · ' + formatDate(lastRefreshedAt)
                      : 'No Auto-Budget Guard check recorded for these campaigns yet.'}
                    {' '}CRM totals count form submissions matched by ad ID. Cost per result uses Meta figures only.
                  </p>
                </details>
              </div>
            )}

            <div className="ads-filters mb-4 flex flex-wrap items-center gap-3">
              <SearchInput value={search} onChange={(v) => { setSearch(v); setCampaignPage(1); }} placeholder="Search campaigns…" />
              <StatusFilterSelect value={statusFilter} onChange={(v) => { setStatusFilter(v); setCampaignPage(1); }} options={CAMPAIGN_STATUS_OPTIONS} allLabel="All campaign states" />
              <ClearFiltersButton active={hasActiveFilters} onClear={clearFilters} />
            </div>

            <TableCard>
              <table className="ads-table min-w-full divide-y divide-slate-200 text-sm">
                <thead className="bg-slate-50">
                  <tr>
                    <th className="px-4 py-3 text-left font-medium text-slate-600">Campaign</th>
                    <th className="px-4 py-3 text-left font-medium text-slate-600">Meta delivery</th>
                    <th className="px-4 py-3 text-left font-medium text-slate-600">Spend</th>
                    <th className="px-4 py-3 text-left font-medium text-slate-600">Results</th>
                    <th className="px-4 py-3 text-left font-medium text-slate-600">Cost per result</th>
                    <th className="px-4 py-3 text-left font-medium text-slate-600">Auto-pause limit</th>
                    <th className="px-4 py-3 text-right font-medium text-slate-600">Actions</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {isLoading ? (
                    <tr>
                      <td colSpan={7} className="px-4 py-10 text-center">
                        <Loader2 className="mx-auto h-5 w-5 animate-spin" style={{ color: indigo.muted }} />
                      </td>
                    </tr>
                  ) : !hasCampaigns ? (
                    <tr>
                      <td colSpan={7} className="px-4 py-10 text-center text-sm text-slate-500" data-testid="ads-empty">
                        <p>No campaigns launched yet.</p>
                        {canLaunchAds && (
                        <button
                          type="button"
                          onClick={startPaid}
                          className="mt-3 inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold text-white"
                          style={{ background: activeGradient }}
                        >
                          <Rocket className="h-4 w-4" />
                          Launch your first campaign
                        </button>
                        )}
                      </td>
                    </tr>
                  ) : filteredCampaigns.length === 0 ? (
                    <tr>
                      <td colSpan={7} className="px-4 py-10 text-center text-sm text-slate-500">
                        No campaigns match the current filters.
                      </td>
                    </tr>
                  ) : (
                    filteredCampaigns.map((campaign) => (
                      <tr className="ads-row" key={campaign.id}>
                        <td className="px-4 py-3">
                          <p className="font-medium text-slate-900">{campaign.name}</p>
                          <p className="text-xs" style={{ color: indigo.muted }}>
                            {AD_OBJECTIVE_LABELS[campaign.objective]} · {budgetSummary(campaign)}
                          </p>
                          <CampaignSchedule campaign={campaign} />
                          {canLaunchAds && ['ACTIVE', 'PAUSED'].includes(campaign.status) && <CampaignAdvice key={campaign.id} id={campaign.id} />}
                          {(campaign.status === 'ACTIVE' || campaign.status === 'PAUSED') && (
                            <p className="mt-1 text-xs text-slate-500">
                              WapHub · {campaign.status === 'ACTIVE' ? 'Campaign enabled' : 'Campaign paused'}
                              {campaign.impressions > 0 && !(campaign.objective === 'LEAD_GENERATION' && (campaign.report || delivery.rows[campaign.id]?.report)) && ` · ${campaign.impressions.toLocaleString('en-IN')} impressions recorded to date`}
                            </p>
                          )}
                        </td>
                        <td className="px-4 py-3">
                          {campaign.status === 'ACTIVE' || campaign.status === 'PAUSED' ? (
                            <AdDeliveryStatus campaign={campaign} row={delivery.rows[campaign.id]} loading={delivery.loading}
                              failed={delivery.failed} checked={delivery.checked} canConnect={canManageSocialAccounts} />
                          ) : (
                            <span className={`inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset ${STATUS_BADGE[campaign.status]}`}>
                              {campaign.status}
                            </span>
                          )}
                          {campaign.auto_paused_at && (
                            <p className="mt-1 max-w-[180px] text-xs text-amber-600" title={campaign.auto_pause_reason ?? undefined}>
                              Auto-paused: {campaign.auto_pause_reason}
                            </p>
                          )}
                          {campaign.status === 'PAUSED' && stopNote(campaign) && (
                            <p className="mt-1 max-w-[220px] text-xs text-amber-700" data-testid={`ad-stop-note-${campaign.id}`}>
                              {stopNote(campaign)}
                            </p>
                          )}
                          {campaign.last_provider_error && (
                            <p className="mt-1 max-w-[220px] text-xs text-red-600" title={campaign.last_provider_error}>
                              {campaign.last_provider_error}
                              {setupHint(campaign.last_provider_error) && <span className="mt-1 block">{setupHint(campaign.last_provider_error)}</span>}
                            </p>
                          )}
                        </td>
                        <CampaignResults campaign={campaign} row={delivery.rows[campaign.id]} failed={delivery.failed} />
                        <td data-label="Auto-pause limit" className="px-4 py-3">
                          {canEditBudget ? (
                            <CplThresholdEditor campaign={campaign} onSaved={updateCampaignInPlace} />
                          ) : (
                            <span className="text-xs text-slate-700">{campaign.cpl_threshold !== null ? formatMoney(campaign.cpl_threshold, campaign.currency) : '—'}</span>
                          )}
                        </td>
                        <td className="px-4 py-3 text-right">
                          <div className="inline-flex flex-wrap items-center justify-end gap-1.5">
                          {canEditBudget && canToggle(campaign) && (
                            <button
                              type="button"
                              onClick={() => setEditingBudget(campaign)}
                              className="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                            >
                              Edit budget
                            </button>
                          )}
                          {canLaunchAds && campaign.launch_spec && (
                            <button
                              type="button"
                              onClick={() => runAgain(campaign)}
                              title="Duplicate and edit the campaign and creative before launching a new ad"
                              className="rounded-lg border border-emerald-200 px-3 py-1.5 text-xs font-semibold text-emerald-800 hover:bg-emerald-50"
                            >
                              Run again
                            </button>
                          )}
                          {canToggleAds && canToggle(campaign) ? (
                            <button
                              type="button"
                              onClick={() => toggleStatus(campaign)}
                              disabled={busyId === campaign.id}
                              className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-semibold shadow-sm disabled:opacity-60 ${
                                campaign.status === 'ACTIVE'
                                  ? 'border border-red-200 text-red-600 hover:bg-red-50'
                                  : 'text-white'
                              }`}
                              style={campaign.status === 'ACTIVE' ? undefined : { background: activeGradient }}
                            >
                              {campaign.status === 'ACTIVE' ? <Pause className="h-3.5 w-3.5" /> : <Play className="h-3.5 w-3.5" />}
                              {campaign.status === 'ACTIVE' ? 'Pause' : 'Resume'}
                            </button>
                          ) : (
                            !(canLaunchAds && campaign.launch_spec) && (
                              <span className="text-xs" style={{ color: indigo.muted }}>
                                —
                              </span>
                            )
                          )}
                          </div>
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
              {campaignTotal > 0 && (
                <Pagination
                  page={campaignPage}
                  lastPage={campaignLastPage}
                  total={campaignTotal}
                  perPage={campaignPerPage}
                  onPageChange={setCampaignPage}
                  onPerPageChange={(n) => { setCampaignPerPage(n); setCampaignPage(1); }}
                />
              )}
            </TableCard>

            {/* Phase 9 Task 6 — keyed by the selected client: switching client remounts the panel,
                so no post, insight or error of the previous client stays on screen. */}
            {canManageSocialAccounts && <OrganicPostsPanel key={selectedAccountId ?? 'own'} refreshKey={organicRefreshKey} canManageSocialAccounts={canManageSocialAccounts} canViewInsights={canViewSocialInsights} />}
          </>
        )}
      </div>

      {picker}
      {notice && (
        <GateNoticeModal
          testId="ads-prerequisite"
          title={notice.title}
          message={notice.message}
          action={notice.action}
          secondary={notice.continueAnyway ? { label: notice.continueLabel ?? 'Continue', onClick: notice.continueAnyway } : null}
          onClose={() => setNotice(null)}
        />
      )}
      {editingBudget && (
        <BudgetEditModal
          campaign={editingBudget}
          onClose={() => setEditingBudget(null)}
          onSaved={(updated) => {
            updateCampaignInPlace(updated);
            setEditingBudget(null);
            showToast('Budget updated.');
          }}
        />
      )}
      {isOrganicModalOpen && <OrganicPostModal onClose={() => setIsOrganicModalOpen(false)} onPublished={handlePublished} canManageSocialAccounts={canManageSocialAccounts} />}

      {toast && (
        <div className="fixed bottom-6 right-6 z-50 rounded-lg bg-slate-900 px-4 py-3 text-sm font-medium text-white shadow-lg">
          {toast}
        </div>
      )}
    </div>
  );
}
