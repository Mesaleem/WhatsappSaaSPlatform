<?php

namespace App\Services\Billing;

use App\Models\Account;
use App\Models\MessageDispatchLog;
use App\Models\MessageTemplate;
use App\Models\MessageWallet;
use App\Models\MessageWalletEntry;
use App\Models\PlatformSetting;
use App\Models\Subscription;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * The message wallet of the Meta plans (billing_model 'wallet', owner decision 2026-10-17).
 *
 * WapHub pays Meta; the client pays WapHub per sent message from a prepaid balance, by
 * category. Template messages take their template's category (MARKETING / UTILITY /
 * AUTHENTICATION); everything else (inbox replies, chatbot, journeys, direct and CRM messages)
 * is a SERVICE message. The first N service messages of each calendar month (India time) are
 * free. Incoming messages are never charged.
 *
 * Gate before a send: covers() -- the wallet must pay for the message (a free service message
 * always passes). Charge after a SUCCESSFUL send only: chargeLog(), from MessageDispatchLog, so a
 * failed message is never charged and no refund is ever needed. Each sent message is counted
 * once: the log row is stamped inside the wallet lock, and the ledger has one row per log.
 * Concurrent sends that all passed the gate can take the balance slightly below zero; the
 * next gate then refuses until a recharge.
 *
 * Money is whole milli-rupees (₹0.001) everywhere.
 */
class MessageWalletService
{
    public const CATEGORIES = ['marketing', 'utility', 'authentication', 'service'];

    /** Defaults (AiSensy's India rates, 2026-10-01): milli-rupees per message. */
    public const DEFAULT_RATES = ['marketing' => 1090, 'utility' => 145, 'authentication' => 145, 'service' => 145];

    public const DEFAULT_FREE_SERVICE = 1000;

    /** Below this balance (milli-rupees, ₹100) the client is told its wallet is running low. */
    public const LOW_BALANCE_MILLI = 100000;

    private const SETTING_RATE = 'message_wallet_rate_';

    private const SETTING_FREE = 'message_wallet_free_service_per_month';

    /**
     * account id => does it pay from the wallet? For this request or queue job only: the service is
     * a scoped singleton (AppServiceProvider), so a journey that sends 20 messages looks the plan
     * up once, and the next request or job starts fresh.
     *
     * @var array<int, bool>
     */
    private array $usesWallet = [];

    /** True when $subscription pays for messages from the wallet. */
    public static function appliesTo(?Subscription $subscription): bool
    {
        return $subscription !== null && $subscription->billing_model === 'wallet';
    }

    /** The billing category for a template category (null = not a template = service). */
    public static function categoryFor(?string $templateCategory): string
    {
        return match (strtoupper((string) $templateCategory)) {
            'MARKETING' => 'marketing',
            'UTILITY' => 'utility',
            'AUTHENTICATION' => 'authentication',
            default => 'service',
        };
    }

    /** @return array<string, int> category => milli-rupees per message */
    public function rates(): array
    {
        $rates = [];
        foreach (self::CATEGORIES as $category) {
            $saved = PlatformSetting::get(self::SETTING_RATE.$category);
            $rates[$category] = $saved !== null ? (int) $saved : self::DEFAULT_RATES[$category];
        }

        return $rates;
    }

    public function freeServicePerMonth(): int
    {
        $saved = PlatformSetting::get(self::SETTING_FREE);

        return $saved !== null ? (int) $saved : self::DEFAULT_FREE_SERVICE;
    }

    /** @param array<string, int> $rates milli-rupees */
    public function saveSettings(array $rates, int $freeServicePerMonth): void
    {
        foreach (self::CATEGORIES as $category) {
            if (! isset($rates[$category]) || $rates[$category] < 0) {
                throw new InvalidArgumentException("A rate for {$category} is required.");
            }
            PlatformSetting::put(self::SETTING_RATE.$category, (string) (int) $rates[$category]);
        }
        PlatformSetting::put(self::SETTING_FREE, (string) max(0, $freeServicePerMonth));
    }

    public function walletFor(Account|int $account): MessageWallet
    {
        $id = $account instanceof Account ? $account->id : $account;

        return MessageWallet::query()->firstOrCreate(['account_id' => $id]);
    }

    /** Free service messages left this month (the month rolls over lazily). */
    public function freeServiceLeft(MessageWallet $wallet): int
    {
        $used = $wallet->free_month === $this->month() ? (int) $wallet->free_service_used : 0;

        return max(0, $this->freeServicePerMonth() - $used);
    }

    /**
     * Can the wallet pay for $count messages of $category right now? Service messages use the
     * free allowance first. Not a reservation -- the charge happens after the send.
     */
    public function covers(Account|int $account, int $count, string $category): bool
    {
        $category = in_array($category, self::CATEGORIES, true) ? $category : 'service';
        $wallet = $this->walletFor($account);

        $paid = $count;
        if ($category === 'service') {
            $paid = max(0, $count - $this->freeServiceLeft($wallet));
        }

        return $paid === 0 || (int) $wallet->balance_milli >= $paid * $this->rates()[$category];
    }

    /**
     * Counts one SENT message against the wallet: free (service, within the allowance) or charged
     * at its category's rate. Never refuses -- the message is already on WhatsApp. Idempotent per
     * log row. A no-op for a subscription that is not on the wallet.
     */
    public function chargeLog(MessageDispatchLog $log, ?string $category = null): void
    {
        if ($log->status !== 'sent' || $log->wallet_charged_at !== null) {
            return;
        }

        if (! $this->accountUsesWallet((int) $log->account_id)) {
            return;
        }

        $category = $category ?? $this->categoryOfLog($log);
        // What changed, for the alerts sent once the charge is committed.
        $outcome = ['free_used_up' => false, 'before' => null, 'after' => null];

        try {
            DB::transaction(function () use ($log, $category, &$outcome): void {
                $this->walletFor($log->account_id); // the row exists before it is locked
                $wallet = MessageWallet::query()->where('account_id', $log->account_id)->lockForUpdate()->firstOrFail();

                // Claim the log row first: only one caller ever counts it.
                $claimed = MessageDispatchLog::query()->whereKey($log->id)->whereNull('wallet_charged_at')
                    ->update(['wallet_charged_at' => now(), 'wallet_category' => $category]);
                if ($claimed !== 1) {
                    return;
                }

                $month = $this->month();
                if ($wallet->free_month !== $month) {
                    $wallet->free_month = $month;
                    $wallet->free_service_used = 0;
                }

                if ($category === 'service' && $wallet->free_service_used < $this->freeServicePerMonth()) {
                    $wallet->free_service_used++;
                    $wallet->save();
                    $outcome['free_used_up'] = $wallet->free_service_used >= $this->freeServicePerMonth();
                    MessageDispatchLog::query()->whereKey($log->id)->update(['wallet_charge_milli' => 0]);

                    return;
                }

                $rate = $this->rates()[$category];
                $outcome['before'] = (int) $wallet->balance_milli;
                $wallet->balance_milli = (int) $wallet->balance_milli - $rate;
                $outcome['after'] = (int) $wallet->balance_milli;
                $wallet->save();
                MessageDispatchLog::query()->whereKey($log->id)->update(['wallet_charge_milli' => $rate]);

                MessageWalletEntry::query()->create([
                    'account_id' => $log->account_id,
                    'type' => MessageWalletEntry::TYPE_CHARGE,
                    'amount_milli' => -$rate,
                    'balance_after_milli' => (int) $wallet->balance_milli,
                    'category' => $category,
                    'dispatch_log_id' => $log->id,
                ]);
            });
        } catch (\Throwable $e) {
            // Billing must never break sending: logged for the Super Admin to reconcile.
            Log::error('MessageWalletService: message not charged.', ['dispatch_log_id' => $log->id, 'error' => $e->getMessage()]);

            return;
        }

        $this->alert((int) $log->account_id, $outcome);
    }

    /**
     * 2026-10-18 (owner request): the client is told when its free service messages of the month
     * are used up, when the wallet runs low, and when it cannot pay for another message (sending
     * stops until a recharge). Each at most once in its window (AccountAlerts dedupes).
     *
     * @param  array{free_used_up: bool, before: ?int, after: ?int}  $outcome
     */
    private function alert(int $accountId, array $outcome): void
    {
        $after = $outcome['after'];
        $crossedLow = $after !== null && $after < self::LOW_BALANCE_MILLI && ($outcome['before'] ?? PHP_INT_MAX) >= self::LOW_BALANCE_MILLI;
        $empty = $after !== null && $after < $this->rates()['service'];
        if (! $outcome['free_used_up'] && ! $crossedLow && ! $empty) {
            return; // nothing to say: no extra query on an ordinary send
        }

        $account = Account::query()->find($accountId);
        if ($account === null) {
            return;
        }
        $alerts = app(\App\Services\Notifications\AccountAlerts::class);
        $rates = $this->rates();
        $rupees = fn (int $milli) => '₹'.number_format($milli / 1000, 2);

        if ($outcome['free_used_up']) {
            $alerts->notify(
                $account,
                'wallet-free-used-'.$this->month(),
                'Free service messages used up',
                'You have used all '.number_format($this->freeServicePerMonth()).' free service messages for this month. From now on each service message costs '
                    .rtrim(rtrim(number_format($rates['service'] / 1000, 3), '0'), '.').' rupees from your message wallet. Recharge your wallet on the Billing page, or sending stops when it is empty.',
                'billing',
                '/billing',
                'Recharge wallet',
                24 * 31,
            );
        }

        $after = $outcome['after'];
        if ($after === null) {
            return;
        }

        if ($after < $rates['service']) {
            $alerts->notify(
                $account,
                'wallet-empty',
                'Message wallet is empty',
                'Your message wallet balance is '.$rupees($after).', so WhatsApp messages can no longer be sent (only free service messages, while they last). Recharge your wallet on the Billing page to continue.',
                'billing',
                '/billing',
                'Recharge wallet',
                24,
            );
        } elseif ($after < self::LOW_BALANCE_MILLI && ($outcome['before'] ?? PHP_INT_MAX) >= self::LOW_BALANCE_MILLI) {
            $alerts->notify(
                $account,
                'wallet-low',
                'Message wallet is running low',
                'Your message wallet balance is '.$rupees($after).'. Recharge it on the Billing page so your messages keep going out.',
                'billing',
                '/billing',
                'Recharge wallet',
                24,
            );
        }
    }

    /**
     * Adds money: a paid recharge invoice (idempotent per invoice) or a Super Admin adjustment
     * (negative to take money back). Returns the entry, or null if this invoice was already credited.
     */
    public function credit(Account|int $account, int $amountMilli, string $type, ?int $invoiceId = null, ?string $note = null, ?int $userId = null): ?MessageWalletEntry
    {
        if (! in_array($type, [MessageWalletEntry::TYPE_RECHARGE, MessageWalletEntry::TYPE_ADJUST], true)) {
            throw new InvalidArgumentException('Unknown wallet entry type.');
        }
        $accountId = $account instanceof Account ? $account->id : $account;

        try {
            return DB::transaction(function () use ($accountId, $amountMilli, $type, $invoiceId, $note, $userId): ?MessageWalletEntry {
                $this->walletFor($accountId);
                $wallet = MessageWallet::query()->where('account_id', $accountId)->lockForUpdate()->firstOrFail();

                if ($invoiceId !== null && MessageWalletEntry::query()->where('invoice_id', $invoiceId)->exists()) {
                    return null;
                }

                $wallet->balance_milli = (int) $wallet->balance_milli + $amountMilli;
                $wallet->save();

                return MessageWalletEntry::query()->create([
                    'account_id' => $accountId,
                    'type' => $type,
                    'amount_milli' => $amountMilli,
                    'balance_after_milli' => (int) $wallet->balance_milli,
                    'invoice_id' => $invoiceId,
                    'note' => $note,
                    'created_by_user_id' => $userId,
                ]);
            });
        } catch (QueryException $e) {
            // A concurrent credit of the same invoice lost the unique index: already credited.
            if ($invoiceId !== null && MessageWalletEntry::query()->where('invoice_id', $invoiceId)->exists()) {
                return null;
            }
            throw $e;
        }
    }

    private function accountUsesWallet(int $accountId): bool
    {
        if (! array_key_exists($accountId, $this->usesWallet)) {
            $account = Account::query()->with('currentSubscription')->find($accountId);
            $this->usesWallet[$accountId] = $account !== null && self::appliesTo($account->currentSubscription);
        }

        return $this->usesWallet[$accountId];
    }

    /** A template send's category from its template; anything else is a service message. */
    private function categoryOfLog(MessageDispatchLog $log): string
    {
        if ($log->wallet_category !== null) {
            return $log->wallet_category;
        }

        if ($log->reference_type === 'template' && $log->reference_id !== null) {
            return self::categoryFor(MessageTemplate::query()->whereKey($log->reference_id)->value('category'));
        }

        return 'service';
    }

    private function month(): string
    {
        return now('Asia/Kolkata')->format('Y-m');
    }
}
