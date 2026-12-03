<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use App\Traits\LogsActivity;

/**
 * Social Media Marketing & Meta Ads Automation Expansion — Phase 1.
 * Platform-level OAuth App credential vault, one row per provider
 * ('meta' | 'linkedin' | 'google'). Mirrors PaymentGatewaySetting's
 * cache-and-invalidate + encrypted-secret pattern exactly.
 *
 * DISCLOSED REINTERPRETATION (Social/Ads Launcher Overhaul — Step 1):
 * 'gemini' was added to PROVIDERS to reuse this exact vault — same
 * admin UI/endpoint (SocialGatewayController), same caching, same
 * encryption — as the PLATFORM-level default AI provider key, rather
 * than standing up a parallel table for one more secret. Gemini is not
 * an OAuth provider, so for this row only: `client_secret` holds the
 * Gemini API key itself (not an OAuth app secret), and `client_id`/
 * `redirect_uri` are simply left null and unused — isFullyConfigured()
 * below is therefore meaningless for 'gemini' and CopywriterService
 * checks `client_secret` directly rather than calling it. See
 * accounts.gemini_api_key's migration docblock for the full per-tenant
 * -> platform -> env resolution order this feeds into.
 */
class SocialProviderConfig extends Model
{
    use LogsActivity;

    /** IMPLEMENT: Dynamic Route Master with Super-Admin Bypass & Global Audit Tracking — module label shown in the Activity Logs UI. */
    protected string $auditModuleName = 'Social Provider Settings';
    public const PROVIDERS = ['meta', 'linkedin', 'google', 'gemini'];

    private static function cacheKeyFor(string $provider): string
    {
        return "social_provider_config:{$provider}";
    }

    protected static function booted(): void
    {
        static::saved(fn (self $config) => Cache::forget(self::cacheKeyFor($config->provider)));
        static::deleted(fn (self $config) => Cache::forget(self::cacheKeyFor($config->provider)));
    }

    /** Cached SocialProviderConfig::firstWhere('provider', $provider). Read on every OAuth redirect/callback. */
    public static function findByProviderCached(string $provider): ?self
    {
        return Cache::remember(
            self::cacheKeyFor($provider),
            3600,
            fn () => self::firstWhere('provider', $provider)
        );
    }

    /** All providers currently switched on by Super Admin. */
    public static function activeProviders(): Collection
    {
        return self::query()->where('is_active', true)->get();
    }

    protected $fillable = [
        'provider',
        'client_id',
        'client_secret',
        'redirect_uri',
        'webhook_verify_token',
        'is_active',
        'scope_groups',
        // Facebook Login for Business configuration ID (Meta only) -- sent as config_id instead of scope.
        'login_config_id',
    ];

    protected $hidden = [
        'client_id',
        'client_secret',
        'webhook_verify_token',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'scope_groups' => 'array',
            // Same Crypt::encryptString/decryptString transparent cast used
            // for PaymentGatewaySetting's key/secret columns.
            'client_id' => \App\Casts\EncryptedOrNull::class,
            'client_secret' => \App\Casts\EncryptedOrNull::class,
            'webhook_verify_token' => \App\Casts\EncryptedOrNull::class,
        ];
    }

    public function isFullyConfigured(): bool
    {
        return (bool) ($this->client_id && $this->client_secret && $this->redirect_uri);
    }
}
