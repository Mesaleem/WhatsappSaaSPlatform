<?php

namespace App\Providers;

use App\Models\Account;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Phase 12 Task 3 (redaction fix) — every log channel redacts before writing (see RedactingLogManager).
        $this->app->singleton('log', fn ($app) => new \App\Logging\RedactingLogManager($app));
        $this->app->scoped(\App\Support\Observability\WebhookTally::class);
        // 2026-10-17 -- one instance per request / queue job: it remembers which accounts pay from the wallet.
        $this->app->scoped(\App\Services\Billing\MessageWalletService::class);
        // Phase 12 Task 2 — host-name resolution for the outbound SSRF guard (a seam so tests never use real DNS).
        $this->app->bind(\App\Support\Security\HostResolver::class, \App\Support\Security\DnsHostResolver::class);

        // Phase 8 AI foundation — one AiManager per container, so providers
        // registered with extend() and resolved instances persist.
        $this->app->singleton(\App\Services\Ai\AiManager::class);

        // Phase 8 Task 9 — knowledge-base foundation: provider-neutral seams.
        $this->app->bind(\App\Services\Knowledge\Contracts\DocumentTextExtractor::class, \App\Services\Knowledge\PlainTextExtractor::class);
        $this->app->bind(\App\Services\Knowledge\Contracts\TextChunker::class, fn () => \App\Services\Knowledge\CharacterWindowChunker::fromConfig());
        $this->app->bind(\App\Services\Knowledge\Contracts\VectorStore::class, \App\Services\Knowledge\DatabaseVectorStore::class);
        $this->app->bind(\App\Services\Ai\Retrieval\KnowledgeRetriever::class, \App\Services\Knowledge\DatabaseKnowledgeRetriever::class);
        // Phase 8 Task 11 — the closed, code-owned set of agent tools (config('ai.agents.tools') allow-lists them).
        $this->app->singleton(\App\Services\Ai\Agents\Tools\ToolRegistry::class, fn ($app) => new \App\Services\Ai\Agents\Tools\ToolRegistry([
            $app->make(\App\Services\Ai\Agents\Tools\JourneyVariableTool::class),
            $app->make(\App\Services\Ai\Agents\Tools\CrmFindCurrentLeadTool::class),
            $app->make(\App\Services\Ai\Agents\Tools\CrmCaptureCurrentLeadTool::class),
            $app->make(\App\Services\Ai\Agents\Tools\CrmUpdateLeadStatusTool::class),
        ]));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 2026-12-02 elephant test: exports walk their list with ->lazyInOrder() (linear), not ->lazy() (OFFSET).
        \App\Support\LazyInOrder::register();

        // 2026-12-05: keep the production subfolder (/WebHubs) in every generated URL — see SubfolderUrlRoot.
        if (isset($_SERVER[\App\Support\SubfolderUrlRoot::SERVER_KEY]) && $this->app->bound('request')) {
            \App\Support\SubfolderUrlRoot::apply($this->app['url'], $this->app['request'], $_SERVER[\App\Support\SubfolderUrlRoot::SERVER_KEY]);
        }

        // Phase 12 Task 3 — observability baseline (operational logs only; see config/observability.php).
        // Sanctum announces the resolved token owner: record ids (never attributes) in the log context.
        \Illuminate\Support\Facades\Event::listen(
            \Laravel\Sanctum\Events\TokenAuthenticated::class,
            [\App\Support\Observability\CorrelationContext::class, 'onTokenAuthenticated'],
        );
        \App\Support\Observability\JobLogging::register();
        \App\Support\Observability\SlowQueryLogger::register();

        // QA fixes (2026-10-14): a token stops working the moment its user is
        // deactivated or its account suspended — not only at the next login.
        // (An expired plan is NOT a reason: that client must still reach Billing.)
        \Laravel\Sanctum\Sanctum::authenticateAccessTokensUsing(function ($token, bool $isValid): bool {
            if (! $isValid) {
                return false;
            }
            $user = $token->tokenable;
            if (! $user instanceof \App\Models\User || ! $user->is_active) {
                return false;
            }

            if ($user->account_id === null) {
                return true;
            }

            // Red-team fix (2026-12-02): a suspended Agent's sub-clients are stopped too.
            return $user->account?->status !== 'suspended' && ! $user->account?->isSuspendedThroughAgent();
        });

        /**
         * Module 9 — "Enforce rate limiting based on the tenant account's
         * rate limit setting" (spec, requirement 1). Applied to the
         * external Developer API (Api\V1\*) via `throttle:external-api`,
         * positioned AFTER the `auth.apikey` middleware in that route
         * group so `api_account_id` is already resolved by the time this
         * callback runs. Falls back to a conservative 20/min keyed by IP
         * for the (should-be-unreachable) case where this fires without
         * AuthenticateApiKey having run first.
         */
        RateLimiter::for('external-api', function (Request $request) {
            $accountId = $request->attributes->get('api_account_id');
            $perMinute = $accountId
                ? (Account::find($accountId)?->api_rate_limit_per_minute ?? 60)
                : 20;

            return Limit::perMinute($perMinute)
                ->by($accountId ? "api-account:{$accountId}" : $request->ip())
                ->response(fn () => response()->json([
                    'message' => 'Rate limit exceeded. Please slow down your requests.',
                ], 429));
        });

        // 2026-12-02 red-team fix: the platform admin API (/api/admin, manage-accounts)
        // had no rate limit at all. Keyed per user; ADMIN_API_RATE_LIMIT_PER_MINUTE overrides.
        RateLimiter::for('admin-api', function (Request $request) {
            return Limit::perMinute((int) config('security.admin_api_per_minute', 120))
                ->by('admin-api:'.($request->user()?->id ?? $request->ip()))
                ->response(fn () => response()->json([
                    'message' => 'Too many requests. Please wait a moment and try again.',
                ], 429));
        });

        /**
         * Social Media Marketing & Meta Ads Automation Expansion —
         * Final Phase Production Polish.
         *
         * ROOT-CAUSE FINDING, verified directly against
         * vendor/laravel/framework/.../Configuration/Middleware.php: this
         * app's bootstrap/app.php never calls ->throttleApi(), so
         * Middleware::$apiLimiter stays null and Laravel 11's 'api'
         * middleware group therefore adds NO throttle middleware at all
         * (see that class's getMiddlewareGroups(), line ~496:
         * `$this->apiLimiter ? 'throttle:'.$this->apiLimiter : null`).
         * Concretely: EVERY route in routes/api.php was completely
         * unrated-limited before this — including the public,
         * unauthenticated Meta endpoints (/webhooks/meta,
         * /social/callback/{provider}, /social/webhook/{provider}), which
         * accept traffic from the open internet with no bearer token and
         * no session. This limiter closes that gap for those routes
         * specifically (applied in routes/api.php) rather than turning on
         * a blanket ->throttleApi() for the whole file, which would also
         * throttle authenticated tenant traffic — out of scope for this
         * fix and a behavior change nobody asked for.
         *
         * 120/minute per IP is deliberately generous: Meta's own retry/
         * delivery cadence for even a very active Page's lead+comment
         * webhooks is nowhere near this, so genuine Meta traffic should
         * never be throttled; this exists to bound abuse/DoS exposure on
         * a public endpoint, not to rate-shape legitimate webhook volume.
         */
        RateLimiter::for('meta-webhook', function (Request $request) {
            return Limit::perMinute(120)
                ->by($request->ip())
                ->response(fn () => response()->json([
                    'message' => 'Too many requests.',
                ], 429));
        });

        // Phase 12 Task 2 (H1) — login throttling; applied only to POST /api/auth/login.
        RateLimiter::for(\App\Support\Security\LoginThrottle::NAME, fn (Request $request) => \App\Support\Security\LoginThrottle::limits($request));
    }
}
