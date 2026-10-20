<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Services\Billing\ManualPaymentService;
use App\Services\Billing\PlanRepository;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\WhatsApp\WhatsAppNumberException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Plan payments that are not online: a client asks for a plan without a gateway (an invoice
 * waits for a manual payment), and a Super Admin or agent records the payment and chooses
 * the plan's start date. Online payment of an existing plan invoice is here too, so every
 * payment type has the same two ways in.
 */
class BillingPaymentController extends Controller
{
    use ResolvesTenantAccount;

    public function __construct(
        private readonly ManualPaymentService $payments,
        private readonly PlanRepository $plans,
    ) {
    }

    /** POST /api/billing/manual-checkout  body: { plan_key } — a pending invoice paid by hand. */
    public function manualCheckout(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client account first (pass ?account_id=).');
        $data = $request->validate(['plan_key' => ['required', 'string']]);

        $plan = $this->plans->findPurchasable($data['plan_key'], $account);
        if ($plan === null) {
            return response()->json(['message' => 'Unknown plan.', 'error_code' => 'unknown_plan'], 422);
        }

        // Plan purchase rules (owner, 2026-10-14) — the same policy as the online checkout:
        // one request at a time, the running plan is renewed only after it ends, a smaller
        // plan only after it ends, a bigger plan is an upgrade.
        $decision = app(\App\Services\Billing\PlanChangePolicy::class)->decide($account->loadMissing('currentSubscription'), $plan);
        if (! $decision['allowed']) {
            return response()->json([
                'message' => $decision['message'],
                'error_code' => $decision['action'] === 'pending' ? 'request_pending' : $decision['action'],
            ], 409);
        }

        // The same GST-inclusive figures the online checkout charges, from the database plan row.
        $planPrice = (float) $plan->price;
        $tax = round($planPrice * PaymentGatewayController::TAX_RATE, 2);
        $total = round($planPrice + $tax, 2);

        $invoice = new Invoice([
            'account_id' => $account->id,
            'invoice_number' => sprintf('INV-%d-%s-%s', $account->id, now()->format('Ymd'), strtoupper(bin2hex(random_bytes(3)))),
            'plan_key' => $plan->slug,
            'plan_label' => $plan->label,
            'amount' => $planPrice,
            'tax_amount' => $tax,
            'total_amount' => $total,
            'currency' => 'INR',
            'payment_gateway' => 'manual',
            'status' => 'pending',
        ]);
        $invoice->plan_change = \App\Services\Billing\PlanChangePolicy::invoiceChange($decision['action']);
        $invoice->capturePlanTerms($plan)->save();

        app(\App\Services\Billing\BillingRequestNotifier::class)->planRequested($account, $request->user(), $invoice, $decision['action']);

        return response()->json([
            'message' => 'Invoice created. Pay it by bank transfer, UPI or cash. Your Super Admin or agent will record the payment and start the plan.',
            'invoice' => $invoice->fresh(),
        ], 201);
    }

    /**
     * POST /api/billing/invoices/{id}/pay  body: { gateway } — online payment of a pending plan
     * invoice. Refused (422) until that gateway is configured; the same steps as checkout.
     */
    public function payInvoice(Request $request, int $id): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client account first (pass ?account_id=).');
        $data = $request->validate(['gateway' => ['required', Rule::in(PaymentGatewayFactory::SUPPORTED_GATEWAYS)]]);

        $invoice = Invoice::query()->where('account_id', $account->id)->whereKey($id)->first();
        // A quota top-up invoice is paid online the same way (QA fixes, 2026-10-14).
        if ($invoice === null || ! in_array($this->payments->kindOf($invoice), ['plan', 'quota_topup'], true)) {
            return response()->json(['message' => 'Invoice not found.', 'error_code' => 'not_found'], 404);
        }
        if ($invoice->status !== 'pending') {
            return response()->json(['message' => 'This invoice is already '.$invoice->status.'.', 'error_code' => 'invoice_not_pending'], 409);
        }

        try {
            $driver = PaymentGatewayFactory::make($data['gateway']);
        } catch (RuntimeException $e) {
            return response()->json(['message' => 'Online payment is not available yet: '.$e->getMessage(), 'error_code' => 'gateway_not_configured'], 422);
        }

        $amount = (int) round((float) $invoice->total_amount * 100);
        $result = $driver->createOrder($amount, 'INR', $invoice->invoice_number, [
            'invoice_id' => (string) $invoice->id,
            'account_id' => (string) $account->id,
            'plan_key' => $invoice->plan_key,
        ]);

        if (empty($result['success'])) {
            return response()->json(['message' => $result['error'] ?? 'Could not create the payment order.', 'error_code' => 'order_failed'], 502);
        }

        $invoice->forceFill([
            'payment_gateway' => $data['gateway'],
            'gateway_order_id' => $result['order_id'],
            'gateway_raw_response' => $result['raw'] ?? null,
        ])->save();

        $settings = PaymentGatewayFactory::settingsFor($data['gateway']);

        return response()->json([
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'gateway' => $data['gateway'],
            'order_id' => $result['order_id'],
            'client_secret' => $result['client_secret'] ?? null,
            // PhonePe (2026-10-20): its hosted payment page; the browser goes there.
            'redirect_url' => $result['redirect_url'] ?? null,
            'key_id' => $settings?->activeKeyId(),
            'amount' => $amount,
            'currency' => 'INR',
            'plan' => ['key' => $invoice->plan_key, 'label' => $invoice->plan_label],
        ], 201);
    }

    /**
     * POST /api/billing/invoices/{id}/cancel — withdraw a plan request that is not paid yet
     * (online or manual), so another plan can be requested. A paid invoice is never cancelled.
     */
    public function cancelInvoice(Request $request, int $id): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client account first (pass ?account_id=).');
        $invoice = Invoice::query()->where('account_id', $account->id)->whereKey($id)->first();
        if ($invoice !== null && $this->payments->kindOf($invoice) === 'quota_topup') {
            // QA fixes (2026-10-14): an approved top-up is paid, not withdrawn.
            return response()->json(['message' => 'An approved message top-up cannot be cancelled. Pay the invoice to receive the messages.', 'error_code' => 'topup_not_cancellable'], 409);
        }
        if ($invoice === null || $this->payments->kindOf($invoice) !== 'plan') {
            return response()->json(['message' => 'Invoice not found.', 'error_code' => 'not_found'], 404);
        }
        if ($invoice->status !== 'pending') {
            return response()->json(['message' => 'Only an unpaid request can be cancelled. This invoice is '.$invoice->status.'.', 'error_code' => 'invoice_not_pending'], 409);
        }

        $invoice->forceFill(['status' => 'cancelled'])->save();

        return response()->json(['message' => 'Plan request cancelled.', 'invoice' => $invoice->fresh()]);
    }

    /** GET /api/admin/billing/pending-invoices — the pending invoices the caller may act on. */
    public function pending(Request $request): JsonResponse
    {
        try {
            $rows = $this->payments->pendingFor($request->user());
        } catch (WhatsAppNumberException $e) {
            return response()->json(['message' => $e->getMessage(), 'error_code' => $e->errorCode], $e->status);
        }

        return response()->json(['data' => $rows, 'gateways' => $this->payments->readyGateways()]);
    }

    /**
     * POST /api/admin/billing/invoices/{id}/record-payment — a manual payment for any invoice
     * (plan, WhatsApp number or module add-on). Same details and rules for all of them.
     */
    public function recordPayment(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            'method' => ['required', 'string', 'in:'.implode(',', \App\Models\ManualPayment::METHODS)],
            'transaction_id' => ['required', 'string', 'max:120'],
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'term_starts_on' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $invoice = Invoice::query()->whereKey($id)->first();
        if ($invoice === null) {
            return response()->json(['message' => 'Invoice not found.', 'error_code' => 'not_found'], 404);
        }

        try {
            $this->payments->record($invoice, $request->user(), $data);
        } catch (WhatsAppNumberException $e) {
            return response()->json(['message' => $e->getMessage(), 'error_code' => $e->errorCode], $e->status);
        }

        return response()->json([
            'message' => 'Payment recorded. The plan or add-on is active from the chosen start date.',
            'invoice' => $invoice->fresh(),
        ]);
    }
}
