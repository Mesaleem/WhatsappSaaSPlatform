<?php

namespace App\Services\Payment;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * PhonePe Payment Gateway — Standard Checkout v2 (owner request 2026-10-20).
 *
 * 1. An O-Bearer token from PhonePe's identity endpoint (client_id + client_secret + client_version,
 *    client_credentials grant), cached until shortly before it expires.
 * 2. createOrder() → POST /checkout/v2/pay: PhonePe returns a `redirectUrl` (its hosted payment page).
 *    The browser goes there and PhonePe sends it back to WapHub's /billing/phonepe-return page.
 * 3. verifyPayment() → GET /checkout/v2/order/{merchantOrderId}/status: paid only when PhonePe itself
 *    says `COMPLETED` for the full amount — nothing the browser sends is trusted on its own.
 * 4. Webhooks carry `Authorization: SHA256("username:password")` of the username / password set in
 *    PhonePe's dashboard; checkout.order.completed credits the invoice, pg.refund.completed reverses.
 *
 * Our `order_id` (stored as the invoice's gateway_order_id) is the merchantOrderId we choose — the
 * id PhonePe's status API and webhooks are keyed by.
 */
class PhonePeGatewayDriver implements PaymentGatewayInterface
{
    private const LIVE_PG = 'https://api.phonepe.com/apis/pg';

    private const LIVE_TOKEN = 'https://api.phonepe.com/apis/identity-manager/v1/oauth/token';

    private const SANDBOX_PG = 'https://api-preprod.phonepe.com/apis/pg-sandbox';

    private const SANDBOX_TOKEN = 'https://api-preprod.phonepe.com/apis/pg-sandbox/v1/oauth/token';

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $clientVersion,
        private readonly bool $live,
    ) {
    }

    public function createOrder(int $amountInSmallestUnit, string $currency, string $receipt, array $notes = []): array
    {
        if (strtoupper($currency) !== 'INR') {
            return ['success' => false, 'error' => 'PhonePe accepts payments in INR only.'];
        }
        $token = $this->token();
        if ($token === null) {
            return ['success' => false, 'error' => 'PhonePe did not accept the Client ID / Secret / Version. Check them in Payment Gateway Settings.'];
        }

        // Unique per attempt (an invoice can be paid again after a failed try); PhonePe allows
        // letters, digits, _ and -, at most 63 characters.
        $merchantOrderId = substr(preg_replace('/[^A-Za-z0-9_-]/', '-', $receipt), 0, 50).'-'.strtoupper(Str::random(8));

        try {
            $response = Http::withHeaders(['Authorization' => 'O-Bearer '.$token])->timeout(20)->post($this->pg().'/checkout/v2/pay', [
                'merchantOrderId' => $merchantOrderId,
                'amount' => $amountInSmallestUnit,
                'expireAfter' => 1200,
                'metaInfo' => array_filter([
                    'udf1' => (string) ($notes['invoice_id'] ?? ''),
                    'udf2' => (string) ($notes['account_id'] ?? ''),
                    'udf3' => substr((string) ($notes['plan_key'] ?? ''), 0, 200),
                ]),
                'paymentFlow' => [
                    'type' => 'PG_CHECKOUT',
                    'message' => 'Payment for '.$receipt,
                    'merchantUrls' => ['redirectUrl' => $this->returnUrl($merchantOrderId, $notes)],
                ],
            ]);
        } catch (Throwable) {
            return ['success' => false, 'error' => 'PhonePe API is unreachable.'];
        }

        $redirect = (string) $response->json('redirectUrl', '');
        if ($response->failed() || $redirect === '') {
            return [
                'success' => false,
                'error' => (string) ($response->json('message') ?? 'PhonePe rejected the payment request.'),
                'raw' => $response->json(),
            ];
        }

        return [
            'success' => true,
            'order_id' => $merchantOrderId,
            'redirect_url' => $redirect,
            'raw' => $response->json(),
        ];
    }

    /**
     * Asks PhonePe for the order's state. Paid only when PhonePe says COMPLETED — and, when the
     * caller passes the expected amount, for that amount.
     *
     * @param  array<string, mixed>  $input  phonepe_order_id (our merchantOrderId), optional expected_amount (paise)
     */
    public function verifyPayment(array $input): bool
    {
        $status = $this->orderStatus((string) ($input['phonepe_order_id'] ?? ''));
        if ($status === null || ($status['state'] ?? null) !== 'COMPLETED') {
            return false;
        }
        if (isset($input['expected_amount']) && (int) ($status['amount'] ?? -1) !== (int) $input['expected_amount']) {
            return false;
        }

        return true;
    }

    /** @return array<string, mixed>|null PhonePe's order status body, or null when it could not be read. */
    public function orderStatus(string $merchantOrderId): ?array
    {
        if ($merchantOrderId === '' || ! preg_match('/^[A-Za-z0-9_-]{1,63}$/', $merchantOrderId)) {
            return null;
        }
        $token = $this->token();
        if ($token === null) {
            return null;
        }
        try {
            $response = Http::withHeaders(['Authorization' => 'O-Bearer '.$token])->timeout(15)
                ->get($this->pg()."/checkout/v2/order/{$merchantOrderId}/status", ['details' => 'false']);
        } catch (Throwable) {
            return null;
        }

        return $response->successful() ? (array) $response->json() : null;
    }

    /**
     * PhonePe's webhook header is SHA256("username:password") (hex). $webhookSecret is passed in as
     * "username:password" by PaymentWebhookController. An optional "SHA256 " prefix is tolerated.
     */
    public function verifyWebhookSignature(string $rawBody, string $signatureHeader, string $webhookSecret): bool
    {
        if ($webhookSecret === '' || ! str_contains($webhookSecret, ':') || $signatureHeader === '') {
            return false;
        }
        $given = strtolower(trim(preg_replace('/^sha256\s+/i', '', trim($signatureHeader))));

        return hash_equals(hash('sha256', $webhookSecret), $given);
    }

    public function parseWebhookEvent(array $payload): array
    {
        $event = (string) ($payload['event'] ?? $payload['type'] ?? '');
        $body = (array) ($payload['payload'] ?? []);

        if (in_array($event, ['pg.refund.completed', 'PG_REFUND_COMPLETED'], true)) {
            return [
                'order_id' => $body['originalMerchantOrderId'] ?? null,
                'payment_id' => null,
                'is_success' => false,
                'is_refund' => true,
                'reference' => $body['refundId'] ?? $body['merchantRefundId'] ?? null,
            ];
        }

        $completed = in_array($event, ['checkout.order.completed', 'CHECKOUT_ORDER_COMPLETED'], true) && ($body['state'] ?? null) === 'COMPLETED';
        $details = (array) ($body['paymentDetails'][0] ?? []);

        return [
            'order_id' => $body['merchantOrderId'] ?? null,
            'payment_id' => $details['transactionId'] ?? $body['orderId'] ?? null,
            'is_success' => $completed,
            'is_refund' => false,
            'reference' => null,
        ];
    }

    /** True when PhonePe hands out a token for these credentials — the Super Admin's "Test" check. */
    public function testCredentials(): bool
    {
        Cache::forget($this->tokenCacheKey());

        return $this->token() !== null;
    }

    // ------------------------------------------------------------------ internals

    private function token(): ?string
    {
        $cached = Cache::get($this->tokenCacheKey());
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        try {
            $response = Http::asForm()->timeout(15)->post($this->live ? self::LIVE_TOKEN : self::SANDBOX_TOKEN, [
                'client_id' => $this->clientId,
                'client_version' => $this->clientVersion,
                'client_secret' => $this->clientSecret,
                'grant_type' => 'client_credentials',
            ]);
        } catch (Throwable) {
            return null;
        }
        $token = (string) $response->json('access_token', '');
        if ($response->failed() || $token === '') {
            return null;
        }
        // expires_at is epoch seconds; keep a minute's margin (at least a minute, at most an hour).
        $expiresAt = (int) $response->json('expires_at', 0);
        $ttl = $expiresAt > 0 ? max(60, min(3600, $expiresAt - time() - 60)) : 600;
        Cache::put($this->tokenCacheKey(), $token, $ttl);

        return $token;
    }

    private function tokenCacheKey(): string
    {
        return 'phonepe_token:'.($this->live ? 'live' : 'test').':'.sha1($this->clientId.'|'.$this->clientVersion);
    }

    private function pg(): string
    {
        return $this->live ? self::LIVE_PG : self::SANDBOX_PG;
    }

    /** Where PhonePe sends the browser back: the SPA's PhonePe return page (it then verifies). */
    private function returnUrl(string $merchantOrderId, array $notes): string
    {
        $origin = (string) (config('services.frontend.url') ?: '');
        if ($origin === '') {
            $header = (string) request()->headers->get('origin', '');
            $origin = preg_match('#^https?://[^/\s]+$#', $header) ? $header : (string) config('app.url');
        }

        return rtrim($origin, '/').'/billing/phonepe-return?'.http_build_query(array_filter([
            'order' => $merchantOrderId,
            'invoice' => (string) ($notes['invoice_id'] ?? ''),
        ]));
    }
}
