import type { PlanLimits } from './account';
/**
 * Module 8 — Multi-Tenant Billing, Payment Gateway Integration & Automated
 * Invoicing type definitions. Mirrors PaymentGatewayController /
 * PaymentWebhookController / BillingController / GatewaySettingsController's
 * JSON shapes.
 */

import type { EngineType, BillingModel, PaymentMode } from './subscription';
import type { PaginatedResponse } from './account';

/** 'manual' = recorded by a Super Admin or Agent (cash, bank transfer, UPI, cheque). */
export type PaymentGateway = 'razorpay' | 'stripe' | 'phonepe' | 'manual'; // + PhonePe (2026-10-20)
// 'cancelled' (a withdrawn request) and 'refunded' (QA fixes, 2026-10-14) are shown as they are.
export type InvoiceStatus = 'pending' | 'paid' | 'failed' | 'cancelled' | 'refunded';
export type GatewayMode = 'test' | 'live';

/** GET /api/billing/plans — one entry per App\Support\PlanCatalog plan. */
export interface Plan {
  key: string;
  label: string;
  description: string;
  engine_type: EngineType;
  billing_model: BillingModel;
  total_allocated_messages: number | null;
  duration_days: number;
  /** Decimal-cast-style string (e.g. "499.00") — see subscription.ts's rate_per_message note. */
  price: string;
  tax_amount: string;
  total_amount: string;
  /** Plan purchase rules (PlanChangePolicy): what this plan's button may do for this account. */
  purchase?: PlanPurchase | null;
  /** Plan restructure (2026-10-15): users / templates / journeys / broadcasts / marketing caps (null = unlimited). */
  limits?: PlanLimits;
  /** A custom plan built for this client. */
  is_custom?: boolean;
  /** General WhatsApp sending (whatsapp_send); false on the CRM plan, which sends only from the CRM (2026-10-18). */
  sends_messages?: boolean;
  /** What the plan includes besides messages, e.g. "CRM", "Social media" (QA fixes, 2026-10-14). */
  features?: string[];
}

/** Each plan limit of the running plan and how much of it is used. */
export type PlanUsage = Record<keyof PlanLimits, { limit: number | null; used: number; resets_at?: string | null }>;

export type PlanPurchaseAction = 'new' | 'renew' | 'upgrade' | 'pending' | 'renew_after_expiry' | 'downgrade_after_expiry';

export interface PlanPurchase {
  action: PlanPurchaseAction;
  allowed: boolean;
  /** Why it is refused, or the upgrade warning. */
  message: string | null;
}

export interface PlanStatus {
  running: boolean;
  expires_at: string | null;
  /** The last plan paid for (the running one when `running`). */
  plan_key: string | null;
  plan_label: string | null;
  pending_invoice: { id: number; invoice_number: string; plan_key: string; plan_label: string; total_amount: string; plan_change: string | null } | null;
}

export interface CustomPlanRequestPayload {
  name: string;
  email: string;
  phone: string;
  company?: string | null;
  expected_messages?: number | null;
  whatsapp_numbers?: number | null;
  team_users?: number | null;
  requirement: string;
}

export interface CustomPlanRequest extends CustomPlanRequestPayload {
  id: number;
  status: 'new' | 'contacted' | 'closed';
  admin_note: string | null;
  account: { id: number; company_name: string } | null;
  handled_by: { id: number; name: string } | null;
  contacted_at: string | null;
  created_at: string;
}

export interface PlansResponse {
  plans: Plan[];
  plan_status?: PlanStatus | null;
  plan_usage?: PlanUsage | null;
  /** Gateways that are both enabled AND fully configured — the only ones checkout can offer. */
  available_gateways: PaymentGateway[];
  tax_rate: number;
}

/** POST /api/billing/create-order */
export interface CreateOrderPayload {
  plan_key: string;
  gateway: PaymentGateway;
}

export interface CreateOrderResponse {
  invoice_id: number;
  invoice_number: string;
  gateway: PaymentGateway;
  order_id: string;
  /** Stripe only — the PaymentIntent's client_secret, needed by Stripe.js to confirm. */
  client_secret: string | null;
  /** Public Key ID / publishable key — safe for the browser, never the secret. */
  key_id: string | null;
  /** Smallest currency unit (paise for INR) — what both gateway SDKs expect. */
  amount: number;
  currency: string;
  plan: { key: string; label: string };
  /** PhonePe (2026-10-20): its hosted payment page — the browser goes there and comes back to /billing/phonepe-return. */
  redirect_url?: string | null;
}

/** POST /api/billing/verify-payment */
export interface VerifyPaymentPayload {
  invoice_id: number;
  razorpay_order_id?: string;
  razorpay_payment_id?: string;
  razorpay_signature?: string;
  payment_intent_id?: string;
  /** PhonePe (2026-10-20): our merchant order id, from the return page's URL. */
  phonepe_order_id?: string;
}

export interface VerifyPaymentResponse {
  message: string;
  invoice: Invoice;
  subscription: unknown; // Full Subscription shape — see subscription.ts; not re-typed here to avoid import cycles.
}

export interface Invoice {
  id: number;
  account_id: number;
  invoice_number: string;
  plan_key: string;
  plan_label: string;
  amount: string;
  tax_amount: string;
  total_amount: string;
  currency: string;
  payment_gateway: PaymentGateway;
  gateway_order_id: string | null;
  gateway_payment_id: string | null;
  status: InvoiceStatus;
  paid_at: string | null;
  created_at: string;
  updated_at: string;
  /** How long the purchase runs: days for a plan, months for an add-on. Null when there is no fixed term. */
  term?: { days: number } | { months: number } | null;
}

/**
 * Razorpay Checkout.js's global constructor, attached to `window` once
 * https://checkout.razorpay.com/v1/checkout.js loads. Deliberately hand-
 * declared (no official npm types package is installed — see
 * loadRazorpayScript.ts) and kept to only the fields this app actually
 * passes/reads.
 */
export interface RazorpayCheckoutOptions {
  key: string;
  amount: number;
  currency: string;
  name: string;
  description?: string;
  order_id: string;
  handler: (response: RazorpaySuccessResponse) => void;
  modal?: { ondismiss?: () => void };
  theme?: { color?: string };
}

export interface RazorpaySuccessResponse {
  razorpay_order_id: string;
  razorpay_payment_id: string;
  razorpay_signature: string;
}

export interface RazorpayCheckoutInstance {
  open: () => void;
}

// -------------------------------------------------------------------------
// Super Admin — Payment Gateway Configuration ("Zero-Code Admin UI")
// -------------------------------------------------------------------------

/** GET /api/admin/billing/gateway-settings — secrets are NEVER returned, only *_secret_set booleans. */
export interface GatewaySettings {
  gateway: PaymentGateway;
  mode: GatewayMode;
  is_enabled: boolean;
  is_fully_configured: boolean;
  test_key_id: string | null;
  test_key_secret_set: boolean;
  test_webhook_secret_set: boolean;
  live_key_id: string | null;
  live_key_secret_set: boolean;
  live_webhook_secret_set: boolean;
  /** PhonePe only (2026-10-20). */
  test_client_version?: string | null;
  test_webhook_username?: string | null;
  live_client_version?: string | null;
  live_webhook_username?: string | null;
  webhook_url?: string;
}

/**
 * POST /api/admin/billing/gateway-settings/{gateway} — partial update.
 * Every field is optional: omitting a secret field leaves the previously
 * saved value untouched (see GatewaySettingsController::update()).
 */
export interface UpdateGatewaySettingsPayload {
  mode?: GatewayMode;
  is_enabled?: boolean;
  test_key_id?: string | null;
  test_key_secret?: string | null;
  test_webhook_secret?: string | null;
  live_key_id?: string | null;
  live_key_secret?: string | null;
  live_webhook_secret?: string | null;
  test_client_version?: string | null;
  test_webhook_username?: string | null;
  live_client_version?: string | null;
  live_webhook_username?: string | null;
}

// Re-exported for convenience where callers only need PaymentMode alongside billing types.
export type { PaymentMode };

// -------------------------------------------------------------------------
// Super Admin — Billing Overview (Client Billing Summary)
// -------------------------------------------------------------------------

export type ClientPaymentStatus = 'active' | 'overdue';

/**
 * One row per client. plan_label/amount are derived from the account's
 * current subscription — see BillingController::clientSummary()'s
 * docblock for why there's no separate stored "plan name"/cadence field.
 * All fields are null when the client has no current subscription yet.
 */
export interface ClientBillingSummaryRow {
  account_id: number;
  company_name: string;
  plan_label: string | null;
  /** Raw billing model, alongside the derived plan_label — drives the Usage/Wallet rupee breakdown below (per_message only). */
  billing_model: BillingModel | null;
  amount: string | null;
  used_messages: number | null;
  total_allocated_messages: number | null;
  /** Decimal-cast string (e.g. "0.1500"), same contract as Subscription.rate_per_message — null except for billing_model 'per_message'. */
  rate_per_message: string | null;
  /** used_messages * rate_per_message, rounded to 2dp. Null except for billing_model 'per_message'. */
  amount_used: number | null;
  /** (total_allocated_messages - used_messages) * rate_per_message, rounded to 2dp. Null except for billing_model 'per_message' with a set quota. */
  amount_remaining: number | null;
  payment_status: ClientPaymentStatus;
  renewal_date: string | null;
}

/** GET /api/billing/client-summary — Super Admin only. */
export interface ClientBillingSummaryResponse extends PaginatedResponse<ClientBillingSummaryRow> {
  /** 'account' when the Header's client switcher has narrowed this to one client, else 'global'. */
  scope: 'account' | 'global';
}
