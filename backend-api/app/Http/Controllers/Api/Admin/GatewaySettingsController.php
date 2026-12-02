<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\PaymentGatewaySetting;
use App\Services\Payment\PaymentGatewayFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Module 8, requirement 1 — "Zero-Code Admin UI" for the PLATFORM's own
 * Razorpay/Stripe merchant credentials (used to collect payments FROM
 * tenants), not any per-tenant gateway account. Super-Admin-only
 * (permission:manage-billing-settings) — this is platform configuration,
 * not a tenant-scoped resource, so it deliberately does NOT resolve an
 * account like every other controller since Module 5 does.
 */
class GatewaySettingsController extends Controller
{
    /** GET /api/admin/billing/gateway-settings */
    public function index(): JsonResponse
    {
        $settings = collect(PaymentGatewayFactory::SUPPORTED_GATEWAYS)
            ->map(fn (string $gateway) => $this->present(
                PaymentGatewaySetting::firstOrNew(['gateway' => $gateway])
            ))
            ->values();

        return response()->json(['data' => $settings]);
    }

    /** POST /api/admin/billing/gateway-settings/{gateway} — partial update; omitted secret fields are left untouched. */
    public function update(Request $request, string $gateway): JsonResponse
    {
        abort_unless(in_array($gateway, PaymentGatewayFactory::SUPPORTED_GATEWAYS, true), 404, 'Unknown gateway.');

        $data = $request->validate([
            'mode' => ['sometimes', Rule::in(['test', 'live'])],
            'is_enabled' => ['sometimes', 'boolean'],
            'test_key_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'test_key_secret' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'test_webhook_secret' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'live_key_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'live_key_secret' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'live_webhook_secret' => ['sometimes', 'nullable', 'string', 'max:1000'],
            // PhonePe only (2026-10-20).
            'test_client_version' => ['sometimes', 'nullable', 'string', 'max:20'],
            'test_webhook_username' => ['sometimes', 'nullable', 'string', 'max:120'],
            'live_client_version' => ['sometimes', 'nullable', 'string', 'max:20'],
            'live_webhook_username' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        $settings = PaymentGatewaySetting::firstOrNew(['gateway' => $gateway]);
        $settings->fill($data);
        // 2026-12-02 red-team: a gateway switched on without the keys of its mode took clients to a checkout that
        // could only fail. Turning it on (or keeping it on) needs the key id and secret of the chosen mode.
        if ($settings->is_enabled) {
            $mode = $settings->mode ?: 'test';
            $missing = array_values(array_filter(["{$mode}_key_id", "{$mode}_key_secret"], fn ($f) => blank($settings->{$f})));
            if ($missing !== []) {
                throw \Illuminate\Validation\ValidationException::withMessages(array_fill_keys($missing, ["Enter the {$mode} key id and secret before turning ".ucfirst($gateway).' on.']));
            }
        }
        $settings->save();

        return response()->json([
            'message' => ucfirst($gateway).' settings saved.',
            'data' => $this->present($settings),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(PaymentGatewaySetting $settings): array
    {
        return [
            'gateway' => $settings->gateway,
            'mode' => $settings->mode ?? 'test',
            'is_enabled' => (bool) $settings->is_enabled,
            'is_fully_configured' => $settings->exists ? $settings->isFullyConfigured() : false,
            'test_key_id' => $settings->test_key_id,
            'test_key_secret_set' => (bool) $settings->test_key_secret,
            'test_webhook_secret_set' => (bool) $settings->test_webhook_secret,
            'live_key_id' => $settings->live_key_id,
            'live_key_secret_set' => (bool) $settings->live_key_secret,
            'live_webhook_secret_set' => (bool) $settings->live_webhook_secret,
            'test_client_version' => $settings->test_client_version,
            'test_webhook_username' => $settings->test_webhook_username,
            'live_client_version' => $settings->live_client_version,
            'live_webhook_username' => $settings->live_webhook_username,
            'webhook_url' => url('/api/webhooks/'.$settings->gateway),
        ];
    }

    /**
     * POST /api/admin/billing/gateway-settings/phonepe/test — does PhonePe hand out a token for the
     * saved credentials of the active mode? Nothing is charged.
     */
    public function testPhonePe(): JsonResponse
    {
        $settings = PaymentGatewaySetting::firstWhere('gateway', 'phonepe');
        if (! $settings || ! $settings->isFullyConfigured()) {
            return response()->json(['ok' => false, 'message' => 'Save the Client ID, Client Secret and Client Version for the selected mode first.'], 422);
        }
        $driver = new \App\Services\Payment\PhonePeGatewayDriver($settings->activeKeyId(), $settings->activeKeySecret(), (string) $settings->activeClientVersion(), $settings->isLiveMode());

        return $driver->testCredentials()
            ? response()->json(['ok' => true, 'message' => 'PhonePe accepted these credentials ('.($settings->isLiveMode() ? 'live' : 'test / sandbox').' mode).'])
            : response()->json(['ok' => false, 'message' => 'PhonePe did not accept these credentials. Check the Client ID, Secret, Version and the mode (test = sandbox).'], 422);
    }
}
