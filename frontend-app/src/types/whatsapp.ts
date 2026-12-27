/**
 * Module 4 — WhatsApp (QR engine) connection status types.
 * Mirrors backend-api's WhatsAppController + qr-engine-service's
 * `connection:update` Socket.IO event payload.
 */

export type WhatsAppStatus = 'disconnected' | 'connecting' | 'connected';

export interface WhatsAppStatusResponse {
  status: WhatsAppStatus;
  last_connected_at: string | null;
  /** Linked WhatsApp number (digits, country code first). Null unless connected. */
  phone_number?: string | null;
  /** The default number slot; the connect modal uses it to receive that slot's events. */
  number_id?: number | null;
  /** QA fixes (2026-10-14): the engine of the account being looked at. */
  engine_type?: 'qr' | 'meta' | 'none' | null;
}

/** One WhatsApp number slot of an account (GET /api/whatsapp/numbers). */
export type WhatsAppNumberStatus = 'pending_payment' | 'unlinked' | 'linked' | 'paused';

export interface WhatsAppNumberRow {
  id: number;
  phone_number: string;
  /** The client's own name for the channel (2026-10-18). */
  label?: string | null;
  /** True for a default slot auto-created with no number typed yet -- show a friendly label, not phone_number as-is. */
  has_pending_number: boolean;
  is_included: boolean;
  is_default: boolean;
  status: WhatsAppNumberStatus;
  locked: boolean;
  /** Server rule: linked, paid, every number linked, subscription active. */
  can_set_default: boolean;
  term_ends_at: string | null;
}

export interface WhatsAppNumbersResponse {
  data: WhatsAppNumberRow[];
  /** True once the plan + add-ons are paid: numbers and the default cannot change. */
  locked: boolean;
}

/** An add-on purchase invoice (POST /api/whatsapp/numbers/purchase). */
export interface AddonInvoice {
  id: number;
  invoice_number: string;
  status: 'pending' | 'paid' | 'failed';
  /** GST-inclusive total. No tax line is shown. */
  total_amount: number;
  currency: string;
  items: { description: string; quantity: number; amount: number }[];
  numbers: { id: number; phone_number: string; status: WhatsAppNumberStatus; term_ends_at: string | null }[];
}

/** Payload of the `connection:update` event emitted by qr-engine-service. */
export interface ConnectionUpdatePayload {
  status: WhatsAppStatus;
  /** Base64 data: URL PNG, present only while status === 'connecting'. */
  qr: string | null;
  /**
   * 8-character code from WhatsApp for phone-number login, present only after
   * a start-session call with a phone number. Shown to the user as-is.
   */
  pairing_code?: string | null;
  pairing_request_id?: string | null;
  error?: string;
}

/**
 * Super Admin WhatsApp Device Integration — one row of
 * GET /admin/whatsapp/devices (WhatsAppController::adminIndex()): every
 * tenant account's device status in one table, so a Super Admin doesn't
 * have to select each account one at a time just to see who's connected.
 */
export interface AdminWhatsAppDevice {
  account_id: number;
  company_name: string;
  status: WhatsAppStatus;
  last_connected_at: string | null;
}

/**
 * Module 5 — Meta Cloud API credential configuration types.
 * Mirrors backend-api's MetaConfigController JSON responses.
 */

export interface MetaConfigResponse {
  configured: boolean;
  meta_phone_number_id: string | null;
  meta_waba_id: string | null;
  /** Never the raw token — always masked server-side (bullet chars + last 4). */
  meta_access_token_masked: string | null;
  meta_webhook_verify_token: string | null;
  /** Absolute URL to paste into the Meta App Dashboard's webhook config. */
  webhook_url: string;
  /**
   * Phase 4 Task 2 — live connection state for the Meta provider, set to
   * 'connected' by the backend once credentials verify against the Graph
   * API. Carries no credential material. Optional because a cached
   * response from before this field existed simply omits it.
   */
  connection_status?: 'connected' | 'connecting' | 'disconnected' | string;
}

export interface SaveMetaConfigPayload {
  meta_phone_number_id: string;
  meta_waba_id: string;
  meta_access_token: string;
}

export interface TestMetaConnectionPayload {
  meta_phone_number_id: string;
  meta_access_token: string;
}

export interface TestMetaConnectionResult {
  success: boolean;
  verified_name?: string | null;
  display_phone_number?: string | null;
  error?: string | null;
}

/** Response of POST /whatsapp/meta-config (store) — includes save confirmation fields. */
export interface SaveMetaConfigResponse extends MetaConfigResponse {
  message: string;
  verified_name: string | null;
  display_phone_number: string | null;
}

/**
 * Phase 1 — Meta Channel Creation (per-tenant Meta App model). The
 * tenant's own Facebook App (ID/Secret/Config ID), the prerequisite for
 * the "Connect with Facebook" Embedded Signup button. Mirrors backend-api's
 * MetaConfigController::appCredentials()/saveAppCredentials().
 */
export interface MetaAppCredentialsResponse {
  /** True when "Connect with Facebook" can run (own app or the platform's, 2026-10-18). */
  configured: boolean;
  /** The client saved its own Meta app (used instead of the platform's). */
  own_app?: boolean;
  /** The platform's Meta app + Embedded Signup config are set up by the Super Admin. */
  platform_app?: boolean;
  /** 2026-10-20: 'login' = Facebook login + pick a number (default); 'embedded' = Meta's Embedded Signup. */
  mode?: 'login' | 'embedded';
  meta_app_id: string | null;
  meta_config_id: string | null;
}

export interface SaveMetaAppCredentialsPayload {
  meta_app_id: string;
  meta_app_secret: string;
  meta_config_id: string;
}

export interface SaveMetaAppCredentialsResponse {
  message: string;
  meta_app_id: string;
  meta_config_id: string;
}

/**
 * GET /whatsapp/meta-config/oauth/start — what FB.login() needs. Never the App Secret.
 * 2026-10-20: `mode` 'login' (default, before Meta's Tech Provider approval) = a Facebook login with the
 * WhatsApp permissions in `scope` (or, since 2026-12-03, a Facebook Login for Business configuration in
 * `meta_config_id` when the platform set one); 'embedded' = Meta's Embedded Signup with `meta_config_id`.
 */
export interface MetaOAuthStartResponse {
  mode?: 'login' | 'embedded';
  meta_app_id: string;
  meta_config_id?: string;
  scope?: string;
}

/** POST /whatsapp/meta-config/oauth/login/accounts — the WhatsApp Business accounts and numbers the user shared. */
export interface MetaLoginAccount {
  waba_id: string;
  name: string;
  numbers: Array<{ phone_number_id: string; display_phone_number: string; verified_name: string }>;
}

export interface MetaLoginAccountsResponse {
  nonce: string;
  accounts: MetaLoginAccount[];
}

/**
 * POST /whatsapp/meta-config/oauth/exchange — sent once FB.login()'s
 * Embedded Signup callback fires with a `code` and the chosen WABA/number
 * (Meta's SDK message event carries waba_id/phone_number_id directly).
 */
export interface MetaOAuthExchangePayload {
  code: string;
  waba_id: string;
  phone_number_id: string;
}

export interface MetaOAuthExchangeResponse {
  message: string;
  meta_phone_number_id: string;
  meta_waba_id: string;
  connection_status: string;
}

