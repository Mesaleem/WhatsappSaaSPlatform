<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenantAccount;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\InvoiceLineItem;
use App\Models\MessageWalletEntry;
use App\Services\Billing\InvoiceCreditService;
use App\Services\Billing\MessageWalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The message wallet of the Meta plans (2026-10-17): the client sees its balance, its free
 * service messages left this month, the rates and its history, and asks for a recharge (an
 * invoice, paid online or recorded by the Super Admin / agent like any invoice). The Super
 * Admin edits the rates and the free allowance, and can credit or debit a client by hand.
 */
class MessageWalletController extends Controller
{
    use ResolvesTenantAccount;

    public const MIN_RECHARGE = 100;

    public const MAX_RECHARGE = 500000;

    public function __construct(private readonly MessageWalletService $wallets)
    {
    }

    /** GET /api/billing/message-wallet */
    public function show(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client account first (pass ?account_id=).');
        $account->loadMissing('currentSubscription');
        $wallet = $this->wallets->walletFor($account);

        return response()->json([
            'applies' => MessageWalletService::appliesTo($account->currentSubscription),
            'balance' => $wallet->balance_milli / 1000,
            'free_service_left' => $this->wallets->freeServiceLeft($wallet),
            'free_service_per_month' => $this->wallets->freeServicePerMonth(),
            'rates' => array_map(fn (int $milli) => $milli / 1000, $this->wallets->rates()),
            'min_recharge' => self::MIN_RECHARGE,
            'entries' => MessageWalletEntry::query()->where('account_id', $account->id)->latest('id')->limit(50)->get()
                ->map(fn (MessageWalletEntry $e) => [
                    'id' => $e->id,
                    'type' => $e->type,
                    'amount' => $e->amount_milli / 1000,
                    'balance_after' => $e->balance_after_milli / 1000,
                    'category' => $e->category,
                    'note' => $e->note,
                    'created_at' => $e->created_at?->toIso8601String(),
                ]),
        ]);
    }

    /** POST /api/billing/message-wallet/recharge {amount} -- an invoice to pay on the Billing page. */
    public function recharge(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request, 'Select a client account first (pass ?account_id=).');
        $data = $request->validate(['amount' => ['required', 'numeric', 'min:'.self::MIN_RECHARGE, 'max:'.self::MAX_RECHARGE]]);
        $amount = round((float) $data['amount'], 2);

        if (! MessageWalletService::appliesTo($account->currentSubscription)) {
            return response()->json(['message' => 'Your plan does not use a message wallet.', 'error_code' => 'wallet_not_applicable'], 422);
        }

        // One open recharge at a time: a second click does not pile up invoices.
        $open = Invoice::query()->where('account_id', $account->id)->where('plan_key', InvoiceCreditService::MESSAGE_WALLET_KEY)->where('status', 'pending')->first();
        if ($open !== null) {
            return response()->json(['message' => 'A wallet recharge is already waiting for payment. Pay or cancel it first.', 'error_code' => 'recharge_pending', 'invoice_id' => $open->id], 409);
        }

        $invoice = Invoice::query()->create([
            'account_id' => $account->id,
            'invoice_number' => sprintf('INV-%d-%s-%s', $account->id, now()->format('Ymd'), strtoupper(bin2hex(random_bytes(3)))),
            'plan_key' => InvoiceCreditService::MESSAGE_WALLET_KEY,
            'plan_label' => 'Message wallet recharge',
            'amount' => $amount,
            'tax_amount' => 0,
            'total_amount' => $amount,
            'currency' => 'INR',
            'payment_gateway' => 'manual',
            'status' => 'pending',
        ]);
        InvoiceLineItem::query()->create([
            'invoice_id' => $invoice->id,
            'description' => 'Message wallet recharge',
            'quantity' => 1,
            'unit_amount' => $amount,
            'amount' => $amount,
        ]);

        return response()->json([
            'message' => 'Recharge invoice created. Pay it on the Billing page; the amount is added to your wallet once paid.',
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'amount' => $amount,
        ], 201);
    }

    /** GET /api/admin/message-wallet/settings (Super Admin) */
    public function settings(): JsonResponse
    {
        return response()->json([
            'rates' => array_map(fn (int $milli) => $milli / 1000, $this->wallets->rates()),
            'free_service_per_month' => $this->wallets->freeServicePerMonth(),
        ]);
    }

    /** PUT /api/admin/message-wallet/settings {rates: {marketing, utility, authentication, service}, free_service_per_month} */
    public function saveSettings(Request $request): JsonResponse
    {
        $rules = ['free_service_per_month' => ['required', 'integer', 'min:0', 'max:1000000']];
        foreach (MessageWalletService::CATEGORIES as $category) {
            $rules["rates.{$category}"] = ['required', 'numeric', 'min:0', 'max:1000'];
        }
        $data = $request->validate($rules);

        $this->wallets->saveSettings(
            array_map(fn ($rupees) => (int) round((float) $rupees * 1000), $data['rates']),
            (int) $data['free_service_per_month'],
        );

        return response()->json(['message' => 'Message rates saved. They apply to messages sent from now on.']);
    }

    /** POST /api/admin/message-wallet/accounts/{id}/adjust {amount, note} (Super Admin; negative takes money back) */
    public function adjust(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'not_in:0', 'min:-500000', 'max:500000'],
            'note' => ['required', 'string', 'max:255'],
        ]);
        $account = Account::query()->find($id);
        if ($account === null) {
            return response()->json(['message' => 'Account not found.', 'error_code' => 'not_found'], 404);
        }

        $entry = $this->wallets->credit($account, (int) round((float) $data['amount'] * 1000), MessageWalletEntry::TYPE_ADJUST, null, $data['note'], $request->user()->id);

        return response()->json(['message' => 'Wallet updated.', 'balance' => $entry->balance_after_milli / 1000]);
    }
}
