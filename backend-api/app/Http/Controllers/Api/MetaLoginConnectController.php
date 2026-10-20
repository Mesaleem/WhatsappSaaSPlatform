<?php

namespace App\Http\Controllers\Api;

use App\Models\WhatsAppSession;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Connect with Facebook" without Embedded Signup (2026-10-20, owner request).
 *
 * Meta's Embedded Signup onboards a client's number only once the platform is an approved Tech
 * Provider; until then Meta stops it ("… can't onboard customers"). This mode is a plain Facebook
 * login with the WhatsApp permissions (MetaConfigController::LOGIN_SCOPES): the client logs in,
 * WapHub lists the WhatsApp Business accounts and numbers it shared, the client picks one and WapHub
 * saves the number, the account and a long-lived token — no IDs typed by anyone.
 *
 * While the permissions are at Meta's standard access it works for people with a role on the Meta
 * app (Admin / Developer / Tester); with Advanced Access (App Review) for everyone. The number must
 * already be on the Cloud API in the client's WhatsApp Business account (WhatsApp Manager) — this
 * flow does not create or register numbers.
 *
 *   POST /whatsapp/meta-config/oauth/login/accounts  {access_token}   → {nonce, accounts[]}
 *   POST /whatsapp/meta-config/oauth/login/connect   {nonce, waba_id, phone_number_id}
 *
 * The user's token never goes back to the browser: it is exchanged for a long-lived one here and
 * kept (encrypted) in the cache for 15 minutes under a nonce bound to this account.
 */
class MetaLoginConnectController extends MetaConfigController
{
    private const NONCE_TTL = 900;

    public function accounts(Request $request): JsonResponse
    {
        $account = $this->account($request);
        if ($refusal = $this->refuseUnlessMetaPlan($account)) {
            return $refusal;
        }
        $app = self::loginApp($account->whatsAppSession);
        if ($app === null) {
            return response()->json(['message' => 'Connecting with Facebook is not set up yet. Ask the platform administrator.', 'error_code' => 'META_APP_NOT_CONFIGURED'], 422);
        }
        $data = $request->validate(['access_token' => ['required', 'string', 'max:2048']]);

        $token = $this->longLived($app, $data['access_token']);
        if ($token === null) {
            return response()->json(['message' => 'Facebook did not accept the sign-in. Please try again.'], 422);
        }

        $wabaIds = $this->sharedWabaIds($app, $token);
        if ($wabaIds === []) {
            return response()->json([
                'message' => 'No WhatsApp Business account was shared. Connect again and, when Facebook asks, allow access to your WhatsApp Business account.',
                'error_code' => 'META_NO_WABA_SHARED',
            ], 422);
        }

        $accounts = [];
        foreach (array_slice($wabaIds, 0, 20) as $wabaId) {
            $numbers = $this->graph($token, "{$wabaId}/phone_numbers", ['fields' => 'id,display_phone_number,verified_name,quality_rating']);
            $info = $this->graph($token, (string) $wabaId, ['fields' => 'id,name']);
            $accounts[] = [
                'waba_id' => (string) $wabaId,
                'name' => (string) ($info['name'] ?? $wabaId),
                'numbers' => array_values(array_map(fn ($n) => [
                    'phone_number_id' => (string) ($n['id'] ?? ''),
                    'display_phone_number' => (string) ($n['display_phone_number'] ?? ''),
                    'verified_name' => (string) ($n['verified_name'] ?? ''),
                ], (array) ($numbers['data'] ?? []))),
            ];
        }

        $nonce = Str::random(40);
        Cache::put("meta_login_connect:{$nonce}", [
            'account_id' => $account->id,
            'token' => Crypt::encryptString($token),
            'waba_ids' => array_map('strval', $wabaIds),
        ], self::NONCE_TTL);

        return response()->json(['nonce' => $nonce, 'accounts' => $accounts]);
    }

    public function connect(Request $request): JsonResponse
    {
        $account = $this->account($request);
        if ($refusal = $this->refuseUnlessMetaPlan($account)) {
            return $refusal;
        }
        $data = $request->validate([
            'nonce' => ['required', 'string', 'size:40'],
            'waba_id' => ['required', 'string', 'regex:/^[0-9]+$/'],
            'phone_number_id' => ['required', 'string', 'regex:/^[0-9]+$/'],
        ]);

        $pending = Cache::get("meta_login_connect:{$data['nonce']}");
        if (! is_array($pending) || (int) $pending['account_id'] !== (int) $account->id) {
            return response()->json(['message' => 'This sign-in has expired. Click Connect with Facebook again.', 'error_code' => 'META_LOGIN_EXPIRED'], 422);
        }
        if (! in_array($data['waba_id'], $pending['waba_ids'], true)) {
            return response()->json(['message' => 'Choose one of the WhatsApp Business accounts you shared.'], 422);
        }
        $token = Crypt::decryptString($pending['token']);

        // The number must belong to the chosen WhatsApp Business account.
        $numbers = $this->graph($token, "{$data['waba_id']}/phone_numbers", ['fields' => 'id']);
        $ids = array_map(fn ($n) => (string) ($n['id'] ?? ''), (array) ($numbers['data'] ?? []));
        if (! in_array($data['phone_number_id'], $ids, true)) {
            return response()->json(['message' => 'This number is not in the chosen WhatsApp Business account.'], 422);
        }

        if (WhatsAppSession::query()->where('meta_phone_number_id', $data['phone_number_id'])->where('account_id', '!=', $account->id)->exists()) {
            return response()->json([
                'message' => 'This WhatsApp phone number is already connected to another account on this platform. Disconnect it there first, or use a different phone number.',
                'error_code' => 'META_NUMBER_ALREADY_CONNECTED',
            ], 409);
        }

        $verified = $this->verifyWithMeta($data['phone_number_id'], $token);
        if (! $verified['success']) {
            return response()->json(['message' => 'Meta did not accept this number with your sign-in. Nothing was saved.', 'error' => $verified['error'] ?? null], 422);
        }

        // Inbound messages and delivery ticks for this account come to WapHub's webhook.
        $subscribed = $this->subscribeWebhook($data['waba_id'], $token);
        if (! $subscribed['success']) {
            return response()->json(['message' => 'Signed in, but Meta did not let WapHub receive this account\'s messages. Nothing was saved — try again.', 'error' => $subscribed['error'] ?? null], 422);
        }

        $session = WhatsAppSession::firstOrNew(['account_id' => $account->id]);
        $session->meta_phone_number_id = $data['phone_number_id'];
        $session->meta_waba_id = $data['waba_id'];
        $session->meta_access_token = $token; // encrypted cast on write
        $session->meta_webhook_verify_token ??= Str::random(40);
        $session->status = 'connected';
        $session->last_connected_at = now();
        try {
            $session->save();
        } catch (QueryException $e) {
            if ($e->getCode() !== '23000') {
                throw $e;
            }

            return response()->json(['message' => 'This WhatsApp phone number is already connected to another account on this platform.', 'error_code' => 'META_NUMBER_ALREADY_CONNECTED'], 409);
        }
        Cache::forget("meta_login_connect:{$data['nonce']}");
        app(\App\Services\WhatsApp\MetaNumberSync::class)->connected($account);

        return response()->json([
            'message' => 'WhatsApp connected'.(! empty($verified['verified_name']) ? ' as "'.$verified['verified_name'].'"' : '').'.',
            'meta_phone_number_id' => $session->meta_phone_number_id,
            'meta_waba_id' => $session->meta_waba_id,
            'connection_status' => $session->status,
        ], 201);
    }

    // ------------------------------------------------------------------ Graph helpers

    /** The browser's short-lived user token → a long-lived one (about 60 days). Null when Meta refuses. */
    private function longLived(array $app, string $shortToken): ?string
    {
        try {
            $response = Http::timeout(15)->get('https://graph.facebook.com/'.self::API_VERSION.'/oauth/access_token', [
                'grant_type' => 'fb_exchange_token',
                'client_id' => $app['app_id'],
                'client_secret' => $app['secret'],
                'fb_exchange_token' => $shortToken,
            ]);
        } catch (Throwable) {
            return null;
        }

        $token = $response->successful() ? (string) $response->json('access_token') : '';

        return $token !== '' ? $token : null;
    }

    /**
     * The WhatsApp Business accounts the user shared with the app: debug_token's granular scopes
     * (whatsapp_business_management → target_ids), checked with the app's own token so a token from
     * another app is refused.
     *
     * @return list<string>
     */
    private function sharedWabaIds(array $app, string $token): array
    {
        try {
            $response = Http::timeout(15)->get('https://graph.facebook.com/'.self::API_VERSION.'/debug_token', [
                'input_token' => $token,
                'access_token' => $app['app_id'].'|'.$app['secret'],
            ]);
        } catch (Throwable) {
            return [];
        }
        $info = (array) $response->json('data', []);
        if ((string) ($info['app_id'] ?? '') !== (string) $app['app_id'] || ! ($info['is_valid'] ?? false)) {
            return [];
        }

        $ids = [];
        foreach ((array) ($info['granular_scopes'] ?? []) as $grant) {
            if (in_array($grant['scope'] ?? null, ['whatsapp_business_management', 'whatsapp_business_messaging'], true)) {
                foreach ((array) ($grant['target_ids'] ?? []) as $id) {
                    $ids[] = (string) $id;
                }
            }
        }

        return array_values(array_unique(array_filter($ids, fn ($id) => ctype_digit($id))));
    }

    /** @return array<string, mixed> */
    private function graph(string $token, string $path, array $query = []): array
    {
        try {
            $response = Http::withToken($token)->timeout(15)->get('https://graph.facebook.com/'.self::API_VERSION.'/'.$path, $query);
        } catch (Throwable) {
            return [];
        }

        return $response->successful() ? (array) $response->json() : [];
    }
}
