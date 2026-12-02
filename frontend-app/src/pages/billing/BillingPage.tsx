import { useCallback, useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { AxiosError } from 'axios';
import {
  AlertTriangle,
  ArrowLeft,
  CheckCircle2,
  CreditCard,
  Download,
  Loader2,
  Package,
  ShieldCheck,
  XCircle,
  Zap,
  Columns3,
} from 'lucide-react';
import { useAuth } from '../../core/context/AuthContext';
import billingService from '../../services/billingService';
import StripeCardModal from '../../components/billing/StripeCardModal';
import QuotaTopUpModal from '../../components/billing/QuotaTopUpModal';
import RecordAddonPaymentModal from '../../components/billing/RecordAddonPaymentModal';
import { useOnlineInvoicePayment } from '../../components/billing/useOnlineInvoicePayment';
import ClientBillingSummaryTable from '../../components/billing/ClientBillingSummaryTable';
import PendingInvoicesCard from '../../components/billing/PendingInvoicesCard';
import AmountsDueCard from '../../components/billing/AmountsDueCard';
import MessageWalletCard from '../../components/billing/MessageWalletCard';
import PlanCard, { type ConfiguredPlanFeatures } from '../../components/plans/PlanCard';
import PlanCompareModal from '../../components/plans/PlanCompareModal';
import type { MessageRates } from '../../components/common/PerMessageRates';
import messageWalletService from '../../services/messageWalletService';
import { loadSite } from '../../website/siteData';
import MessageWalletAdminCard from '../../components/billing/MessageWalletAdminCard';
import ContactSalesModal from '../../components/billing/ContactSalesModal';
import CustomPlanRequestsCard from '../../components/billing/CustomPlanRequestsCard';
import PlanUsageCard from '../../components/billing/PlanUsageCard';
import ConfirmModal from '../../components/common/ConfirmModal';
import { PageHeader, PageShell } from '../../components/common/PageShell';
import { TableSkeletonRows } from '../../components/common/Skeleton';
import { loadRazorpayScript } from '../../utils/loadRazorpayScript';
import type { ApiErrorResponse } from '../../types/auth';
import type { PaginatedResponse } from '../../types/account';
import type { BillingModel, Subscription } from '../../types/subscription';
import type {
  CreateOrderResponse,
  Invoice,
  Plan,
  PlansResponse,
  PaymentGateway,
  RazorpaySuccessResponse,
} from '../../types/billing';
import DismissibleAlert from '../../components/common/DismissibleAlert';

const badgeClass: Record<string, string> = {
  active: 'bg-emerald-50 text-emerald-700 border-emerald-200',
  expired: 'bg-red-50 text-red-700 border-red-200',
  exhausted: 'bg-amber-50 text-amber-700 border-amber-200',
  paid: 'bg-emerald-50 text-emerald-700 border-emerald-200',
  pending: 'bg-amber-50 text-amber-700 border-amber-200',
  failed: 'bg-red-50 text-red-700 border-red-200',
};

function StatusBadge({ status }: { status: string }) {
  const cls = badgeClass[status] ?? 'bg-slate-50 text-slate-700 border-slate-200';
  return (
    <span className={`inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-medium capitalize ${cls}`}>
      {status}
    </span>
  );
}

function formatMoney(amount: string, currency = 'INR'): string {
  // ₹4,999 (QA fixes, 2026-10-14) — paise only when there are any.
  const value = Number(amount);
  const text = value.toLocaleString('en-IN', { minimumFractionDigits: Number.isInteger(value) ? 0 : 2, maximumFractionDigits: 2 });
  return currency === 'INR' ? `₹${text}` : `${currency} ${text}`;
}

function formatDate(value: string | null): string {
  if (!value) return '—';
  return new Date(value).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
}

function extractMessage(err: unknown, fallback: string): string {
  if (err instanceof Error && err.message) return err.message;
  const axiosErr = err as AxiosError<ApiErrorResponse>;
  return axiosErr.response?.data?.message ?? fallback;
}

interface StripeModalState {
  invoiceId: number;
  clientSecret: string;
  publishableKey: string;
  planLabel: string;
  amountDisplay: string;
}

/**
 * Module 8 — self-service Billing & Upgrade page. Tenant Admin only
 * (route-gated permission="manage-subscriptions"). Orchestrates both
 * gateway client SDKs from one place: Razorpay Checkout.js is imperative
 * (loaded once, then `new window.Razorpay(...).open()`), while Stripe
 * needs a mounted <Elements> tree — that half is delegated to
 * StripeCardModal.
 */
export default function BillingPage() {
  const { user, isSuperAdmin, hasRole } = useAuth();
  // 2026-12-02: ?upgrade=<page> - the client was sent here from a feature its plan (or free trial) lacks.
  const [searchParams] = useSearchParams();
  const upgradeFrom = searchParams.get('upgrade');
  // Who may record a manual payment: Super Admin, or an Agent (for its own clients;
  // the server enforces that and refuses the rest).
  // Re-mounts Amounts due when a wallet recharge invoice is created.
  const [dueKey, setDueKey] = useState(0);
  // 2026-10-17 -- the plan cards read exactly like the website's: the Super Admin's feature lines
  // (Website Content -> Pricing) and the live per-message rates of the wallet (Meta) plans.
  const [planLines, setPlanLines] = useState<ConfiguredPlanFeatures>([]);
  const [showCompare, setShowCompare] = useState(false);
  // A plan with the live wallet rates attached (Meta plans), for the cards and the comparison.
  const withRates = (plan: Plan) => ({
    ...plan,
    message_rates: plan.billing_model === 'wallet' ? walletRates?.rates ?? null : null,
    free_service_per_month: walletRates?.free ?? null,
  });
  const [walletRates, setWalletRates] = useState<{ rates: MessageRates; free: number } | null>(null);
  useEffect(() => {
    if (isSuperAdmin()) return;
    loadSite()
      .then((site) => setPlanLines(Array.isArray(site.pricing?.plan_features) ? site.pricing.plan_features : []))
      .catch(() => setPlanLines([]));
    messageWalletService
      .get()
      .then((w) => setWalletRates({ rates: w.rates, free: w.free_service_per_month }))
      .catch(() => setWalletRates(null));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  const canRecordPayment = isSuperAdmin() || hasRole('agent');
  const account = user?.account ?? null;
  // Wallet Visibility for Agents, disclosed: an Agent (Reseller) keeps its
  // own self-service checkout/invoice UI below exactly as before — this
  // only ADDS the same Client Billing Summary table Super Admin sees,
  // scoped server-side to the Agent's own Sub-Client tree (see
  // BillingController::clientSummary()'s agent_scope_id branch). Never
  // true for Super Admin (isSuperAdmin() already returns above it), so
  // this can't double-render the table for that role.
  const isAgent = !isSuperAdmin() && account?.account_type === 'agent';

  const [subscription, setSubscription] = useState<Subscription | null>(account?.current_subscription ?? null);
  useEffect(() => {
    setSubscription(account?.current_subscription ?? null);
  }, [account?.current_subscription]);

  const currentEngine = subscription?.engine_type ?? null;

  const [plansData, setPlansData] = useState<PlansResponse | null>(null);
  const [isLoadingPlans, setIsLoadingPlans] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [selectedGateway, setSelectedGateway] = useState<PaymentGateway | null>(null);

  const [invoices, setInvoices] = useState<PaginatedResponse<Invoice> | null>(null);
  const [invoicePage, setInvoicePage] = useState(1);
  const [isLoadingInvoices, setIsLoadingInvoices] = useState(true);
  const [downloadingId, setDownloadingId] = useState<number | null>(null);
  const [recordingInvoice, setRecordingInvoice] = useState<Invoice | null>(null);
  // Online payment is available only when Super Admin has configured a gateway
  // (the plans endpoint lists only fully configured ones). Manual payment is separate.
  const gatewayReady = (plansData?.available_gateways ?? []).some((gw) => gw !== 'manual');

  const [checkoutPlanKey, setCheckoutPlanKey] = useState<string | null>(null);
  const [checkoutError, setCheckoutError] = useState<string | null>(null);
  const [checkoutSuccess, setCheckoutSuccess] = useState<string | null>(null);
  const [stripeModal, setStripeModal] = useState<StripeModalState | null>(null);
  const [isQuotaModalOpen, setIsQuotaModalOpen] = useState(false);
  // Plan purchase rules (owner, 2026-10-14): upgrade warning, contact sales, cancel a request.
  const [confirmUpgrade, setConfirmUpgrade] = useState<Plan | null>(null);
  const [contactSales, setContactSales] = useState(false);
  const [cancellingId, setCancellingId] = useState<number | null>(null);

  const loadPlans = useCallback(async () => {
    setIsLoadingPlans(true);
    setLoadError(null);
    try {
      const data = await billingService.getPlans();
      setPlansData(data);
      setSelectedGateway((prev) => prev ?? data.available_gateways[0] ?? null);
    } catch (err) {
      setLoadError(extractMessage(err, 'Failed to load plans.'));
    } finally {
      setIsLoadingPlans(false);
    }
  }, []);

  const loadInvoices = useCallback(async (page: number) => {
    setIsLoadingInvoices(true);
    try {
      const data = await billingService.getInvoices(page);
      setInvoices(data);
    } catch {
      // Non-fatal — the plan/checkout section above is the primary content;
      // an empty invoice table with no error banner is an acceptable
      // degraded state here rather than blocking the whole page.
    } finally {
      setIsLoadingInvoices(false);
    }
  }, []);

  const { payOnline, payingId: payingInvoiceId, stripeCard: invoiceStripeCard } = useOnlineInvoicePayment({
    onPaid: () => {
      setCheckoutSuccess('Payment confirmed. The invoice is now paid.');
      void loadInvoices(invoicePage);
    },
    onError: setCheckoutError,
  });

  useEffect(() => {
    if (!account) {
      setIsLoadingPlans(false);
      setIsLoadingInvoices(false);
      return;
    }
    void loadPlans();
    void loadInvoices(invoicePage);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [account?.id]);

  useEffect(() => {
    if (account) void loadInvoices(invoicePage);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [invoicePage]);

  const applyPaymentResult = (invoiceUpdate: Invoice, subscriptionUpdate: unknown) => {
    setCheckoutSuccess(`Payment confirmed for invoice ${invoiceUpdate.invoice_number} — your plan has been updated.`);
    if (subscriptionUpdate && typeof subscriptionUpdate === 'object') {
      setSubscription(subscriptionUpdate as Subscription);
    }
    void loadInvoices(1);
    setInvoicePage(1);
    void loadPlans();
  };

  /** Withdraw an unpaid plan request so another plan can be chosen. */
  const handleCancelRequest = async (invoiceId: number) => {
    setCancellingId(invoiceId);
    setCheckoutError(null);
    try {
      const res = await billingService.cancelInvoice(invoiceId);
      setCheckoutSuccess(res.message);
      void loadInvoices(invoicePage);
      void loadPlans();
    } catch (err) {
      setCheckoutError(extractMessage(err, 'Could not cancel this request.'));
    } finally {
      setCancellingId(null);
    }
  };

  /** A plan's button: upgrade asks first (the running plan ends at payment), others go straight on. */
  const startPurchase = (plan: Plan) => {
    if (plan.purchase?.action === 'upgrade') {
      setConfirmUpgrade(plan);
      return;
    }
    void (gatewayReady ? handleUpgrade(plan) : handleManualRequest(plan));
  };

  const handleRazorpaySuccess = async (invoiceId: number, response: RazorpaySuccessResponse) => {
    try {
      const result = await billingService.verifyPayment({
        invoice_id: invoiceId,
        razorpay_order_id: response.razorpay_order_id,
        razorpay_payment_id: response.razorpay_payment_id,
        razorpay_signature: response.razorpay_signature,
      });
      applyPaymentResult(result.invoice, result.subscription);
    } catch (err) {
      setCheckoutError(extractMessage(err, 'Payment could not be verified. If money was deducted, it will still be reconciled automatically.'));
    }
  };

  const handleStripeSuccess = async (paymentIntentId: string) => {
    if (!stripeModal) return;
    try {
      const result = await billingService.verifyPayment({
        invoice_id: stripeModal.invoiceId,
        payment_intent_id: paymentIntentId,
      });
      setStripeModal(null);
      applyPaymentResult(result.invoice, result.subscription);
      void loadInvoices(invoicePage);
    } catch (err) {
      setCheckoutError(extractMessage(err, 'Payment could not be verified. If money was deducted, it will still be reconciled automatically.'));
      setStripeModal(null);
    }
  };

  /** No online gateway: ask for an invoice for this plan, paid by hand and recorded by a Super Admin or agent. */
  const handleManualRequest = async (plan: Plan) => {
    setCheckoutError(null);
    setCheckoutSuccess(null);
    setCheckoutPlanKey(plan.key);
    try {
      const res = await billingService.manualCheckout(plan.key);
      setCheckoutSuccess(res.message);
      void loadInvoices(invoicePage);
      void loadPlans();
    } catch (err) {
      setCheckoutError(extractMessage(err, 'Could not create the invoice for this plan. Please try again.'));
    } finally {
      setCheckoutPlanKey(null);
    }
  };

  const handleUpgrade = async (plan: Plan) => {
    if (!selectedGateway) return;
    setCheckoutError(null);
    setCheckoutSuccess(null);
    setCheckoutPlanKey(plan.key);

    try {
      const order: CreateOrderResponse = await billingService.createOrder({
        plan_key: plan.key,
        gateway: selectedGateway,
      });

      if (selectedGateway === 'phonepe') {
        // PhonePe (2026-10-20): its own payment page; it sends the browser back to /billing/phonepe-return.
        if (!order.redirect_url) {
          setCheckoutError('PhonePe did not return a payment page. Please try again.');
          return;
        }
        window.location.assign(order.redirect_url);
        return;
      }

      if (selectedGateway === 'razorpay') {
        const loaded = await loadRazorpayScript();
        if (!loaded || !window.Razorpay || !order.key_id) {
          setCheckoutError('Could not load the Razorpay checkout. Please check your connection and try again.');
          return;
        }
        const rzp = new window.Razorpay({
          key: order.key_id,
          amount: order.amount,
          currency: order.currency,
          name: 'WapHub',
          description: `${order.plan.label} plan`,
          order_id: order.order_id,
          handler: (response) => {
            void handleRazorpaySuccess(order.invoice_id, response);
          },
          modal: { ondismiss: () => setCheckoutPlanKey(null) },
          theme: { color: '#059669' },
        });
        rzp.open();
      } else {
        if (!order.client_secret || !order.key_id) {
          setCheckoutError('Stripe did not return the data needed to continue. Please try again.');
          return;
        }
        setStripeModal({
          invoiceId: order.invoice_id,
          clientSecret: order.client_secret,
          publishableKey: order.key_id,
          planLabel: order.plan.label,
          amountDisplay: `${order.currency} ${(order.amount / 100).toFixed(2)}`,
        });
      }
    } catch (err) {
      setCheckoutError(extractMessage(err, 'Could not start checkout for this plan. Please try again.'));
      void loadPlans();
    } finally {
      setCheckoutPlanKey(null);
    }
  };

  /**
   * Pay a pending invoice online (plan, WhatsApp number or module add-on). The shared hook does
   * the gateway steps; it is refused by the server until a gateway is configured.
   */
  const handlePayAddon = (invoice: Invoice) => {
    const gateway = selectedGateway ?? plansData?.available_gateways[0] ?? null;
    if (gateway !== 'razorpay' && gateway !== 'stripe' && gateway !== 'phonepe') return;
    setCheckoutError(null);
    void payOnline({ id: invoice.id, account_id: invoice.account_id, plan_key: invoice.plan_key, plan_label: invoice.plan_label }, gateway);
  };

  const handleDownload = async (invoice: Invoice) => {
    setDownloadingId(invoice.id);
    try {
      await billingService.downloadInvoicePdf(invoice.id, invoice.invoice_number);
    } catch (err) {
      setCheckoutError(extractMessage(err, 'Could not download this invoice.'));
    } finally {
      setDownloadingId(null);
    }
  };

  // Billing & Plans Module Overhaul — Super Admin Billing Overview.
  // Super Admin has no account of their own (user.account is always
  // null for that role), so this branch replaces the self-service
  // checkout/invoice UI below with the platform-wide Client Billing
  // Summary table instead — Super Admin manages a specific client's
  // subscription via Manage Clients, not via this self-service page.
  if (isSuperAdmin()) {
    return (
      <PageShell maxWidthClassName="max-w-full">
        <PageHeader title="Billing & Plans" subtitle="Platform-wide billing overview across every client." />
        <ClientBillingSummaryTable />
        <PendingInvoicesCard />
        <MessageWalletAdminCard />
        <CustomPlanRequestsCard />
      </PageShell>
    );
  }

  if (!account) {
    return (
      <div className="flex h-full items-center justify-center p-6">
        <div className="max-w-md rounded-xl border border-slate-200 bg-white p-6 text-center shadow-sm">
          <AlertTriangle className="mx-auto h-8 w-8 text-amber-500" />
          <p className="mt-3 text-sm font-medium text-slate-900">No tenant account to bill</p>
          <p className="mt-1 text-sm text-slate-500">
            Your user is not linked to any account. Contact your Super Admin.
          </p>
          <Link to="/" className="mt-4 inline-block text-sm font-medium text-emerald-700 hover:text-emerald-800">
            Back to dashboard
          </Link>
        </div>
      </div>
    );
  }

  const remaining =
    subscription?.total_allocated_messages != null
      ? Math.max(subscription.total_allocated_messages - subscription.used_messages, 0)
      : null;
  const quotaPercent =
    subscription?.total_allocated_messages != null && subscription.total_allocated_messages > 0
      ? Math.min(Math.round((subscription.used_messages / subscription.total_allocated_messages) * 100), 100)
      : null;
  // Per Message Wallet Breakdown, disclosed: rate_per_message is only
  // ever non-null for billing_model 'per_message' (Subscription's own
  // field contract), so isPerMessage alone is enough to gate every
  // derived value below without a redundant null check at each call site.
  const isPerMessage: boolean = subscription?.billing_model === ('per_message' satisfies BillingModel);
  const rate = isPerMessage && subscription?.rate_per_message != null ? Number(subscription.rate_per_message) : null;
  const amountSpent = rate !== null ? subscription!.used_messages * rate : null;
  // Amount-based, not message-count-based: Balance = price_paid - spent.
  // total_allocated_messages is floor(price_paid / rate) for send-gating
  // only; deriving Balance from that quota instead (remaining * rate)
  // loses the floor-rounding remainder from the rupee figure shown here.
  const amountRemaining =
    rate !== null && amountSpent !== null ? Math.max(Number(subscription!.price_paid) - amountSpent, 0) : null;

  return (
    <div className="p-6">
      <div className="w-full space-y-6">
        <div>
          <Link to="/" className="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-700">
            <ArrowLeft className="h-4 w-4" />
            Back to dashboard
          </Link>
          <h1 className="mt-2 text-xl font-semibold text-slate-900">Billing & Plans</h1>
          <p className="mt-1 text-sm text-slate-500">Manage your subscription, upgrade plans, and view invoices.</p>
        </div>

        {upgradeFrom !== null && (
          <div className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" role="status" data-testid="upgrade-notice">
            <p className="font-semibold">{account.on_trial ? 'This feature is not in your free trial.' : 'This feature is not in your plan.'}</p>
            <p className="mt-0.5">Pick a plan below to unlock it — Starter for WhatsApp, Education for schools and coaching, or Ads + CRM for Meta lead ads and a CRM.</p>
          </div>
        )}

        {/* Wallet Visibility for Agents, disclosed: this Agent's OWN plan
            (Current Plan Status + checkout below) is unchanged — this
            section is purely additive, showing the same wallet breakdown
            Super Admin sees, narrowed server-side to this Agent's own
            Sub-Clients. */}
        {isAgent && (
          <div className="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
            <h2 className="text-sm font-semibold text-slate-900">My Clients&rsquo; Billing</h2>
            <p className="mt-1 text-sm text-slate-500">Plan, usage and wallet balance for every client assigned to you.</p>
            <div className="mt-4">
              <ClientBillingSummaryTable />
            </div>
          </div>
        )}

        {loadError && (
          <DismissibleAlert className="flex items-center gap-2 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
            <XCircle className="h-4 w-4 flex-shrink-0" />
            {loadError}
          </DismissibleAlert>
        )}

        {/* Current plan status */}
        <div className="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
          <h2 className="flex items-center gap-2 text-sm font-semibold text-slate-900">
            <Package className="h-4 w-4 text-emerald-700" />
            Current Plan Status
          </h2>
          {subscription ? (
            <div className="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-4">
              <div>
                <p className="text-xs text-slate-500">Status</p>
                <div className="mt-1">
                  <StatusBadge status={subscription.status} />
                </div>
              </div>
              <div>
                <p className="text-xs text-slate-500">Engine</p>
                <p className="mt-1 text-sm font-medium text-slate-900 uppercase">{subscription.engine_type}</p>
              </div>
              <div>
                <p className="text-xs text-slate-500">Remaining credits</p>
                <p className="mt-1 text-sm font-medium text-slate-900">
                  {remaining !== null ? remaining.toLocaleString() : 'Unlimited'}
                </p>
              </div>
              <div>
                <p className="text-xs text-slate-500">Expires</p>
                <p className="mt-1 text-sm font-medium text-slate-900">{formatDate(subscription.expires_at)}</p>
              </div>
              {quotaPercent !== null && (
                <div className="col-span-2 sm:col-span-4">
                  <div className="flex items-center justify-between text-xs text-slate-500">
                    <span>
                      {subscription.used_messages.toLocaleString()} / {subscription.total_allocated_messages?.toLocaleString()} messages used
                    </span>
                    <span>{quotaPercent}%</span>
                  </div>
                  <div className="mt-1 h-2 w-full overflow-hidden rounded-full bg-slate-100">
                    <div
                      className={`h-2 rounded-full ${quotaPercent >= 90 ? 'bg-red-500' : quotaPercent >= 70 ? 'bg-amber-500' : 'bg-emerald-600'}`}
                      style={{ width: `${quotaPercent}%` }}
                    />
                  </div>
                  {isPerMessage && rate !== null && (
                    <div className="mt-2 grid grid-cols-1 gap-1 text-xs text-slate-500 sm:grid-cols-3">
                      <div>Used: {subscription.used_messages.toLocaleString()} msgs (₹{amountSpent!.toFixed(2)})</div>
                      {remaining !== null && (
                        <div>Remaining: {remaining.toLocaleString()} msgs (₹{amountRemaining!.toFixed(2)})</div>
                      )}
                      <div>Rate: ₹{rate.toFixed(2)}/msg</div>
                    </div>
                  )}
                </div>
              )}
              {/* Conditional Quota Top-Up Button — server-mirrored gate,
                  same as SubscriptionHealthCard on the dashboard:
                  flat_quota (message cap) and per_message (rupee wallet)
                  both qualify at 90%+ usage; 'unlimited' never does. */}
              {(subscription.billing_model === 'flat_quota' || subscription.billing_model === 'per_message') &&
                quotaPercent !== null &&
                quotaPercent >= 90 && (
                <div className="col-span-2 sm:col-span-4">
                  <button
                    onClick={() => setIsQuotaModalOpen(true)}
                    className="flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white shadow-sm hover:bg-emerald-700"
                  >
                    <Zap className="h-3.5 w-3.5" />
                    {isPerMessage ? 'Add Funds' : 'Request Extra Quota'}
                  </button>
                </div>
              )}
            </div>
          ) : (
            <p className="mt-3 text-sm text-slate-500">No active subscription yet — choose a plan below to get started.</p>
          )}
        </div>

        {checkoutSuccess && (
          <div className="flex items-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
            <CheckCircle2 className="h-4 w-4 flex-shrink-0" />
            {checkoutSuccess}
          </div>
        )}
        {checkoutError && (
          <DismissibleAlert className="flex items-center gap-2 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
            <XCircle className="h-4 w-4 flex-shrink-0" />
            {checkoutError}
          </DismissibleAlert>
        )}

        {plansData?.plan_usage && <PlanUsageCard usage={plansData.plan_usage} />}

        {/* Meta plans (2026-10-17): pay per message from the wallet. Renders nothing for other plans. */}
        <MessageWalletCard onRechargeCreated={() => setDueKey((k) => k + 1)} />

        {/* Plan purchase rules: one request at a time — pay it or cancel it. */}
        {plansData?.plan_status?.pending_invoice && (
          <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3" data-testid="pending-plan-request">
            <p className="text-sm text-amber-900">
              You requested the <strong>{plansData.plan_status.pending_invoice.plan_label}</strong> plan (invoice{' '}
              {plansData.plan_status.pending_invoice.invoice_number}, {formatMoney(plansData.plan_status.pending_invoice.total_amount)}). Pay it, or cancel the
              request to choose another plan.
            </p>
            <div className="flex gap-2">
              <button
                type="button"
                onClick={() => {
                  const p = plansData.plan_status!.pending_invoice!;
                  const gateway = selectedGateway ?? plansData.available_gateways[0] ?? null;
                  if (gateway !== 'razorpay' && gateway !== 'stripe' && gateway !== 'phonepe') return;
                  void payOnline({ id: p.id, account_id: account.id, plan_key: p.plan_key, plan_label: p.plan_label }, gateway);
                }}
                disabled={!gatewayReady || payingInvoiceId === plansData.plan_status.pending_invoice.id}
                title={gatewayReady ? 'Pay this invoice online.' : 'Online payment is not set up: pay by bank transfer, UPI or cash and your Super Admin or agent records it.'}
                className="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:bg-slate-300"
              >
                Pay invoice
              </button>
              <button
                type="button"
                onClick={() => void handleCancelRequest(plansData.plan_status!.pending_invoice!.id)}
                disabled={cancellingId === plansData.plan_status.pending_invoice.id}
                className="rounded-lg border border-red-200 bg-white px-3 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-50 disabled:opacity-60"
              >
                {cancellingId === plansData.plan_status.pending_invoice.id ? 'Cancelling…' : 'Cancel request'}
              </button>
            </div>
          </div>
        )}

        {/* Plans */}
        <div>
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div className="flex items-center gap-3">
              <h2 className="text-sm font-semibold text-slate-900">Plans</h2>
              {plansData && plansData.plans.length > 1 && (
                <button
                  type="button"
                  onClick={() => setShowCompare(true)}
                  className="inline-flex items-center gap-1.5 rounded-lg border border-emerald-600 bg-white px-3 py-1 text-xs font-semibold text-emerald-800 hover:bg-emerald-50"
                >
                  <Columns3 className="h-3.5 w-3.5" /> Compare plans
                </button>
              )}
            </div>
            {plansData && plansData.available_gateways.length > 1 && (
              <div className="flex items-center gap-2 text-sm">
                <span className="text-slate-500">Pay with:</span>
                {plansData.available_gateways.map((gw) => (
                  <button
                    key={gw}
                    onClick={() => setSelectedGateway(gw)}
                    className={`rounded-full border px-3 py-1 text-xs font-medium capitalize ${
                      selectedGateway === gw
                        ? 'border-emerald-600 bg-emerald-50 text-emerald-800'
                        : 'border-slate-300 text-slate-600 hover:bg-slate-50'
                    }`}
                  >
                    {gw === 'phonepe' ? 'PhonePe' : gw}
                  </button>
                ))}
              </div>
            )}
          </div>

          <p className="mt-2 text-xs text-slate-500">
            Your plan is the only thing you must buy. Extra WhatsApp numbers and groups are optional: skip them now and add them
            any time while your plan is active.
          </p>

          {plansData && !gatewayReady && (
            <div className="mt-3 flex items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
              <AlertTriangle className="h-4 w-4 flex-shrink-0" />
              Online payment is not set up yet. You can still request an invoice for a plan and pay it by bank transfer,
              UPI or cash. Your Super Admin or agent records the payment and starts the plan.
            </div>
          )}

          {isLoadingPlans ? (
            <div className="mt-4 flex items-center gap-2 text-sm text-slate-500">
              <Loader2 className="h-4 w-4 animate-spin" />
              Loading plans…
            </div>
          ) : (
            <>
            <div className="mt-6 grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-4">
              {plansData?.plans.map((plan) => {
                const current = Boolean(plansData?.plan_status?.running && plansData.plan_status.plan_key === plan.key);
                return (
                  <PlanCard
                    key={plan.key}
                    plan={withRates(plan)}
                    configured={planLines}
                    highlight={current}
                    badge={current ? 'Current plan' : undefined}
                    tag={plan.is_custom ? 'Your custom plan' : undefined}
                    testId={`billing-plan-${plan.key}`}
                    action={
                      <>
                        {plan.purchase && !plan.purchase.allowed ? (
                          <>
                            <button
                              type="button"
                              disabled
                              className="flex w-full cursor-not-allowed items-center justify-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-4 py-2 text-sm font-semibold text-slate-500"
                            >
                              {plan.purchase.action === 'renew_after_expiry'
                                ? 'Current plan'
                                : plan.purchase.action === 'pending'
                                  ? 'Request pending'
                                  : 'Available after your plan ends'}
                            </button>
                            {plan.purchase.message && <p className="mt-2 text-xs text-slate-500">{plan.purchase.message}</p>}
                          </>
                        ) : (
                          <button
                            onClick={() => startPurchase(plan)}
                            disabled={(gatewayReady && !selectedGateway) || checkoutPlanKey === plan.key}
                            className={
                              gatewayReady
                                ? 'flex w-full items-center justify-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700 disabled:opacity-60'
                                : 'flex w-full items-center justify-center gap-2 rounded-lg border border-emerald-600 bg-white px-4 py-2 text-sm font-semibold text-emerald-800 shadow-sm hover:bg-emerald-50 disabled:opacity-60'
                            }
                          >
                            {checkoutPlanKey === plan.key ? <Loader2 className="h-4 w-4 animate-spin" /> : <CreditCard className="h-4 w-4" />}
                            {plan.purchase?.action === 'upgrade'
                              ? // Moving to a plan without WhatsApp sending is a switch, not an upgrade (QA fixes, 2026-10-14).
                                plan.engine_type === 'none' && currentEngine !== 'none'
                                ? 'Switch to this plan'
                                : 'Upgrade'
                              : plan.purchase?.action === 'renew'
                                ? gatewayReady ? 'Renew plan' : 'Request renewal invoice'
                                : gatewayReady ? 'Buy plan' : 'Request invoice'}
                          </button>
                        )}
                      </>
                    }
                  />
                );
              })}
            </div>

            {/* Compare plans (2026-10-18): the same table as the website, in a modal. */}
            {showCompare && plansData && (
              <PlanCompareModal
                plans={plansData.plans.map(withRates)}
                highlightKey={plansData.plan_status?.running ? plansData.plan_status.plan_key : null}
                onClose={() => setShowCompare(false)}
              />
            )}
            </>
          )}
        </div>

        <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-5 shadow-sm" data-testid="contact-sales-card">
          <div>
            <p className="text-sm font-semibold text-slate-900">Need a custom plan?</p>
            <p className="text-sm text-slate-500">Our plans are monthly. For a yearly plan, more numbers or higher volumes, talk to our sales team.</p>
          </div>
          <button type="button" onClick={() => setContactSales(true)} className="rounded-lg border border-emerald-600 px-4 py-2 text-sm font-semibold text-emerald-800 hover:bg-emerald-50">
            Contact sales
          </button>
        </div>

        <AmountsDueCard key={dueKey} />

        {canRecordPayment && <PendingInvoicesCard />}

        {/* Invoice history */}
        <div className="rounded-xl border border-slate-200 bg-white shadow-sm">
          <div className="border-b border-slate-200 px-6 py-4">
            <h2 className="text-sm font-semibold text-slate-900">Invoice History</h2>
          </div>
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-200 text-sm">
              <thead className="bg-slate-50 text-left text-xs font-medium uppercase text-slate-500">
                <tr>
                  <th className="px-6 py-3">Invoice #</th>
                  <th className="px-6 py-3">Plan</th>
                  <th className="px-6 py-3">Total</th>
                  <th className="px-6 py-3">Gateway</th>
                  <th className="px-6 py-3">Status</th>
                  <th className="px-6 py-3">Paid At</th>
                  <th className="px-6 py-3 text-right">Action</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {isLoadingInvoices ? (
                  <TableSkeletonRows columns={7} />
                ) : invoices && invoices.data.length > 0 ? (
                  invoices.data.map((invoice) => (
                    <tr key={invoice.id}>
                      <td className="px-6 py-3 font-mono text-xs text-slate-700">{invoice.invoice_number}</td>
                      <td className="px-6 py-3 text-slate-700">{invoice.plan_label}</td>
                      <td className="px-6 py-3 text-slate-700">{formatMoney(invoice.total_amount, invoice.currency)}</td>
                      <td className="px-6 py-3 capitalize text-slate-700">{invoice.payment_gateway}</td>
                      <td className="px-6 py-3">
                        <StatusBadge status={invoice.status} />
                      </td>
                      <td className="px-6 py-3 text-slate-700">{formatDate(invoice.paid_at)}</td>
                      <td className="px-6 py-3 text-right">
                        {invoice.status === 'pending' ? (
                          <div className="flex justify-end gap-2">
                            <button
                              onClick={() => void handlePayAddon(invoice)}
                              disabled={!gatewayReady || payingInvoiceId === invoice.id}
                              title={
                                gatewayReady
                                  ? 'Pay this invoice online.'
                                  : 'Online payment is not available yet: no payment gateway has been configured.'
                              }
                              className="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:bg-slate-300"
                            >
                              {payingInvoiceId === invoice.id ? 'Starting…' : 'Pay Invoice'}
                            </button>
                            {!invoice.plan_key.startsWith('module_addon:') && invoice.plan_key !== 'whatsapp_addon' && (
                              <button
                                onClick={() => void handleCancelRequest(invoice.id)}
                                disabled={cancellingId === invoice.id}
                                className="rounded-lg border border-red-200 px-3 py-1.5 text-xs font-medium text-red-700 hover:bg-red-50 disabled:opacity-60"
                              >
                                {cancellingId === invoice.id ? 'Cancelling…' : 'Cancel'}
                              </button>
                            )}
                            {canRecordPayment && (
                              <button
                                onClick={() => setRecordingInvoice(invoice)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50"
                              >
                                Record payment
                              </button>
                            )}
                          </div>
                        ) : (
                          <button
                            onClick={() => void handleDownload(invoice)}
                            disabled={downloadingId === invoice.id}
                            title={
                              invoice.status === 'paid'
                                ? 'Download the invoice PDF.'
                                : 'Download the invoice PDF. Online payment is not available yet: no payment gateway is configured.'
                            }
                            className="inline-flex items-center gap-1 text-xs font-medium text-emerald-700 hover:text-emerald-800 disabled:opacity-60"
                          >
                            {downloadingId === invoice.id ? (
                              <Loader2 className="h-3 w-3 animate-spin" />
                            ) : (
                              <Download className="h-3 w-3" />
                            )}
                            {invoice.status === 'paid' ? 'View Bill' : 'View invoice'}
                          </button>
                        )}
                      </td>
                    </tr>
                  ))
                ) : (
                  <tr>
                    <td colSpan={7} className="px-6 py-6 text-center text-slate-400">
                      No invoices yet.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
          {recordingInvoice && (
            <RecordAddonPaymentModal
              invoiceId={recordingInvoice.id}
              accountId={recordingInvoice.account_id}
              invoiceNumber={recordingInvoice.invoice_number}
              totalAmount={Number(recordingInvoice.total_amount)}
              term={recordingInvoice.term ?? null}
              startLabel={recordingInvoice.plan_key.startsWith('module_addon:') || recordingInvoice.plan_key === 'whatsapp_addon' ? 'Term starts on' : 'Plan starts on'}
              submit={(body) => billingService.recordInvoicePayment(recordingInvoice.id, body)}
              onClose={() => setRecordingInvoice(null)}
              onRecorded={() => {
                setRecordingInvoice(null);
                void loadInvoices(invoicePage);
              }}
            />
          )}
          {invoices && invoices.last_page > 1 && (
            <div className="flex items-center justify-between border-t border-slate-200 px-6 py-3 text-sm text-slate-600">
              <span>
                Page {invoices.current_page} of {invoices.last_page}
              </span>
              <div className="flex gap-2">
                <button
                  onClick={() => setInvoicePage((p) => Math.max(1, p - 1))}
                  disabled={invoices.current_page <= 1}
                  className="rounded-lg border border-slate-300 px-3 py-1 disabled:opacity-50"
                >
                  Prev
                </button>
                <button
                  onClick={() => setInvoicePage((p) => Math.min(invoices.last_page, p + 1))}
                  disabled={invoices.current_page >= invoices.last_page}
                  className="rounded-lg border border-slate-300 px-3 py-1 disabled:opacity-50"
                >
                  Next
                </button>
              </div>
            </div>
          )}
        </div>

        <p className="flex items-center gap-1.5 text-xs text-slate-400">
          <ShieldCheck className="h-3.5 w-3.5" />
          Payments are processed directly by Razorpay/Stripe — card details never touch our servers.
        </p>
      </div>

      {invoiceStripeCard}

      {stripeModal && (
        <StripeCardModal
          publishableKey={stripeModal.publishableKey}
          clientSecret={stripeModal.clientSecret}
          planLabel={stripeModal.planLabel}
          amountDisplay={stripeModal.amountDisplay}
          onSuccess={(paymentIntentId) => void handleStripeSuccess(paymentIntentId)}
          onClose={() => setStripeModal(null)}
        />
      )}

      {confirmUpgrade && (
        <ConfirmModal
          title={`Upgrade to ${confirmUpgrade.label}?`}
          message={
            confirmUpgrade.purchase?.message ??
            'Upgrading ends your current plan as soon as this payment is made; the new plan starts then. To keep the current plan to its end, upgrade after it ends.'
          }
          confirmLabel="Upgrade now"
          onConfirm={() => {
            const plan = confirmUpgrade;
            setConfirmUpgrade(null);
            void (gatewayReady ? handleUpgrade(plan) : handleManualRequest(plan));
          }}
          onCancel={() => setConfirmUpgrade(null)}
        />
      )}
      {contactSales && (
        <ContactSalesModal
          defaults={{ name: user?.name, email: user?.email, company: account.company_name }}
          onClose={() => setContactSales(false)}
          onSent={(message) => {
            setContactSales(false);
            setCheckoutSuccess(message);
          }}
        />
      )}
      {isQuotaModalOpen && (
        <QuotaTopUpModal
          billingModel={subscription?.billing_model === 'per_message' ? 'per_message' : 'flat_quota'}
          onClose={() => setIsQuotaModalOpen(false)}
          onSubmitted={(message) => {
            setIsQuotaModalOpen(false);
            setCheckoutSuccess(message);
          }}
        />
      )}
    </div>
  );
}
