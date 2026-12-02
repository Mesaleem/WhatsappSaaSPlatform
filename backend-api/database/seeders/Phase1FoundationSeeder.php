<?php

namespace Database\Seeders;

use App\Models\Capability;
use App\Models\Plan;
use App\Models\Provider;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 Foundation — seeds the Capability/Provider/ProviderCapability/
 * Plan/PlanEntitlement tables. Idempotent and safe to re-run.
 *
 * Phase 5 fix P5-10 — PLANS ARE INSERT-ONLY. A plan (and its capability
 * bundle in plan_entitlements) is written only when its slug does not
 * exist yet. An existing plan is never touched: not its price, quota,
 * duration, billing model, rate, engine, label, description, AI-credit
 * allowance or is_active, and not its capability rows — a capability a
 * Super Admin removed through plan management is NOT re-attached, and a
 * pivot value they changed is NOT reset. Plans are admin-managed
 * (PlanManagementService); this seeder only supplies defaults for missing
 * ones. (It used updateOrCreate + syncWithoutDetaching, which reset every
 * commercial field and re-added removed capabilities on each run.)
 *
 * Unchanged by P5-10, deliberately: the capability, provider and
 * provider_capabilities catalog rows are still upserted. They are
 * code-owned (no admin write path exists in app/), and seeded corrections
 * to provider support (e.g. qr → crm) reach existing installs through a
 * re-seed.
 *
 * Plan rows are value-identical to App\Support\PlanCatalog::PLANS,
 * which is NOT removed or modified by this seeder — the live checkout
 * flow keeps reading PlanCatalog unchanged in Phase 1. See the Phase 1
 * plan, Step 5, Task 4.
 */
class Phase1FoundationSeeder extends Seeder
{
    private const CAPABILITIES = [
        'whatsapp_send' => ['label' => 'WhatsApp Messaging', 'category' => 'whatsapp'],
        'whatsapp_groups' => ['label' => 'WhatsApp Groups', 'category' => 'whatsapp'],
        'crm' => ['label' => 'CRM', 'category' => 'growth'],
        'journey_automation' => ['label' => 'Journey Automation', 'category' => 'growth'],
        'ads' => ['label' => 'Ads', 'category' => 'growth'],
        'social' => ['label' => 'Social Media', 'category' => 'growth'],
        'ai' => ['label' => 'AI', 'category' => 'growth'],
        /*
         * Phase 5 Task 7 -- Journey Node Capability & Provider Entitlement
         * Foundation. Five capabilities Task 6 identified as having no
         * seeded equivalent. Named by PRODUCT DOMAIN, matching every slug
         * above ('crm', 'ads', 'social', 'ai', 'whatsapp_groups') -- NOT
         * namespaced by the surface that happens to use them first. A
         * capability is what a tenant is entitled to, not where it is
         * configured, so a future Chatbot or Public-API caller gates on
         * the same 'external_api' row rather than a parallel
         * 'journey_external_api'.
         *
         * NOT added, deliberately: Agent and RAG. Both are already
         * expressed by the existing 'ai' capability, which the Journey
         * registry's `agent`/`rag`/`prompt` nodes already declare. Adding
         * 'ai_agent'/'ai_rag' would be the duplicate capability this
         * architecture exists to prevent. If product later sells them
         * separately, that is a deliberate split, not a gap.
         */
        'commerce' => ['label' => 'Commerce Catalog', 'category' => 'growth'],
        'payments' => ['label' => 'Payments', 'category' => 'growth'],
        'external_api' => ['label' => 'External API Calls', 'category' => 'platform'],
        // Phase 4 Task 2 — separate from external_api (which governs API
        // key eligibility): this capability's plan_entitlements.usage_limit
        // governs the MAXIMUM NUMBER of live API-key installations
        // (ApiKeyBinding rows) an account may hold. See
        // InstallationAllowanceResolver.
        'api_installations' => ['label' => 'API Installations', 'category' => 'platform'],
        'custom_code' => ['label' => 'Custom Code', 'category' => 'platform'],
        'email' => ['label' => 'Email', 'category' => 'platform'],
        // Phase 11 Task 1 — one capability per industry (see config/industries.php). Not part of any
        // plan bundle below: a plan or an account gets one only when a Super Admin / Agent grants it.
        'industry_education' => ['label' => 'Industry: Education', 'category' => 'industry'],
        'industry_healthcare' => ['label' => 'Industry: Healthcare', 'category' => 'industry'],
        'industry_ecommerce' => ['label' => 'Industry: Ecommerce', 'category' => 'industry'],
        'industry_real_estate' => ['label' => 'Industry: Real Estate', 'category' => 'industry'],
        'industry_financial_services' => ['label' => 'Industry: Money Transfer & Financial Services', 'category' => 'industry'],
        // Phase 11 Task 4 — the generic Billing & Collections core (charges, payments, balances). Industry-agnostic:
        // a module that needs it names it in config/industries.php `requires_capability`. Not part of any plan.
        'billing_collections' => ['label' => 'Billing & Collections', 'category' => 'platform'],
    ];

    private const PROVIDERS = [
        'qr' => ['label' => 'WhatsApp QR (Baileys)', 'driver_class' => 'App\\Services\\WhatsApp\\BaileysDriver'],
        'meta' => ['label' => 'WhatsApp Meta Cloud API', 'driver_class' => 'App\\Services\\WhatsApp\\MetaCloudApiDriver'],
        'none' => ['label' => 'No WhatsApp Provider', 'driver_class' => null],
    ];

    /**
     * [provider_slug, capability_slug, supported, reason]. `reason`
     * states plainly whether a false is a genuine technical limitation
     * or a deliberate business/product-tier restriction — never left
     * implicit. See the Phase 1 plan, Step 6.
     */
    private const PROVIDER_CAPABILITIES = [
        ['qr', 'whatsapp_send', true, 'QR/Baileys sends text and template messages — existing, working, untouched.'],
        ['qr', 'whatsapp_groups', true, 'QR/Baileys group messaging is a real, maintained feature.'],
        /*
         * Phase 5 Task 9 follow-up — CORRECTED, by product-owner decision.
         *
         * This row was `false` ("QR is messaging-only"). The confirmed
         * plan matrix bundles crm into `growth`, which is a QR-engine
         * plan, so the two statements contradicted each other: the plan
         * sold CRM and grantPlanEntitlements() then refused it as
         * provider-incompatible, making that matrix cell inert.
         *
         * The contradiction is resolved in favour of the matrix, which is
         * authoritative: CRM is a platform/business capability with no
         * technical dependency on the WhatsApp engine at all (the Phase 1
         * plan says exactly that of the meta row -- "no technical
         * dependency on WhatsApp engine; CRM is engine-agnostic"), so
         * blocking it on the engine was a tier rule, not a fact. It is
         * the kind of rule this table exists to let the business change
         * by editing a row instead of shipping code.
         */
        ['qr', 'crm', true, 'CRM is engine-agnostic: it has no technical dependency on the WhatsApp provider, and the confirmed plan matrix bundles it into the QR-engine Growth plan.'],
        /*
         * Phase 7 Task 1.5 — OWNER DECISION (2026-09-24): Journey
         * automation is supported on QR. The journey engine sends through
         * the unified WhatsAppEngineFactory driver contract, so it runs on
         * either engine, and the Journey API is now gated on this
         * capability (capability.guard:journey_automation). With the old
         * `false` row every QR tenant — including Growth, whose plan sells
         * journey_automation — would have lost the Journey builder. Same
         * kind of change as qr -> crm above. Existing installs get this row
         * from migration 2026_09_24_110000; existing Growth accounts get
         * the entitlement from `php artisan entitlements:backfill-plan`.
         */
        ['qr', 'journey_automation', true, 'Journey automation is engine-agnostic: journeys send through the unified WhatsApp driver contract, and the confirmed plan matrix bundles it into the QR-engine Growth plan.'],
        /*
         * Owner decision (2026-12-02): the Ads + CRM plan runs on QR. Lead-form ads use the
         * connected Facebook Page / ad account (Marketing API + leadgen webhook), not the
         * WhatsApp engine. Only click-to-WhatsApp ads need a Meta number; MetaAdsService
         * refuses that objective with a clear error on QR. Existing installs: migration
         * 2026_12_02_120000_three_plan_lineup.
         */
        ['qr', 'ads', true, 'Lead-form ads need a connected Facebook Page / ad account, not a WhatsApp engine. Click-to-WhatsApp ads still need a Meta number.'],
        ['meta', 'whatsapp_send', true, 'MetaCloudApiDriver — existing.'],
        ['meta', 'whatsapp_groups', false, 'Technical limitation: Meta Cloud API cannot do WhatsApp Groups.'],
        ['meta', 'crm', true, 'Meta-tier customers may be entitled to CRM.'],
        ['meta', 'journey_automation', true, 'Meta-tier customers may be entitled to Journey automation.'],
        ['meta', 'ads', true, 'CTWA ad-lead capture is Meta-webhook-native.'],
        ['none', 'social', true, 'Social/AI do not require any WhatsApp engine.'],
        ['none', 'crm', true, 'CRM is engine-agnostic: the CRM plan sells it without any WhatsApp engine.'],
        ['none', 'ai', true, 'Social/AI do not require any WhatsApp engine.'],
        /*
         * Phase 5 Task 7. Every pairing below is STATED rather than left
         * to the "no row = no restriction" default, because a Journey
         * capability gate must fail safe: see
         * ProviderCapabilityService::supportsNativeWhatsAppGroups()'s
         * docblock for why an unstated pairing cannot be trusted by a
         * gate, only by a grant.
         */
        ['meta', 'commerce', true, 'WhatsApp Commerce catalog/product messages are Meta Cloud API features.'],
        ['qr', 'commerce', false, 'Technical limitation: this platform\'s Baileys driver implements no WhatsApp Commerce catalog/product message.'],
        ['none', 'commerce', false, 'Commerce messages are delivered over WhatsApp; an account with no WhatsApp provider cannot send one.'],
        ['none', 'payments', true, 'Payments run through PaymentGatewayFactory (Razorpay/Stripe), which is provider-independent -- no WhatsApp engine is required to create a payment request.'],
        ['none', 'external_api', true, 'An outbound HTTP call is a platform capability and needs no WhatsApp engine.'],
        ['none', 'api_installations', true, 'Installation-count limiting is a platform capability and needs no WhatsApp engine.'],
        ['none', 'custom_code', true, 'Server-side code execution is a platform capability and needs no WhatsApp engine.'],
        ['none', 'email', true, 'Email is delivered through the platform mail configuration (MailSetting), not a WhatsApp engine.'],
        ['none', 'industry_education', true, 'Industry modules are a platform capability: no WhatsApp engine is required to be entitled to one.'],
        ['none', 'industry_healthcare', true, 'Industry modules are a platform capability: no WhatsApp engine is required to be entitled to one.'],
        ['none', 'industry_ecommerce', true, 'Industry modules are a platform capability: no WhatsApp engine is required to be entitled to one.'],
        ['none', 'industry_real_estate', true, 'Industry modules are a platform capability: no WhatsApp engine is required to be entitled to one.'],
        ['none', 'industry_financial_services', true, 'Industry modules are a platform capability: no WhatsApp engine is required to be entitled to one.'],
        ['none', 'billing_collections', true, 'Billing & Collections is a platform capability: no WhatsApp engine is required to be entitled to it.'],
    ];

    /**
     * Phase 5 Task 9 — the CONFIRMED plan -> capability matrix, supplied
     * by the product owner. Not inferred, not expanded, not
     * reinterpreted: only cells marked `include` appear here.
     * `exclude` and `manual` cells are absent by construction — a
     * `manual` capability is still reachable through
     * AccountController::grantEntitlement(), it is simply not bundled.
     *
     * A PLAN ENTITLEMENT IS NOT PROVIDER SUPPORT. Listing a capability
     * here means the plan SELLS it; whether the account's engine can
     * actually run it stays a separate question answered by
     * provider_capabilities, and InvoiceCreditService::grantPlanEntitlements()
     * skips an incompatible pairing at grant time. growth -> crm and
     * growth -> journey_automation were once in exactly that position (a
     * QR-engine plan whose provider rows said `qr => false`); both rows
     * have since been changed by owner decision (crm in Phase 6,
     * journey_automation in Phase 7 Task 1.5), so Growth now receives
     * both. Any future such cell still shows in the Super Admin panel as
     * "In plan - provider unsupported" rather than being hidden.
     *
     * @var array<string, array<int, string>>
     */
    private const PLAN_CAPABILITIES = [
        // Native WhatsApp groups are a paid add-on on Starter since 2026-10-18 (migration 2026_10_18_120000).
        'starter' => [
            'whatsapp_send',
            'external_api',
        ],
        'growth' => [
            'whatsapp_send',
            'whatsapp_groups',
            'crm',
            'journey_automation',
            'social',
            'ai',
            'payments',
            'external_api',
            'email',
        ],
        'business' => [
            'whatsapp_send',
            'crm',
            'journey_automation',
            'ads',
            'social',
            'ai',
            'commerce',
            'payments',
            'external_api',
            'custom_code',
            'email',
        ],
        // Plan restructure (owner, 2026-10-15) — see migration 2026_10_15_100000. Growth and
        // Business stay seeded and active here (test fixtures); production retires them.
        // QA fixes (2026-10-14): the Developer API, so leads can come from a website / another system.
        'crm' => ['crm', 'external_api'],
        // Education plan (2026-10-19): only the education features + fees + WhatsApp groups.
        'education' => ['industry_education', 'billing_collections', 'whatsapp_groups'],
        'meta_growth' => ['whatsapp_send', 'journey_automation', 'external_api'],
        // QA fixes (2026-10-14, owner): AI is part of Meta Pro.
        'meta_pro' => ['whatsapp_send', 'journey_automation', 'crm', 'ads', 'social', 'external_api', 'ai'],
        // Meta Ads plan (owner request 2026-12-02): Meta ads + the CRM to work the ad leads. No WhatsApp sending.
        'meta_ads_crm' => ['ads', 'crm', 'social'],
        // The hidden website-signup trial: Starter's features (see migration 2026_10_16_100200).
        'trial' => ['whatsapp_send', 'external_api'], // = Starter (no social since 2026-10-17, native groups an add-on since 2026-10-18)
    ];

    /**
     * Phase 4 Task 2 — DELIBERATELY NOT bundled into starter/growth/
     * business above. `api_installations` is registered as a capability
     * (CAPABILITIES / PROVIDER_CAPABILITIES above) so the plan management
     * UI/API can offer and validate it, but NO per-tier usage_limit has
     * ever been confirmed by a product owner — unlike every entry in
     * PLAN_CAPABILITIES above, which that constant's own docblock
     * requires to be a CONFIRMED decision. Inventing numbers here would
     * misrepresent them as that same kind of confirmed policy, which is
     * exactly what this task was corrected to avoid.
     *
     * CONSEQUENCE: a fresh install's starter/growth/business plans sell
     * `external_api` but do NOT yet carry `api_installations` at all, so
     * Task 4 Task 2's requirement 7 ("a plan with external_api must have
     * api_installations with a concrete limit before installation
     * enforcement is considered valid") is NOT YET satisfied for these
     * three plans. For an account on one of them, InstallationAllowance
     * Resolver::resolveForAccount() correctly falls into rule 1 (capability
     * absent -> default allowance 1, no warning) rather than reading an
     * invented number.
     *
     * TO SET REAL LIMITS: a Super Admin calls
     * PUT /api/admin/plans-management/{slug} with
     * `capabilities` including `api_installations` and
     * `capability_limits.api_installations` set to the approved number —
     * the validation this task added (PlanManagementController::
     * assertApiInstallationsConcreteWhenExternalApi) then enforces
     * requirement 7 on that write. This must happen before Task 6
     * enforcement is considered production-ready for these plans.
     */

    /**
     * Value-identical to App\Support\PlanCatalog::PLANS — including the
     * billing dimensions Phase 5 Task 11 promoted into the table, so the
     * cutover from PlanCatalog to `plans` is behaviour-preserving.
     */
    private const PLANS = [
        'starter' => ['label' => 'Starter', 'price' => 599.00, 'duration_days' => 30, 'description' => '500 messages/month over the QR (Baileys) engine.', 'capability' => 'whatsapp_send', 'usage_limit' => 500, 'engine_type' => 'qr', 'billing_model' => 'flat_quota', 'rate_per_message' => null, 'total_allocated_messages' => 500, 'included_credits' => 0,
            // QA fixes (2026-10-14): Starter's 2-user limit on a fresh install too (only the
            // 2026-10-15 migration set it, on installations that already had the plan).
            'limits' => ['max_users' => 1]],
        'growth' => ['label' => 'Growth', 'price' => 1999.00, 'duration_days' => 30, 'description' => '2,500 messages/month over the QR (Baileys) engine.', 'capability' => 'whatsapp_send', 'usage_limit' => 2500, 'engine_type' => 'qr', 'billing_model' => 'flat_quota', 'rate_per_message' => null, 'total_allocated_messages' => 2500, 'included_credits' => 0, 'is_public' => false],
        'business' => ['label' => 'Business', 'price' => 7999.00, 'duration_days' => 30, 'description' => '10,000 messages/month over the official Meta Cloud API.', 'capability' => 'whatsapp_send', 'usage_limit' => 10000, 'engine_type' => 'meta', 'billing_model' => 'flat_quota', 'rate_per_message' => null, 'total_allocated_messages' => 10000, 'included_credits' => 0, 'is_public' => false],
        'crm' => ['label' => 'CRM', 'price' => 999.00, 'duration_days' => 30, 'description' => 'CRM with WhatsApp: leads, contacts, pipeline, deals, companies and tasks; send quotations, invoices and receipts on WhatsApp (QR).', 'capability' => 'crm', 'usage_limit' => null, 'engine_type' => 'qr', 'billing_model' => 'unlimited', 'rate_per_message' => null, 'total_allocated_messages' => null, 'included_credits' => 0,
            // Hidden (owner, 2026-12-02): Ads + CRM replaces it on sale; current clients keep it.
            'limits' => ['max_users' => 3, 'max_meta_templates' => 0, 'max_flows' => 0, 'max_broadcasts_per_month' => 0, 'marketing_message_limit' => 0], 'is_public' => false],
        'education' => ['label' => 'Education', 'price' => 1499.00, 'duration_days' => 30, 'description' => 'For tuition classes, coaching and colleges: students, attendance, fees, tests and parent alerts on WhatsApp (QR).', 'capability' => 'industry_education', 'usage_limit' => null, 'engine_type' => 'qr', 'billing_model' => 'unlimited', 'rate_per_message' => null, 'total_allocated_messages' => null, 'included_credits' => 0,
            // Public again (owner, 2026-12-02): one of the three plans on sale.
            'limits' => ['max_users' => 2, 'max_meta_templates' => 0, 'max_flows' => 0, 'max_broadcasts_per_month' => 0, 'marketing_message_limit' => 0]],
        'meta_growth' => ['label' => 'Meta Growth', 'price' => 1999.00, 'duration_days' => 30, 'description' => 'Official Meta WhatsApp API. Pay per message from your wallet (first 1,000 service messages a month free), journey builder, WhatsApp Flows and Meta templates.', 'capability' => 'whatsapp_send', 'usage_limit' => null, 'engine_type' => 'meta', 'billing_model' => 'wallet', 'rate_per_message' => null, 'total_allocated_messages' => null, 'included_credits' => 0,
            // Hidden (owner, 2026-12-02): no business verification with Meta yet (no GST), so the Meta
            // plans are not offered on the website. The Super Admin can still give one to a client.
            'limits' => ['max_users' => 3, 'max_meta_templates' => null, 'max_flows' => 3, 'max_broadcasts_per_month' => 10, 'marketing_message_limit' => null], 'is_public' => false],
        'meta_pro' => ['label' => 'Meta Pro', 'price' => 2999.00, 'duration_days' => 30, 'description' => 'Official Meta WhatsApp API with CRM, Meta Ads and social. Pay per message from your wallet (first 1,000 service messages a month free).', 'capability' => 'whatsapp_send', 'usage_limit' => null, 'engine_type' => 'meta', 'billing_model' => 'wallet', 'rate_per_message' => null, 'total_allocated_messages' => null, 'included_credits' => 0,
            'limits' => ['max_users' => 5, 'max_meta_templates' => null, 'max_flows' => 10, 'max_broadcasts_per_month' => 20, 'marketing_message_limit' => null], 'is_public' => false],
        'meta_ads_crm' => ['label' => 'Ads + CRM', 'price' => 1499.00, 'duration_days' => 30, 'description' => 'Run Facebook and Instagram lead ads, work every lead in the CRM, get a WhatsApp alert for each new lead, and send quotations and invoices on WhatsApp (QR).', 'capability' => 'ads', 'usage_limit' => null, 'engine_type' => 'qr', 'billing_model' => 'unlimited', 'rate_per_message' => null, 'total_allocated_messages' => null, 'included_credits' => 0,
            'limits' => ['max_users' => 3, 'max_meta_templates' => 0, 'max_flows' => 0, 'max_broadcasts_per_month' => 0, 'marketing_message_limit' => 0]],
        'trial' => ['label' => 'Free Trial', 'price' => 0.00, 'duration_days' => 14, 'description' => 'Website signup trial: Starter features, 50 messages, 14 days.', 'capability' => 'whatsapp_send', 'usage_limit' => 50, 'engine_type' => 'qr', 'billing_model' => 'flat_quota', 'rate_per_message' => null, 'total_allocated_messages' => 50, 'included_credits' => 0,
            'limits' => ['max_users' => 1], 'is_public' => false],
    ];

    public function run(): void
    {
        $capabilities = collect(self::CAPABILITIES)->mapWithKeys(
            fn (array $attrs, string $slug) => [$slug => Capability::updateOrCreate(['slug' => $slug], $attrs)]
        );

        $providers = collect(self::PROVIDERS)->mapWithKeys(
            fn (array $attrs, string $slug) => [$slug => Provider::updateOrCreate(['slug' => $slug], $attrs)]
        );

        foreach (self::PROVIDER_CAPABILITIES as [$providerSlug, $capabilitySlug, $supported, $reason]) {
            $providers[$providerSlug]->capabilities()->syncWithoutDetaching([
                $capabilities[$capabilitySlug]->id => ['supported' => $supported, 'reason' => $reason],
            ]);

            /*
             * Phase 5 Task 9 follow-up — ProviderCapabilityService::supports()
             * memoizes each (provider, capability) pairing for an hour under
             * this exact key. Without this line, CHANGING a seeded boolean
             * (which is precisely what this follow-up does to qr/crm) would
             * keep being answered from cache for up to an hour after the
             * seeder ran, on any environment using a persistent cache store.
             * Re-seeding is the moment that cache is known to be wrong.
             */
            Cache::forget("provider_capability:{$providerSlug}:{$capabilitySlug}");
        }

        foreach (self::PLANS as $slug => $attrs) {
            /*
             * Phase 5 fix P5-10 — missing → create, existing → preserve.
             * firstOrCreate, never updateOrCreate: the attribute array is
             * used ONLY for a plan that does not exist yet. An existing plan
             * keeps every commercial field exactly as an administrator (or an
             * earlier seed) left it.
             *
             * is_active is not written: it defaults true on insert, and an
             * existing plan's retirement is part of what is preserved.
             */
            $plan = Plan::firstOrCreate(['slug' => $slug], [
                'label' => $attrs['label'],
                'price' => $attrs['price'],
                'duration_days' => $attrs['duration_days'],
                'description' => $attrs['description'],
                'engine_type' => $attrs['engine_type'],
                'billing_model' => $attrs['billing_model'],
                'rate_per_message' => $attrs['rate_per_message'],
                'total_allocated_messages' => $attrs['total_allocated_messages'],
            ]);

            if (! $plan->wasRecentlyCreated) {
                // Existing plan: nothing below runs — its capability bundle
                // (including removals and pivot values) is admin-managed.
                continue;
            }

            /*
             * Phase 8 Task 2 — the plan's AI-credit allowance per purchased
             * period. Owner decision: 0 for every seeded plan. (Guarded so the
             * seeder still runs against a database the Phase 8 migration has
             * not reached yet.)
             */
            if (Schema::hasColumn('plans', 'included_credits')) {
                $plan->forceFill(['included_credits' => $attrs['included_credits']])->save();
            }

            // Plan restructure (2026-10-15) — per-plan limits (NULL = unlimited).
            if (isset($attrs['limits']) && Schema::hasColumn('plans', 'max_users')) {
                $plan->forceFill($attrs['limits'])->save();
            }
            if (array_key_exists('is_public', $attrs) && Schema::hasColumn('plans', 'is_public')) {
                $plan->forceFill(['is_public' => $attrs['is_public']])->save();
            }

            /*
             * The plan's message quota rides on its own capability row's
             * usage_limit, written separately from the bundle below.
             */
            $plan->capabilities()->attach($capabilities[$attrs['capability']]->id, ['usage_limit' => $attrs['usage_limit']]);

            /*
             * Phase 5 Task 9 — the confirmed bundle, for a NEWLY created plan
             * only. usage_limit is NULL for these ("unbounded / not
             * applicable", per the plan_entitlements migration) since the only
             * metered capability today is whatsapp_send, written above. A new
             * plan has no rows, so attach() cannot duplicate
             * (unique(plan_id, capability_id) backs that up).
             *
             * api_installations is deliberately absent from this bundle —
             * see PLAN_CAPABILITIES' docblock above (Phase 4 Task 2): no
             * product-owner-confirmed per-tier limit exists yet.
             */
            $bundle = collect(self::PLAN_CAPABILITIES[$slug] ?? [])
                ->reject(fn (string $capabilitySlug) => $capabilitySlug === $attrs['capability'])
                ->mapWithKeys(fn (string $capabilitySlug) => [$capabilities[$capabilitySlug]->id => ['usage_limit' => null]])
                ->all();

            if ($bundle !== []) {
                $plan->capabilities()->attach($bundle);
            }
        }
    }
}
