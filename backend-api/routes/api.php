<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\RouteMasterController;
use App\Http\Controllers\Api\ActivityLogController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardOverviewController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\PublicSiteController;
use App\Http\Controllers\Api\SiteContentController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\WhatsAppController;
use App\Http\Controllers\Api\MetaConfigController;
use App\Http\Controllers\Api\MetaWebhookController;
use App\Http\Controllers\Api\PaymentAlertController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\MessageLogController;
use App\Http\Controllers\Api\MessageDispatchLogController;
use App\Http\Controllers\Api\ExportController;
use App\Http\Controllers\Api\PaymentGatewayController;
use App\Http\Controllers\Api\PlanManagementController;
use App\Http\Controllers\Api\PaymentWebhookController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\CreditController;
use App\Http\Controllers\Api\AdminCreditController;
use App\Http\Controllers\Api\Admin\ApiKeyBindingAdminController;
use App\Http\Controllers\Api\Admin\GatewaySettingsController;
use App\Http\Controllers\Api\Admin\MailSettingsController;
use App\Http\Controllers\Api\ApiKeyController;
use App\Http\Controllers\Api\WebhookSubscriptionController;
use App\Http\Controllers\Api\V1\ExternalAlertController;
use App\Http\Controllers\Api\V1\TemplateMessageController;
use App\Http\Controllers\Api\V1\GroupController as V1GroupController;
use App\Http\Controllers\Api\V1\UnifiedMessageController;
use App\Http\Controllers\Api\ClientApiKeyController;
use App\Http\Controllers\Api\MessageTemplateController;
use App\Http\Controllers\Api\AITemplateController;
use App\Http\Controllers\Api\AIJourneyController;
use App\Http\Controllers\Api\JourneyApiConnectionController;
use App\Http\Controllers\Api\Internal\WhatsAppStatusController;
use App\Http\Controllers\Api\Internal\WhatsAppInboundController;
use App\Http\Controllers\Api\Internal\WhatsAppAuthStateController;
use App\Http\Controllers\Api\Internal\WhatsAppNumberLookupController;
use App\Http\Controllers\Api\WhatsAppNumberController;
use App\Http\Controllers\Api\WhatsAppAddonController;
use App\Http\Controllers\Api\ModuleAddonController;
use App\Http\Controllers\Api\BillingPaymentController;
use App\Http\Controllers\Api\WhatsAppNumberChangeController;
use App\Http\Controllers\Api\ChatbotRuleController;
use App\Http\Controllers\Api\WhatsAppFlowController;
use App\Http\Controllers\Api\ChatbotLogController;
use App\Http\Controllers\Api\TeamController;
use App\Http\Controllers\Api\QuotaRequestController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\InAppNotificationController;
use App\Http\Controllers\Api\NotificationTemplateController;
use App\Http\Controllers\Api\MailLogController;
use App\Http\Controllers\Api\NotificationBroadcastController;
use App\Http\Controllers\Api\SocialAuthController;
use App\Http\Controllers\Api\AdAttributionController;
use App\Http\Controllers\Api\AdCampaignController;
use App\Http\Controllers\Api\AdCampaignDraftController;
use App\Http\Controllers\Api\AdLandingPageController;
use App\Http\Controllers\Api\AdConversionValueController;
use App\Http\Controllers\Api\AdsDashboardController;
use App\Http\Controllers\Api\OrganicPostController;
use App\Http\Controllers\Api\OrganicPostInsightsController;
use App\Http\Controllers\Api\SocialAnalyticsController;
use App\Http\Controllers\Api\CommentAutomationRuleController;
use App\Http\Controllers\Api\SocialInboxController;
use App\Http\Controllers\Api\SocialWebhookController;
use App\Http\Controllers\Api\Admin\SocialGatewayController;
use App\Http\Controllers\Api\Admin\AiGatewayController;
use App\Http\Controllers\Api\LeadController;
use App\Http\Controllers\Api\CrmLeadController;
use App\Http\Controllers\Api\CrmContactController;
use App\Http\Controllers\Api\CrmAssigneeController;
use App\Http\Controllers\Api\CrmPipelineController;
use App\Http\Controllers\Api\CrmTagController;
use App\Http\Controllers\Api\CrmLeadBulkController;
use App\Http\Controllers\Api\CrmAnalyticsController;
use App\Http\Controllers\Api\V1\CrmLeadController as V1CrmLeadController;
use App\Http\Controllers\Api\AICopywriterController;
use App\Http\Controllers\Api\OperationsController;
use App\Http\Controllers\Api\MetaLibraryController;
use App\Http\Controllers\Api\KnowledgeBaseController;
use App\Http\Controllers\Api\AiAgentController;
use App\Http\Controllers\Api\SocialMediaController;
use App\Http\Controllers\Api\IndustryController;
use App\Http\Controllers\Api\Industry\EducationAttendanceController;
use App\Http\Controllers\Api\Industry\EducationFeeController;
use App\Http\Controllers\Api\Industry\EducationGroupController;
use App\Http\Controllers\Api\Industry\EducationStudentController;
use App\Http\Controllers\Api\AccountIndustryController;
use App\Http\Controllers\Api\SocialReportController;
use App\Http\Controllers\Api\ContactGroupController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

// Public marketing website (no auth): content, plans, contact form, self-service signup.
Route::post('/auth/register/send-code', [AuthController::class, 'sendSignupCode'])->middleware('throttle:5,15');
Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:10,60');
Route::post('/auth/forgot-password', [PasswordResetController::class, 'sendLink'])->middleware('throttle:5,15');
Route::post('/auth/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:10,15');
Route::prefix('public')->group(function () {
    Route::get('/site', [PublicSiteController::class, 'site'])->middleware('throttle:120,1');
    Route::get('/plans', [PublicSiteController::class, 'plans'])->middleware('throttle:120,1');
    Route::post('/contact', [PublicSiteController::class, 'contact'])->middleware('throttle:5,10');
    // The website assistant's AI answer (2026-10-18): per-visitor limit here, a daily site-wide cap in WebsiteAssistant.
    Route::post('/assistant', [PublicSiteController::class, 'assistant'])->middleware('throttle:20,10');
    // Customer support (2026-10-18): raise a complaint from the website chatbot, follow it by complaint ID + email.
    Route::post('/support-tickets', [\App\Http\Controllers\Api\SupportTicketController::class, 'publicStore'])->middleware('throttle:5,10');
    Route::post('/support-tickets/track', [\App\Http\Controllers\Api\SupportTicketController::class, 'publicTrack'])->middleware('throttle:20,1');
    Route::post('/support-tickets/reply', [\App\Http\Controllers\Api\SupportTicketController::class, 'publicReply'])->middleware('throttle:10,10');
    // Website visitor analytics — the public site's page-view / time-on-page tracker (write-only, always 204).
    Route::post('/site-events', [\App\Http\Controllers\Api\SiteAnalyticsController::class, 'track'])->middleware('throttle:120,1');
    // Education (2026-12-02) — an institute's public admission enquiry form (no login).
    Route::get('/enquiry/{token}', [\App\Http\Controllers\Api\EducationPublicEnquiryController::class, 'show'])->middleware('throttle:60,1');
    Route::post('/enquiry/{token}', [\App\Http\Controllers\Api\EducationPublicEnquiryController::class, 'store'])->middleware('throttle:5,10');
    // Education (2026-12-02) — a parent opens one fee's page / a PDF receipt from its unguessable link (no login).
    Route::get('/fees/{token}', [\App\Http\Controllers\Api\EducationPublicFeeController::class, 'show'])->middleware('throttle:60,1');
    Route::get('/fees/{token}/receipts/{paymentId}', [\App\Http\Controllers\Api\EducationPublicFeeController::class, 'receipt'])->whereNumber('paymentId')->middleware('throttle:60,1');
    // CRM Sales Phases 3–4 — a customer opens / pays a document from its unguessable link (no login).
    Route::get('/crm-documents/{token}', [\App\Http\Controllers\Api\CrmPublicDocumentController::class, 'show'])->middleware('throttle:60,1');
    Route::get('/crm-documents/{token}/pdf', [\App\Http\Controllers\Api\CrmPublicDocumentController::class, 'pdf'])->middleware('throttle:60,1');
    Route::post('/crm-documents/{token}/pay', [\App\Http\Controllers\Api\CrmPublicDocumentController::class, 'pay'])->middleware('throttle:10,1');
    Route::post('/crm-documents/{token}/confirm', [\App\Http\Controllers\Api\CrmPublicDocumentController::class, 'confirm'])->middleware('throttle:20,1');
    // QA fixes (2026-10-14): the customer accepts a quotation from its link.
    Route::post('/crm-documents/{token}/accept', [\App\Http\Controllers\Api\CrmPublicDocumentController::class, 'accept'])->middleware('throttle:10,1');
});

// Social/Ads Launcher Overhaul — Step 2. Publicly fetchable ad-creative
// media (images/videos a tenant uploaded) — see SocialMediaController::
// show()'s docblock for why this is deliberately NOT behind auth:sanctum.
Route::get('/media/social/{path}', [SocialMediaController::class, 'show'])
    ->where('path', '.*')
    ->name('social.media.show');

Route::get('/landing/{slug}', [AdLandingPageController::class, 'show'])
    ->where('slug', '[a-z0-9-]{20,100}')->middleware('throttle:120,1')->name('ads.landing');

// Service-to-service webhook from qr-engine-service. Deliberately NOT under
// auth:sanctum — there is no user, only a shared secret (VerifyInternalSecret).
Route::middleware('internal.secret')->post('/internal/whatsapp-status', [WhatsAppStatusController::class, 'update']);

// Module 10: Baileys-side inbound-message receiver — see
// WhatsAppInboundController's docblock for the disclosed qr-engine-service
// gap (no listener yet calls this). Same internal.secret gate as the
// status endpoint above; still no Laravel user/session.
Route::middleware('internal.secret')->post('/internal/whatsapp-inbound', [WhatsAppInboundController::class, 'handle']);

// Baileys ('qr' engine) credential storage for qr-engine-service — see
// WhatsAppAuthStateController. Same internal.secret gate. Without this,
// every redeploy or pod recreation would disconnect every QR-engine account.
// Which account owns a WhatsApp number slot (qr-engine-service checks this before
// it shows a slot's QR or status to a browser). Same internal.secret gate.
Route::middleware('internal.secret')->get('/internal/whatsapp-numbers/{id}', [WhatsAppNumberLookupController::class, 'show'])->whereNumber('id');

Route::middleware('internal.secret')->prefix('internal/whatsapp-auth')->group(function () {
    Route::get('/paired', [WhatsAppAuthStateController::class, 'paired']);
    Route::get('/{accountId}', [WhatsAppAuthStateController::class, 'show'])->whereNumber('accountId');
    Route::put('/{accountId}', [WhatsAppAuthStateController::class, 'update'])->whereNumber('accountId');
    Route::delete('/{accountId}', [WhatsAppAuthStateController::class, 'destroy'])->whereNumber('accountId');
});

// Module 5: Meta Cloud API webhook receiver. Public — Meta calls these
// directly with no Laravel session and no knowledge of our internal
// shared secret. GET is protected by the per-tenant hub_verify_token
// handshake; POST processing gaps (signature verification, persistence)
// are disclosed in MetaWebhookController and the Module 5 report.
// Production Polish — see AppServiceProvider's 'meta-webhook' limiter
// docblock for the verified root cause (this app's 'api' middleware
// group has NO throttle at all without this).
// CRM Sales Phase 3 — the tenant's own gateway webhook (signature verified with the tenant's secret).
Route::post('/webhooks/crm-payments/{webhookToken}', [\App\Http\Controllers\Api\CrmPublicDocumentController::class, 'webhook'])->middleware('throttle:120,1');

Route::middleware('throttle:meta-webhook')->group(function () {
    Route::get('/webhooks/meta', [MetaWebhookController::class, 'verify']);
    Route::post('/webhooks/meta', [MetaWebhookController::class, 'handle']);
});

// Social Media Marketing & Meta Ads Automation Expansion (Phase 1).
// /social/callback/{provider} is the OAuth redirect_uri the PROVIDER
// (e.g. Meta) sends the popup window back to — public, no Laravel
// session, tenant identity travels in the encrypted `state` query param
// instead (see SocialAuthController::callback()'s docblock). Distinct
// from /social/webhook/{provider} below (Lead Ads / Page event
// subscriptions) even though the literal spec named only one path for
// both concerns — see SocialWebhookController's docblock.
// Production Polish — same 'meta-webhook' throttle as /webhooks/meta
// above; these three are equally public/unauthenticated.
Route::middleware('throttle:meta-webhook')->group(function () {
    Route::get('/social/callback/{provider}', [SocialAuthController::class, 'callback']);
    Route::get('/social/webhook/{provider}', [SocialWebhookController::class, 'verify']);
    Route::post('/social/webhook/{provider}', [SocialWebhookController::class, 'handle']);
});

// Module 8: Razorpay/Stripe webhook receivers. Public — the gateways call
// these directly with no Laravel session and no bearer token; authenticity
// comes ONLY from the HMAC signature header, verified against the RAW
// request body inside PaymentWebhookController before anything is trusted.
// This is the source-of-truth path for production money movement (see
// PaymentWebhookController's docblock and the Module 8 report).
Route::post('/webhooks/razorpay', [PaymentWebhookController::class, 'razorpay']);
Route::post('/webhooks/stripe', [PaymentWebhookController::class, 'stripe']);
Route::post('/webhooks/phonepe', [PaymentWebhookController::class, 'phonepe']);

// Module 9: public external Developer API. Authenticated by
// AuthenticateApiKey (Bearer <api_key>, SHA-256 hash lookup against
// api_keys.key_hash) — NOT auth:sanctum, since the caller is an external
// system with no Laravel user/session. Deliberately sits OUTSIDE the
// auth:sanctum group below for that reason. Rate-limited per-account via
// the 'external-api' limiter (AppServiceProvider::boot()), which reads
// the account's api_rate_limit_per_minute setting — auth.apikey MUST run
// first so api_account_id is resolved before the limiter callback fires.
// Phase 3 Task 5 -- 'idempotency' is appended LAST (innermost) so it runs
// after auth.apikey has resolved api_account_id (a key is scoped per
// account) and after throttle:external-api (rate limits unchanged). It is
// a no-op for any request that sends no Idempotency-Key header, so every
// existing client of these three routes is unaffected.
// Phase 5 P5-B -- 'module.apikey:developer_api' (the existing API-key
// sibling of module.guard, reading the key's own account): the Developer
// API is a module the Super Admin can switch off per account, and every
// /v1 route now honours that switch. Placed after throttle so a refused
// call is still rate-limited and logged, before idempotency so nothing
// is stored for it.
Route::middleware(['log.apirequest', 'auth.apikey', 'throttle:external-api', 'api.key.access', 'idempotency'])->prefix('v1')->group(function () {
    Route::post('/messages/send-payment-alert', [ExternalAlertController::class, 'sendPaymentAlert']);
    // Dynamic Templates & Variables System.
    Route::post('/messages/send-template', [TemplateMessageController::class, 'send']);
    // Scheduled messages: cancel one that has not been sent yet (send with scheduled_at to create one).
    Route::delete('/scheduled-messages/{id}', [TemplateMessageController::class, 'cancelScheduled'])->whereNumber('id');
    // Group Messaging Phase 4 — Developer Send Message API. Same
    // auth.apikey/throttle:external-api gate as the two routes above;
    // recipient_type-based routing (individual vs group) happens
    // inside the controller action itself, not at the route level.
    Route::post('/send-message', [TemplateMessageController::class, 'sendMessage']);

    /*
     * Phase 6 CRM Hardening Round 2, Issue 1 — external CRM lead intake.
     *
     * Inherits this group's existing contract unchanged: log.apirequest
     * (every call logged exactly once), auth.apikey (the key resolves the
     * tenant), throttle:external-api (per-account rate limit) and
     * idempotency (Idempotency-Key honoured the same way as on the send
     * endpoints). capability.apikey:crm is layered on top — the same
     * AccessControlService::canTenant() check the tenant API uses, reading
     * api_account_id because this group deliberately has no
     * tenant.isolation. See Api\V1\CrmLeadController for the full
     * request/response documentation.
     *
     * Deliberately create-only: the message-sending endpoints above are
     * untouched and still create no CRM leads.
     *
     * Phase 6 CRM Task 11 — the gates now match /api/crm/* exactly:
     * subscription.apikey (writes need an active subscription, reads do
     * not), module.apikey:lead_crm (the Super Admin's toggle) and
     * capability.apikey:crm (the plan). Four single-lead operations join
     * the intake: read, status, assignee, tag attach/detach. No list,
     * delete, contact, pipeline, tag-CRUD or bulk endpoint on /v1. Every
     * {id}/{tag} is numeric (anything else is 404).
     */
    Route::middleware(['subscription.apikey', 'module.apikey:lead_crm', 'capability.apikey:crm'])
        ->prefix('crm/leads')
        ->group(function () {
            Route::post('/', [V1CrmLeadController::class, 'store']);
            Route::get('/{id}', [V1CrmLeadController::class, 'show'])->whereNumber('id');
            Route::patch('/{id}/status', [V1CrmLeadController::class, 'status'])->whereNumber('id');
            Route::patch('/{id}/assignee', [V1CrmLeadController::class, 'assignee'])->whereNumber('id');
            Route::post('/{id}/tags/{tag}', [V1CrmLeadController::class, 'attachTag'])->whereNumber(['id', 'tag']);
            Route::delete('/{id}/tags/{tag}', [V1CrmLeadController::class, 'detachTag'])->whereNumber(['id', 'tag']);
        });
});

// Developer API Platform for WhatsApp Group Creation & Unified
// Messaging -- a SEPARATE dual-factor-authenticated (X-API-KEY +
// X-API-SECRET) tier, deliberately NOT added to the auth.apikey group
// above: every pre-existing route in that group keeps its original
// single-factor contract untouched (see ApiAuthMiddleware's own
// docblock for the full rationale). Shares the same 'external-api'
// rate limiter — ApiAuthMiddleware resolves api_account_id the same way
// AuthenticateApiKey does, before the limiter callback fires.
// Phase 3 Task 5 -- same optional 'idempotency' guard as the group above,
// innermost for the same reasons (ApiAuthMiddleware resolves
// api_account_id before it runs).
// Phase 5 P5-B -- same 'module.apikey:developer_api' gate as the /v1 group above.
Route::middleware(['log.apirequest', 'auth.apisecret', 'throttle:external-api', 'api.key.access', 'idempotency'])->prefix('v1/whatsapp')->group(function () {
    Route::post('/groups/create', [V1GroupController::class, 'create']);
    Route::post('/messages/send', [UnifiedMessageController::class, 'send']);
});

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    // Product tours (2026-10-15): mark one finished, or reset (all / one) to see it again.
    Route::post('/auth/tours', [AuthController::class, 'tours'])->middleware('throttle:60,1');
    Route::patch('/auth/profile', [AuthController::class, 'updateProfile']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    // Role-Based Login Audit Logging Architecture / Advanced Broadcast
    // Engine — a user's own in-app notification inbox. Deliberately
    // outside tenant.isolation/subscription.guard (see
    // InAppNotificationController's docblock): a user whose subscription
    // just lapsed must still be able to see the broadcast that told them so.
    Route::prefix('notifications/inbox')->group(function () {
        Route::get('/', [InAppNotificationController::class, 'index']);
        Route::get('/unread-count', [InAppNotificationController::class, 'unreadCount']);
        Route::post('/{id}/read', [InAppNotificationController::class, 'markRead']);
        Route::post('/read-all', [InAppNotificationController::class, 'markAllRead']);
    });

    // Help & Support (2026-10-18): a user's complaints. Outside tenant.isolation / subscription.guard on
    // purpose -- a client whose plan lapsed, or who cannot send, is exactly who needs to reach support.
    Route::prefix('support/tickets')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\SupportTicketController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\Api\SupportTicketController::class, 'store'])->middleware('throttle:10,10');
        Route::get('/{code}', [\App\Http\Controllers\Api\SupportTicketController::class, 'show']);
        Route::post('/{code}/replies', [\App\Http\Controllers\Api\SupportTicketController::class, 'reply'])->middleware('throttle:30,10');
    });
    Route::middleware(['role:super_admin'])->prefix('admin/support-tickets')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\SupportTicketController::class, 'adminIndex']);
        Route::get('/summary', [\App\Http\Controllers\Api\SupportTicketController::class, 'summary']);
        Route::get('/{id}', [\App\Http\Controllers\Api\SupportTicketController::class, 'adminShow'])->whereNumber('id');
        Route::post('/{id}/replies', [\App\Http\Controllers\Api\SupportTicketController::class, 'adminReply'])->whereNumber('id');
        Route::patch('/{id}', [\App\Http\Controllers\Api\SupportTicketController::class, 'adminUpdate'])->whereNumber('id');
    });

    // Module 8: self-service billing & checkout. Deliberately under
    // tenant.isolation ONLY — NOT subscription.guard. subscription.guard
    // 403s any tenant whose subscription is expired/inactive, which is
    // EXACTLY the tenant who most needs to reach checkout to renew; nesting
    // these routes inside that guard would permanently lock out anyone
    // whose plan lapses. Invoice history must also stay visible after
    // expiry. permission:manage-subscriptions is already held by Admin
    // (RolePermissionSeeder) and is the correct gate on its own.
    Route::middleware(['tenant.isolation', 'permission:manage-subscriptions', 'module.guard:billing'])->prefix('billing')->group(function () {
        Route::get('/plans', [PaymentGatewayController::class, 'plans']);
        Route::post('/create-order', [PaymentGatewayController::class, 'createOrder']);
        Route::post('/verify-payment', [PaymentGatewayController::class, 'verifyPayment']);
        // Plans without a gateway: the client requests an invoice, paid by hand and recorded by
        // a Super Admin or agent. And online payment of a pending plan invoice.
        Route::post('/manual-checkout', [BillingPaymentController::class, 'manualCheckout']);
        Route::post('/invoices/{id}/pay', [BillingPaymentController::class, 'payInvoice'])->whereNumber('id');
        // Plan purchase rules (owner, 2026-10-14): withdraw an unpaid plan request; ask sales for a custom plan.
        Route::post('/invoices/{id}/cancel', [BillingPaymentController::class, 'cancelInvoice'])->whereNumber('id');
        Route::post('/custom-plan-requests', [\App\Http\Controllers\Api\CustomPlanRequestController::class, 'store'])->middleware('throttle:5,60');
        // Message wallet of the Meta plans (2026-10-17): balance, history, recharge invoice.
        Route::get('/message-wallet', [\App\Http\Controllers\Api\MessageWalletController::class, 'show']);
        Route::post('/message-wallet/recharge', [\App\Http\Controllers\Api\MessageWalletController::class, 'recharge'])->middleware('throttle:10,1');
        Route::get('/invoices', [BillingController::class, 'index']);
        // Phase 8 Task 1 — the resolved account's OWN credits (read-only;
        // credits change only through CreditService). See CreditController.
        Route::get('/credits', [CreditController::class, 'balance']);
        Route::get('/credits/ledger', [CreditController::class, 'ledger']);
        Route::get('/invoices/{id}/pdf', [BillingController::class, 'pdf']);
        // Billing & Plans Module Overhaul — Super Admin Billing Overview.
        Route::get('/client-summary', [BillingController::class, 'clientSummary']);
        // Agent Commission Foundation — same tenant.isolation +
        // permission:manage-subscriptions + module.guard:billing gate as
        // client-summary above; BillingController::commissions() applies
        // the actual Super-Admin-vs-Agent scoping.
        Route::get('/commissions', [BillingController::class, 'commissions']);

        // Agent Commission Payout Ledger — same tenant.isolation +
        // permission:manage-subscriptions + module.guard:billing gate;
        // BillingController::payouts()/storePayout()/updatePayoutStatus()
        // apply the actual Super-Admin-vs-Agent scoping and the explicit
        // Super-Admin-only guard on the two mutating actions.
        Route::get('/payouts', [BillingController::class, 'payouts']);
        Route::post('/payouts', [BillingController::class, 'storePayout']);
        Route::patch('/payouts/{id}/status', [BillingController::class, 'updatePayoutStatus']);
    });

    // Quota Exhaustion Request Workflow — Client Admin submits a top-up
    // request. Deliberately placed in the SAME group as /billing/* above
    // (tenant.isolation ONLY, NOT subscription.guard) for the identical
    // reason: this is most needed exactly when the subscription has just
    // flipped to 'exhausted', and subscription.guard would 403 the very
    // request meant to fix that. See QuotaRequestController::store()'s
    // docblock.
    Route::middleware(['tenant.isolation', 'permission:manage-subscriptions'])
        ->post('/quota-requests/store', [QuotaRequestController::class, 'store']);

    // Dynamic Templates & Variables System — Profile/Account Settings'
    // "Client API Key" section. Gated by manage-developer-settings, the
    // same permission tier as the Developer Portal (ApiKeyController) —
    // regenerating an account's shared API secret is an administrative
    // action, not something the plain 'user' role should be able to do.
    //
    // Phase 5 P5-B -- module.guard:developer_api (the same gate the
    // Developer Portal's /developer/* routes use): an account whose
    // Developer API module is off can neither see nor mint this key.
    // Regenerating additionally needs an active subscription
    // (subscription.guard), like creating a key under /developer does.
    Route::middleware(['tenant.isolation', 'permission:manage-developer-settings', 'api.key.access'])->prefix('account/api-key')->group(function () {
        Route::get('/', [ClientApiKeyController::class, 'show']);
        // The one server IP allowed to send with this account's keys (first save free, then the 14-day / paid rules).
        Route::put('/server-ip', [ClientApiKeyController::class, 'setServerIp']);
        Route::post('/regenerate', [ClientApiKeyController::class, 'regenerate'])->middleware('subscription.guard');
    });

    // ==========================================================================
    // ARCHITECTURE ENFORCER — Mandatory Module Gating Rule (added this session,
    // applies going forward; see the disclosed note below about existing routes).
    //
    // Every NEW route/sub-route added inside this tenant-authenticated group
    // MUST be reachable only when the tenant's own `allowed_modules` toggle
    // permits it — never as a permission-only-gated, globally-exposed
    // feature. Concretely, when adding a route here:
    //   1. Wrap it (or its group) in `module.guard:<slug>` — see
    //      `module.guard:chatbot` / `module.guard:meta_ads` /
    //      `module.guard:social_accounts` below for the pattern — using a
    //      real slug from `Account::MODULES` (never invent one; check that
    //      constant first).
    //   2. Give the matching frontend nav item the SAME slug via
    //      `requiresModule` (AppLayout.tsx) and the SAME slug via `module`
    //      on its `<ProtectedRoute>` (App.tsx) — sidebar visibility, the
    //      route guard, and the API itself must all agree, or a module
    //      "disabled" for a tenant is disabled in name only. This is the
    //      exact class of bug fixed twice this session (Social Suite nav
    //      items missing `requiresModule`; Dashboard widgets checking only
    //      `module_assignment`/permission, never `hasModule()`).
    //
    // [Disclosed, not silently fixed here]: this rule is NOT retroactively
    // applied to every existing route below. Several already ship without
    // `module.guard` — e.g. `permission:manage-subscriptions` (billing,
    // ~line 146), `permission:manage-team` (team, ~line 400),
    // `permission:view-analytics` (analytics, ~line 432) — by an earlier,
    // separate design decision that relies on the FRONTEND's own
    // `requiresModule`/`module` gates as the only enforcement layer, not a
    // backend one. That is a real, pre-existing inconsistency with the rule
    // above, not something this change silently papered over — retrofitting
    // `module.guard` onto every one of those routes is a larger, separately
    // scoped change (broader blast radius, real regression risk) than this
    // session's request covers. Flag it explicitly if you want that done.
    // ==========================================================================
    // Paid module add-ons (for example Custom Contact Groups). A client requests one;
    // a Super Admin or an agent approves it, invoices it, and records the payment.
    // Outside subscription.guard: a lapsed client must still be able to ask and pay.
    Route::middleware(['tenant.isolation', 'permission:manage-subscriptions'])->prefix('module-addons')->group(function () {
        Route::get('/', [ModuleAddonController::class, 'index']);
        Route::get('/history', [ModuleAddonController::class, 'history']);
        Route::post('/request', [ModuleAddonController::class, 'request']);
        Route::post('/invoices/{id}/pay', [ModuleAddonController::class, 'payInvoice'])->whereNumber('id');
        Route::post('/{id}/cancel', [ModuleAddonController::class, 'cancel'])->whereNumber('id');
        Route::patch('/{id}', [ModuleAddonController::class, 'update'])->whereNumber('id');
    });
    // Offers (price, term, units, on sale) are shown to everyone who can act on requests.
    // Only a Super Admin changes them; a change applies to new requests, not to issued invoices.
    Route::middleware(['role:super_admin|agent'])->get('/admin/module-offers', [ModuleAddonController::class, 'offers']);
    Route::middleware(['role:super_admin'])->put('/admin/module-offers/{module}', [ModuleAddonController::class, 'updateOffer']);
    Route::middleware(['role:super_admin'])->put('/admin/module-offers/{module}/tiers', [ModuleAddonController::class, 'updateTiers']);

    // Website Content (public marketing site sections + contact-form inbox).
    Route::middleware(['role:super_admin'])->group(function () {
        Route::get('/admin/operations', [OperationsController::class, 'index']);
        Route::put('/admin/operations/costs/{id}', [OperationsController::class, 'cost'])->whereNumber('id');
        Route::post('/admin/operations/commissions/{id}', [OperationsController::class, 'review'])->whereNumber('id');
        Route::get('/admin/site-content', [SiteContentController::class, 'index']);
        Route::put('/admin/site-content/{key}', [SiteContentController::class, 'update']);
        Route::delete('/admin/site-content/{key}', [SiteContentController::class, 'reset']);
        Route::get('/admin/contact-messages', [SiteContentController::class, 'messages']);
        Route::patch('/admin/contact-messages/{id}', [SiteContentController::class, 'updateMessage'])->whereNumber('id');
    });
    Route::middleware(['role:super_admin|agent'])->prefix('admin/module-addons')->group(function () {
        Route::get('/pending', [ModuleAddonController::class, 'pending']);
        Route::get('/history', [ModuleAddonController::class, 'history']);
        Route::post('/{id}/approve', [ModuleAddonController::class, 'approve'])->whereNumber('id');
        Route::post('/{id}/reject', [ModuleAddonController::class, 'reject'])->whereNumber('id');
        Route::post('/{id}/cancel', [ModuleAddonController::class, 'cancel'])->whereNumber('id');
        Route::patch('/{id}', [ModuleAddonController::class, 'update'])->whereNumber('id');
        Route::post('/{id}/record-payment', [ModuleAddonController::class, 'recordPayment'])->whereNumber('id');
    });

    // Manual payment for an add-on invoice (no payment gateway is configured yet).
    // Super Admin, or an Agent acting on its own client. Deliberately OUTSIDE
    // subscription.guard: that guard checks the ACTOR's own subscription, and an
    // Agent's own account has none, which would block every payment it records.
    // The rules (own client, self-signup, amount, duplicates) are in
    // WhatsAppAddonService::assertCanRecord and validatedDetails.
    Route::middleware(['tenant.isolation', 'role:super_admin|agent'])
        ->post('/admin/whatsapp/addon-invoices/{id}/record-payment', [WhatsAppAddonController::class, 'recordPayment'])
        ->whereNumber('id');
    Route::middleware(['tenant.isolation', 'role:super_admin|agent'])
        ->get('/admin/whatsapp/addon-invoices/pending', [WhatsAppAddonController::class, 'pending']);
    // The extra WhatsApp number price: the Super Admin changes it; invoices already issued keep theirs.
    Route::middleware(['role:super_admin'])->put('/admin/whatsapp/addon-price', [WhatsAppAddonController::class, 'updatePrice']);
    // Custom plan requests ("Contact sales"): the Super Admin's queue.
    Route::middleware(['role:super_admin'])->get('/admin/custom-plan-requests', [\App\Http\Controllers\Api\CustomPlanRequestController::class, 'index']);
    Route::middleware(['role:super_admin'])->patch('/admin/custom-plan-requests/{id}', [\App\Http\Controllers\Api\CustomPlanRequestController::class, 'update'])->whereNumber('id');
    // Website visitor analytics: who visited the public website, from where, which pages and for how long.
    // WhatsApp Embedded Signup with the platform's Meta app (2026-10-18): clients just "Connect with Facebook".
    Route::middleware(['role:super_admin'])->get('/admin/meta-whatsapp-signup', [MetaConfigController::class, 'platformSignup']);
    Route::middleware(['role:super_admin'])->put('/admin/meta-whatsapp-signup', [MetaConfigController::class, 'savePlatformSignup']);
    Route::middleware(['role:super_admin'])->get('/admin/site-analytics', [\App\Http\Controllers\Api\SiteAnalyticsController::class, 'report']);
    Route::middleware(['role:super_admin'])->get('/admin/site-analytics/visits', [\App\Http\Controllers\Api\SiteAnalyticsController::class, 'visits']);
    // Free daily AI credits (AiDailyAllowance): the header chip for the user's own account, and the
    // Super Admin's per-day setting for clients and agents.
    Route::get('/ai/credit-status', [\App\Http\Controllers\Api\AiCreditStatusController::class, 'status']);
    Route::middleware(['role:super_admin'])->get('/admin/ai/free-daily-credits', [\App\Http\Controllers\Api\AiCreditStatusController::class, 'settings']);
    Route::middleware(['role:super_admin'])->put('/admin/ai/free-daily-credits', [\App\Http\Controllers\Api\AiCreditStatusController::class, 'saveSettings']);
    // Message wallet (2026-10-17): per-message rates, free service messages, manual credit/debit.
    Route::middleware(['role:super_admin'])->prefix('admin/message-wallet')->group(function () {
        Route::get('/settings', [\App\Http\Controllers\Api\MessageWalletController::class, 'settings']);
        Route::put('/settings', [\App\Http\Controllers\Api\MessageWalletController::class, 'saveSettings']);
        Route::post('/accounts/{id}/adjust', [\App\Http\Controllers\Api\MessageWalletController::class, 'adjust'])->whereNumber('id');
    });
    // Number change requests: a Super Admin, or the agent for its own client, approves or rejects.
    Route::middleware(['tenant.isolation', 'role:super_admin|agent'])->prefix('admin/whatsapp/number-change-requests')->group(function () {
        Route::get('/', [WhatsAppNumberChangeController::class, 'pending']);
        Route::post('/{id}/approve', [WhatsAppNumberChangeController::class, 'approve'])->whereNumber('id');
        Route::post('/{id}/reject', [WhatsAppNumberChangeController::class, 'reject'])->whereNumber('id');
    });

    // Online payment for an add-on invoice (only when a gateway is configured). Outside
    // subscription.guard too: paying is how a lapsed subscription is renewed.
    Route::middleware(['tenant.isolation', 'permission:manage-subscriptions'])
        ->post('/whatsapp/addon-invoices/{id}/pay', [WhatsAppAddonController::class, 'pay'])
        ->whereNumber('id');

    // Pending invoices for a Super Admin (all) or an agent (its own clients), and the manual
    // payment record for any invoice. Outside subscription.guard, like the add-on payments.
    Route::middleware(['tenant.isolation', 'role:super_admin|agent'])->prefix('admin/billing')->group(function () {
        Route::get('/pending-invoices', [BillingPaymentController::class, 'pending']);
        Route::post('/invoices/{id}/record-payment', [BillingPaymentController::class, 'recordPayment'])->whereNumber('id');
    });

    Route::middleware(['tenant.isolation', 'subscription.guard'])->group(function () {
        Route::middleware('permission:manage-roles')->group(function () {
            Route::get('/roles', [RoleController::class, 'index']);

            // P0 Security Fix (2026-09-16) — [Bugfix, disclosed, root
            // cause]: Spatie roles are GLOBAL (config/permission.php has
            // no 'teams' scoping), but 'manage-roles' is a normal
            // permission that RolePermissionSeeder also grants to the
            // 'admin' role (Client Admin's own account-management
            // permission set) — not just 'super_admin'. Since
            // RoleController::store()/update() call $role->syncPermissions()
            // directly on Role rows shared platform-wide, any Client
            // Admin holding 'admin' could previously rename or
            // re-permission GLOBAL roles like 'admin'/'user' themselves
            // (every tenant's Admin/User roles at once), a cross-tenant
            // privilege-escalation path — permission:manage-roles alone
            // was never a sufficient gate for a global mutation, only for
            // a per-tenant one. `role:super_admin` is this codebase's own
            // existing, established mechanism for exactly this class of
            // platform-global-only endpoint (already used identically for
            // GET /admin/whatsapp/devices and the /admin/whatsapp/self-device/*
            // group below) — reused here rather than inventing a new
            // authorization path. Layered ON TOP of the existing
            // permission:manage-roles gate above (not replacing it) so
            // both must pass; Super Admin already holds 'manage-roles'
            // (RolePermissionSeeder's PERMISSIONS constant) AND is exempt
            // from every permission/role check anyway via
            // AuthServiceProvider's Gate::before() bypass, so this is a
            // pure narrowing for every other role with zero behavior
            // change for Super Admin. GET /roles (read-only, listing
            // roles+permissions) is deliberately left on
            // permission:manage-roles alone — the audit finding and this
            // fix's scope are about MUTATING global role definitions, not
            // about who can view them.
            Route::middleware('role:super_admin')->group(function () {
                Route::post('/roles', [RoleController::class, 'store']);
                Route::put('/roles/{id}', [RoleController::class, 'update']);
            });
        });

        // Module 4: WhatsApp (QR engine) session management — bridges to
        // qr-engine-service. account_id is resolved from the authenticated
        // user server-side; never accepted from the client.
        Route::middleware('module.guard:whatsapp_setup')->prefix('whatsapp')->group(function () {
            Route::get('/status', [WhatsAppController::class, 'status']);
            Route::get('/numbers', [WhatsAppNumberController::class, 'index']);

            // QA fixes (2026-10-14) — the WhatsApp inbox: customers' conversations and replies.
            Route::middleware(['permission:send-messages', 'module.guard:send_alert'])->prefix('inbox')->group(function () {
                Route::get('/threads', [\App\Http\Controllers\Api\WhatsAppInboxController::class, 'threads']);
                Route::get('/threads/{id}/messages', [\App\Http\Controllers\Api\WhatsAppInboxController::class, 'messages'])->whereNumber('id');
                Route::post('/threads/{id}/reply', [\App\Http\Controllers\Api\WhatsAppInboxController::class, 'reply'])->whereNumber('id');
                Route::post('/threads/{id}/resolve-handover', [\App\Http\Controllers\Api\WhatsAppInboxController::class, 'resolveHandover'])->whereNumber('id');
            });
            Route::get('/numbers/change-requests', [WhatsAppNumberChangeController::class, 'index']);

            // Connecting, disconnecting and changing numbers (QA fixes, 2026-10-14):
            // admin-level (manage-whatsapp-setup). Reading the status stays open, since
            // Send Notification shows it to everyone who sends.
            Route::middleware('permission:manage-whatsapp-setup')->group(function () {
                Route::post('/start-session', [WhatsAppController::class, 'startSession']);
                Route::post('/logout', [WhatsAppController::class, 'logout']);

                // WhatsApp number slots: the included number plus paid add-ons.
                // Uniqueness and the lock rules live in WhatsAppNumberService.
                Route::post('/numbers', [WhatsAppNumberController::class, 'store']);
                // Self-service number change on a disconnected slot -- no approval needed.
                Route::put('/numbers/{id}', [WhatsAppNumberController::class, 'update'])->whereNumber('id');
                Route::put('/numbers/{id}/default', [WhatsAppNumberController::class, 'setDefault'])->whereNumber('id');
                Route::put('/numbers/{id}/label', [WhatsAppNumberController::class, 'rename'])->whereNumber('id');
                Route::delete('/numbers/{id}', [WhatsAppNumberController::class, 'destroy'])->whereNumber('id');
                // A slot holding a wrongly entered number: the client asks for a change; a Super Admin or agent decides.
                Route::post('/numbers/{id}/change-requests', [WhatsAppNumberChangeController::class, 'store'])->whereNumber('id');
            });

            // Paid extra numbers (one-month term each). Buying and cancelling need the
            // same permission as the rest of billing.
            Route::get('/numbers/addon-price', [WhatsAppAddonController::class, 'price']);
            Route::middleware('permission:manage-subscriptions')->group(function () {
                Route::post('/numbers/purchase', [WhatsAppAddonController::class, 'purchase']);
                Route::delete('/addon-invoices/{id}', [WhatsAppAddonController::class, 'cancel'])->whereNumber('id');
            });
        });


        // Module 5: Meta Cloud API credential vault. Admin-only (not
        // manage-accounts) — this is per-tenant configuration, distinct
        // from platform-level account provisioning.
        // QA fixes (2026-10-14): the Super Admin and an agent may set up Meta for a selected
        // client (it was the client admin only); same manage-whatsapp-setup permission.
        Route::middleware(['permission:manage-whatsapp-setup', 'module.guard:whatsapp_setup'])->prefix('whatsapp/meta-config')->group(function () {
            Route::get('/', [MetaConfigController::class, 'show']);
            Route::post('/', [MetaConfigController::class, 'store']);
            Route::delete('/', [MetaConfigController::class, 'disconnect']);
            Route::post('/test-connection', [MetaConfigController::class, 'testConnection']);

            // Phase 1 — Meta Channel Creation / Embedded Signup (per-tenant
            // Meta App model). app-credentials = step 1 (paste the
            // tenant's own App ID/Secret/Config ID); oauth/start = step 2
            // (hand the frontend what FB.login() needs); oauth/exchange =
            // step 3 (code -> token, webhook subscribe, number register,
            // persist). See the roadmap doc's Phase 1 section.
            Route::get('/app-credentials', [MetaConfigController::class, 'appCredentials']);
            Route::post('/app-credentials', [MetaConfigController::class, 'saveAppCredentials']);
            Route::get('/oauth/start', [MetaConfigController::class, 'oauthStart']);
            Route::post('/oauth/exchange', [MetaConfigController::class, 'oauthExchange']);
            // 2026-10-20 — "Connect with Facebook" as a Facebook login (before Tech Provider approval).
            Route::post('/oauth/login/accounts', [\App\Http\Controllers\Api\MetaLoginConnectController::class, 'accounts'])->middleware('throttle:20,1');
            Route::post('/oauth/login/connect', [\App\Http\Controllers\Api\MetaLoginConnectController::class, 'connect'])->middleware('throttle:20,1');
        });

        // Module 9: Developer Portal — API key management + outbound webhook
        // subscriptions. One shared permission (manage-developer-settings)
        // since the frontend presents both as tabs of a single page.
        Route::middleware(['permission:manage-developer-settings', 'module.guard:developer_api'])->prefix('developer')->group(function () {
            Route::get('/api-keys', [ApiKeyController::class, 'index']);
            Route::post('/api-keys', [ApiKeyController::class, 'store']);
            Route::delete('/api-keys/{id}', [ApiKeyController::class, 'destroy']);
            // Developer API Platform for WhatsApp Group Creation & Unified
            // Messaging -- backfills/rotates an existing key's dual-factor
            // secret without touching its key_hash (see
            // ApiKeyController::regenerateSecret()'s own docblock).
            Route::post('/api-keys/{id}/regenerate-secret', [ApiKeyController::class, 'regenerateSecret']);

            // Public API authorized-server binding (buyer side). There is deliberately NO endpoint here that edits
            // an active binding: moving servers is a request that a Super Admin decides (admin/api-access below).
            Route::get('/api-keys/{id}/server-binding', [ApiKeyController::class, 'serverBinding']);
            Route::post('/api-keys/{id}/server-binding', [ApiKeyController::class, 'registerServer']);
            Route::post('/api-keys/{id}/installation-credential', [ApiKeyController::class, 'installationCredential']);
            Route::post('/api-keys/{id}/server-change-requests', [ApiKeyController::class, 'requestServerChange']);

            Route::get('/webhooks', [WebhookSubscriptionController::class, 'index']);
            Route::post('/webhooks', [WebhookSubscriptionController::class, 'store']);
            Route::delete('/webhooks/{id}', [WebhookSubscriptionController::class, 'destroy']);
            Route::post('/webhooks/{id}/test', [WebhookSubscriptionController::class, 'test']);
            Route::get('/webhooks/{id}/deliveries', [WebhookSubscriptionController::class, 'deliveries']);
        });

        // Module 10: Chatbot Rule Builder + execution logs. A dedicated
        // permission (manage-chatbot) rather than reusing
        // manage-developer-settings — see RolePermissionSeeder's docblock.
        // Client Admin Granular Permission Matrix — WhatsApp Module
        // (View/Create/Edit/Delete map 1:1 onto this controller's CRUD;
        // 'Send Messages' is gated separately below under /alerts, reusing
        // the existing send-messages permission — see
        // TeamController::MANAGED_PERMISSIONS' docblock). Each route below
        // accepts EITHER the pre-existing coarse 'manage-chatbot'
        // permission (so 'admin' — and any other role/user who already
        // held it — is completely unaffected by this change) OR the new
        // matching granular permission (so a user granted ONLY
        // 'whatsapp.view' via the new per-user matrix can view rules
        // without also being able to create/edit/delete them).
        // QA fixes (2026-10-14): module.guard:chatbot — a plan without the chatbot (the
        // CRM-only plan) could manage rules through the API although its menu hid them.
        Route::prefix('chatbot')->middleware('module.guard:chatbot')->group(function () {
            Route::middleware('permission:manage-chatbot|whatsapp.view')->group(function () {
                Route::get('/rules', [ChatbotRuleController::class, 'index']);
                Route::get('/logs', [ChatbotLogController::class, 'index']);
            });
            Route::middleware('permission:manage-chatbot|whatsapp.create')->post('/rules', [ChatbotRuleController::class, 'store']);
            Route::middleware('permission:manage-chatbot|whatsapp.edit')->group(function () {
                Route::put('/rules/{id}', [ChatbotRuleController::class, 'update']);
                Route::post('/rules/{id}/toggle', [ChatbotRuleController::class, 'toggle']);
            });
            Route::middleware('permission:manage-chatbot|whatsapp.delete')->delete('/rules/{id}', [ChatbotRuleController::class, 'destroy']);
        });

        // Module 5 — No-Code WhatsApp Journey Builder. Reuses the SAME
        // manage-chatbot permission tier (+ the existing granular
        // whatsapp.view/create/edit/delete permissions already seeded
        // above) rather than introducing a new permission slug — a
        // Journey is, functionally, an advanced/multi-turn evolution of
        // the chatbot_rules feature this whole route group already
        // gates, and every role that can manage chatbot rules today
        // manages journeys too without any seeder change (avoiding
        // ANOTHER pending "re-run the seeder" manual step on top of the
        // two already-pending migrations — see this session's summary
        // report). Gated on the SAME 'chatbot' module slug for the same
        // reason.
        //
        // Phase 7 Task 1.5 — + capability.guard:journey_automation on EVERY
        // journey route (list/show/sessions, create, update/toggle/test,
        // cancel, delete): what the tenant's plan sold, the same
        // CAPABILITY_NOT_ENTITLED 403 as the CRM routes. The module guard,
        // the per-route permissions and the per-node entitlement check on
        // save (JourneyNodeAuthorizer) all still apply. Super Admin is
        // unchanged (the guard bypasses, as for every capability gate).
        Route::middleware(['module.guard:chatbot', 'capability.guard:journey_automation'])->prefix('whatsapp/flows')->group(function () {
            Route::middleware('permission:manage-chatbot|whatsapp.view')->group(function () {
                Route::get('/', [WhatsAppFlowController::class, 'index']);
                Route::get('/{id}', [WhatsAppFlowController::class, 'show']);
                Route::get('/{id}/sessions', [WhatsAppFlowController::class, 'sessions']);
                // Phase 7 Task 7 — one run's state, retry position and execution history.
                Route::get('/{id}/sessions/{sessionId}', [WhatsAppFlowController::class, 'sessionDetail'])->whereNumber(['id', 'sessionId']);
                // Phase 7 Task 2 — immutable journey versions.
                Route::get('/{id}/versions', [WhatsAppFlowController::class, 'versions'])->whereNumber('id');
                Route::get('/{id}/versions/{versionId}', [WhatsAppFlowController::class, 'showVersion'])->whereNumber(['id', 'versionId']);
            });
            Route::middleware('permission:manage-chatbot|whatsapp.create')->post('/', [WhatsAppFlowController::class, 'store']);
            // Phase 8 Task 14 — "Generate with AI": returns a DRAFT graph only, never saves a WhatsAppFlow row. Same permission tier as store().
            Route::middleware('permission:manage-chatbot|whatsapp.create')->post('/ai-generate', [AIJourneyController::class, 'generate']);
            Route::middleware('permission:manage-chatbot|whatsapp.edit')->group(function () {
                Route::put('/{id}', [WhatsAppFlowController::class, 'update']);
                Route::post('/{id}/toggle', [WhatsAppFlowController::class, 'toggle']);
                Route::post('/{id}/test', [WhatsAppFlowController::class, 'test']);
                // QA fixes (2026-10-14): start the journey for a customer's number (no incoming message needed).
                Route::post('/{id}/start', [WhatsAppFlowController::class, 'start'])->whereNumber('id');
                // Phase 7 Task 1 — stop one open (awaiting-reply or delayed) run.
                Route::post('/{id}/sessions/{sessionId}/cancel', [WhatsAppFlowController::class, 'cancelSession']);
                Route::post('/{id}/versions/{versionId}/publish', [WhatsAppFlowController::class, 'publishVersion'])->whereNumber(['id', 'versionId']);
            });
            Route::middleware('permission:manage-chatbot|whatsapp.delete')->delete('/{id}', [WhatsAppFlowController::class, 'destroy']);
        });

        // Phase 8 Task 15 — "Manage All APIs": a named, reusable API
        // connection an `api` node references by id instead of re-entering
        // its endpoint/credentials per node. Same module/capability/
        // permission tiers as the Journey Builder itself — see
        // JourneyApiConnectionController's docblock.
        Route::middleware(['module.guard:chatbot', 'capability.guard:journey_automation'])->prefix('whatsapp/api-connections')->group(function () {
            Route::middleware('permission:manage-chatbot|whatsapp.view')->get('/', [JourneyApiConnectionController::class, 'index']);
            Route::middleware('permission:manage-chatbot|whatsapp.create')->post('/', [JourneyApiConnectionController::class, 'store']);
            Route::middleware('permission:manage-chatbot|whatsapp.edit')->put('/{id}', [JourneyApiConnectionController::class, 'update']);
            Route::middleware('permission:manage-chatbot|whatsapp.delete')->delete('/{id}', [JourneyApiConnectionController::class, 'destroy']);
            // Live API tester (2026-10-18): send a request, see the real response. Public addresses only (OutboundUrlGuard).
            Route::middleware(['permission:manage-chatbot|whatsapp.edit', 'throttle:30,1'])->post('/test', [\App\Http\Controllers\Api\JourneyApiTesterController::class, 'send']);
        });

        // Global journey variables (2026-10-18): declared once, offered in every journey. Journey Builder gates.
        Route::middleware(['module.guard:chatbot', 'capability.guard:journey_automation'])->prefix('whatsapp/global-variables')->group(function () {
            Route::middleware('permission:manage-chatbot|whatsapp.view')->get('/', [\App\Http\Controllers\Api\JourneyGlobalVariableController::class, 'index']);
            Route::middleware('permission:manage-chatbot|whatsapp.edit')->put('/', [\App\Http\Controllers\Api\JourneyGlobalVariableController::class, 'replace']);
        });

        // Meta WhatsApp Flows -- in-chat forms (2026-10-18). Same gates as the Journey Builder; the
        // controller also requires a Meta-engine plan (MetaFlowController::metaAccount).
        Route::middleware(['module.guard:chatbot', 'capability.guard:journey_automation'])->prefix('whatsapp/meta-flows')->group(function () {
            $c = \App\Http\Controllers\Api\MetaFlowController::class;
            Route::middleware('permission:manage-chatbot|whatsapp.view')->get('/', [$c, 'index']);
            Route::middleware('permission:manage-chatbot|whatsapp.create')->post('/', [$c, 'store']);
            Route::middleware(['permission:manage-chatbot|whatsapp.create', 'throttle:20,1'])->post('/ai-generate', [$c, 'generate']);
            Route::middleware('permission:manage-chatbot|whatsapp.view')->get('/{id}', [$c, 'show'])->whereNumber('id');
            Route::middleware('permission:manage-chatbot|whatsapp.edit')->put('/{id}', [$c, 'update'])->whereNumber('id');
            Route::middleware('permission:manage-chatbot|whatsapp.delete')->delete('/{id}', [$c, 'destroy'])->whereNumber('id');
            Route::middleware('permission:manage-chatbot|whatsapp.edit')->post('/{id}/sync', [$c, 'sync'])->whereNumber('id');
            Route::middleware('permission:manage-chatbot|whatsapp.edit')->post('/{id}/publish', [$c, 'publish'])->whereNumber('id');
            Route::middleware('permission:manage-chatbot|whatsapp.view')->get('/{id}/preview', [$c, 'preview'])->whereNumber('id');
            Route::middleware('permission:manage-chatbot|whatsapp.create')->post('/{id}/clone', [$c, 'clone'])->whereNumber('id');
        });

        // Phase 8 Task 9 — Knowledge Base foundation (retrieval for the future
        // Journey `rag` node). Route gate: the Journey/chatbot permission tier;
        // the controller additionally runs AiAuthorizer::forRequest('chatbot',
        // 'manage-chatbot') on the TARGET account (module, permission, account,
        // subscription and the `ai` capability — no Super Admin entitlement
        // bypass), exactly like the Ad Copywriter. No new capability/module.
        Route::middleware('permission:manage-chatbot')->prefix('knowledge-bases')->group(function () {
            Route::get('/', [KnowledgeBaseController::class, 'index']);
            Route::post('/', [KnowledgeBaseController::class, 'store']);
            Route::get('/{knowledgeBase}', [KnowledgeBaseController::class, 'show']);
            Route::delete('/{knowledgeBase}', [KnowledgeBaseController::class, 'destroy']);
            Route::get('/{knowledgeBase}/documents', [KnowledgeBaseController::class, 'documents']);
            Route::post('/{knowledgeBase}/documents', [KnowledgeBaseController::class, 'storeDocument']);
            Route::get('/{knowledgeBase}/documents/{document}', [KnowledgeBaseController::class, 'showDocument']);
            Route::post('/{knowledgeBase}/documents/{document}/reprocess', [KnowledgeBaseController::class, 'reprocessDocument']);
            Route::delete('/{knowledgeBase}/documents/{document}', [KnowledgeBaseController::class, 'destroyDocument']);
            Route::post('/{knowledgeBase}/search', [KnowledgeBaseController::class, 'search']);
        });

        // Phase 8 Task 11 — AI Agent Registry (account-scoped). Same gate as the
        // knowledge bases: the Journey/chatbot permission tier on the route and
        // AiAuthorizer::forRequest('chatbot', 'manage-chatbot') on the TARGET
        // account in the controller (no Super Admin entitlement bypass). No new
        // capability/module/permission; tool grants are checked per tool.
        Route::middleware('permission:manage-chatbot')->prefix('ai-agents')->group(function () {
            Route::get('/', [AiAgentController::class, 'index']);
            Route::get('/tools', [AiAgentController::class, 'tools']);
            Route::post('/', [AiAgentController::class, 'store']);
            Route::get('/{agent}', [AiAgentController::class, 'show']);
            Route::put('/{agent}', [AiAgentController::class, 'update']);
            Route::post('/{agent}/enable', [AiAgentController::class, 'enable']);
            Route::post('/{agent}/disable', [AiAgentController::class, 'disable']);
            Route::get('/{agent}/versions', [AiAgentController::class, 'versions']);
            Route::delete('/{agent}', [AiAgentController::class, 'destroy']);
        });

        // Social Media Marketing & Meta Ads Automation Expansion (Phase 1).
        // Gated the same tier as chatbot/team above: an active-subscription
        // admin-console feature. redirect()/index()/bind()/destroy() all
        // resolve the tenant via ResolvesTenantAccount, same as every other
        // route in this group.
        //
        // Phase 9 Task 1 — provider-agnostic foundation: the connection routes
        // now also require the `social_accounts` module (as Organic Posts
        // already did) and the existing `social` capability (seeded, bundled
        // in every baseline plan, editable per plan) — no new capability.
        // SocialAuthController additionally checks the TARGET account on
        // every connect step (these guards bypass a Super Admin).
        Route::middleware(['permission:manage-social-accounts', 'module.guard:social_accounts', 'capability.guard:social', 'target.account:social_accounts,social'])->prefix('social')->group(function () {
            Route::get('/providers', [SocialAuthController::class, 'providers']);
            Route::get('/accounts', [SocialAuthController::class, 'index']);
            Route::delete('/accounts/{id}', [SocialAuthController::class, 'destroy'])->whereNumber('id');
            Route::post('/accounts/bind', [SocialAuthController::class, 'bind']);
            Route::post('/accounts/{id}/check', [SocialAuthController::class, 'check'])->whereNumber('id');
            Route::get('/oauth/{provider}/redirect', [SocialAuthController::class, 'redirect']);
            Route::get('/oauth/{provider}/result/{nonce}', [SocialAuthController::class, 'result']);
            // Ads Phase C — create a Meta ad account inside the open connect attempt.
            Route::get('/oauth/meta/businesses', [\App\Http\Controllers\Api\MetaAdAccountController::class, 'businesses']);
            Route::middleware('throttle:10,1')->post('/oauth/meta/ad-accounts', [\App\Http\Controllers\Api\MetaAdAccountController::class, 'store']);
        });

        // Phase 11 Task 1 — Industry Modules foundation (read-only). See config/industries.php and
        // App\Services\Industry\IndustryAuthorizer. No target.account here on purpose: a Super Admin must
        // pick a client (422) — the Platform-account fallback is a Social/Ads-only owner decision.
        Route::get('/industries', [IndustryController::class, 'catalog']);
        Route::middleware('permission:view-industry-modules')->prefix('industry')->group(function () {
            Route::get('/context', [IndustryController::class, 'context']);
            Route::middleware('industry.guard')->get('/{industry}/modules', [IndustryController::class, 'modules']);
        });

        // Phase 11 Task 2 — Education foundation. NO route-level `permission:` here: IndustryAuthorizer (via
        // industry.guard) is the single decision — industry assigned, industry_modules module, industry_education
        // capability, subscription (writes), and view-education (reads) / manage-education (writes).
        // Students and Classes/Batches are separate registry modules, so each group names its own.
        Route::prefix('industry/education')->group(function () {
            Route::middleware('industry.guard:education,students')->prefix('students')->group(function () {
                // 2026-10-19 — import students (and parents, batches) from a CSV file.
                Route::get('/import-template', [\App\Http\Controllers\Api\Industry\EducationStudentImportController::class, 'template']);
                Route::post('/import', [\App\Http\Controllers\Api\Industry\EducationStudentImportController::class, 'import'])->middleware('throttle:10,1');
                // 2026-12-02 — CSV / Excel of the list with its filters.
                Route::get('/export', [EducationStudentController::class, 'export'])->middleware('throttle:20,1');
                Route::get('/', [EducationStudentController::class, 'index']);
                Route::post('/', [EducationStudentController::class, 'store']);
                Route::get('/{id}', [EducationStudentController::class, 'show'])->whereNumber('id');
                Route::patch('/{id}', [EducationStudentController::class, 'update'])->whereNumber('id');
                Route::post('/{id}/guardians', [EducationStudentController::class, 'addGuardian'])->whereNumber('id');
                Route::delete('/{id}/guardians/{linkId}', [EducationStudentController::class, 'removeGuardian'])->whereNumber(['id', 'linkId']);
                Route::put('/{id}/groups', [EducationStudentController::class, 'syncGroups'])->whereNumber('id');
            });
            // 2026-12-02 — admission enquiries (CRM leads marked education_enquiry) and Admit (enquiry → student).
            Route::middleware('industry.guard:education,students')->prefix('enquiries')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\Industry\EducationEnquiryController::class, 'index']);
                Route::get('/export', [\App\Http\Controllers\Api\Industry\EducationEnquiryController::class, 'export'])->middleware('throttle:20,1');
                Route::post('/', [\App\Http\Controllers\Api\Industry\EducationEnquiryController::class, 'store'])->middleware('throttle:30,1');
                Route::post('/{id}/admit', [\App\Http\Controllers\Api\Industry\EducationEnquiryController::class, 'admit'])->whereNumber('id');
                Route::post('/{id}/status', [\App\Http\Controllers\Api\Industry\EducationEnquiryController::class, 'status'])->whereNumber('id');
            });
            // 2026-12-02 — institute type (Batch / Class / Course wording) and UPI details for the parents' fee page.
            Route::middleware('industry.guard:education,students')->prefix('settings')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\Industry\EducationSettingsController::class, 'show']);
                Route::put('/', [\App\Http\Controllers\Api\Industry\EducationSettingsController::class, 'update']);
            });
            Route::middleware('industry.guard:education,batches')->prefix('groups')->group(function () {
                Route::get('/', [EducationGroupController::class, 'index']);
                Route::post('/', [EducationGroupController::class, 'store']);
                Route::get('/{id}', [EducationGroupController::class, 'show'])->whereNumber('id');
                Route::patch('/{id}', [EducationGroupController::class, 'update'])->whereNumber('id');
                // 2026-12-02 — year-end promotion and the weekly timetable.
                Route::post('/{id}/promote', [EducationGroupController::class, 'promote'])->whereNumber('id');
                Route::get('/{id}/timetable', [\App\Http\Controllers\Api\Industry\EducationTimetableController::class, 'show'])->whereNumber('id');
                Route::put('/{id}/timetable', [\App\Http\Controllers\Api\Industry\EducationTimetableController::class, 'save'])->whereNumber('id');
            });
            // Sending the timetable is a WhatsApp message to the class: the announcements module decides.
            Route::middleware('industry.guard:education,announcements')->group(function () {
                Route::post('/groups/{id}/timetable/send', [\App\Http\Controllers\Api\Industry\EducationTimetableController::class, 'send'])->whereNumber('id')->middleware('throttle:10,1');
            });
            // Phase 11 Task 3 — attendance is its own registry module (same permissions: view-education / manage-education).
            Route::middleware('industry.guard:education,attendance')->group(function () {
                Route::get('/groups/{id}/attendance', [EducationAttendanceController::class, 'sheet'])->whereNumber('id');
                Route::put('/groups/{id}/attendance', [EducationAttendanceController::class, 'save'])->whereNumber('id');
                Route::get('/groups/{id}/attendance/export', [EducationAttendanceController::class, 'export'])->whereNumber('id')->middleware('throttle:20,1');
                Route::get('/students/{id}/attendance', [EducationAttendanceController::class, 'studentHistory'])->whereNumber('id');
            });

            // Phase 11 Task 4 — fees: the Education adapter over the generic collections core. Same permissions
            // (view-education / manage-education); the `fees` module also requires the `billing_collections` capability.
            Route::middleware('industry.guard:education,fees')->group(function () {
                Route::get('/fee-items', [EducationFeeController::class, 'items']);
                Route::post('/fee-items', [EducationFeeController::class, 'storeItem']);
                Route::get('/fee-items/{id}', [EducationFeeController::class, 'showItem'])->whereNumber('id');
                Route::patch('/fee-items/{id}', [EducationFeeController::class, 'updateItem'])->whereNumber('id');
                Route::get('/students/{id}/fees', [EducationFeeController::class, 'studentFees'])->whereNumber('id');
                Route::post('/students/{id}/fees', [EducationFeeController::class, 'assign'])->whereNumber('id');
                Route::put('/students/{id}/fees/{feeId}', [EducationFeeController::class, 'updateAssignment'])->whereNumber(['id', 'feeId']);
                Route::post('/students/{id}/fees/{feeId}/payments', [EducationFeeController::class, 'pay'])->whereNumber(['id', 'feeId']);
                Route::post('/students/{id}/fees/{feeId}/cancel', [EducationFeeController::class, 'cancel'])->whereNumber(['id', 'feeId']);
                Route::post('/students/{id}/fees/{feeId}/reinstate', [EducationFeeController::class, 'reinstate'])->whereNumber(['id', 'feeId']);
                Route::get('/students/{id}/fee-payments', [EducationFeeController::class, 'studentPayments'])->whereNumber('id');
                Route::get('/fee-payments', [EducationFeeController::class, 'payments']);
                // 2026-12-02 — CSV / Excel: every active charge with its balance, and the payments list.
                Route::get('/fee-dues/export', [EducationFeeController::class, 'exportDues'])->middleware('throttle:20,1');
                Route::get('/fee-payments/export', [EducationFeeController::class, 'exportPayments'])->middleware('throttle:20,1');
            });

            // 2026-10-19 — tests & results, and WhatsApp alerts to parents (own registry modules).
            Route::middleware('industry.guard:education,exams')->prefix('exams')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\Industry\EducationExamController::class, 'index']);
                Route::post('/', [\App\Http\Controllers\Api\Industry\EducationExamController::class, 'store']);
                Route::patch('/{id}', [\App\Http\Controllers\Api\Industry\EducationExamController::class, 'update'])->whereNumber('id');
                Route::delete('/{id}', [\App\Http\Controllers\Api\Industry\EducationExamController::class, 'destroy'])->whereNumber('id');
                Route::get('/{id}/results', [\App\Http\Controllers\Api\Industry\EducationExamController::class, 'results'])->whereNumber('id');
                Route::put('/{id}/results', [\App\Http\Controllers\Api\Industry\EducationExamController::class, 'saveResults'])->whereNumber('id');
                Route::get('/{id}/results/export', [\App\Http\Controllers\Api\Industry\EducationExamController::class, 'exportResults'])->whereNumber('id')->middleware('throttle:20,1');
                Route::post('/{id}/send', [\App\Http\Controllers\Api\Industry\EducationExamController::class, 'send'])->whereNumber('id')->middleware('throttle:10,1');
            });
            Route::middleware('industry.guard:education,announcements')->prefix('announcements')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\Industry\EducationAnnouncementController::class, 'index']);
                Route::get('/groups', [\App\Http\Controllers\Api\Industry\EducationAnnouncementController::class, 'groups']);
                Route::post('/', [\App\Http\Controllers\Api\Industry\EducationAnnouncementController::class, 'store'])->middleware('throttle:20,1');
            });
            Route::middleware('industry.guard:education,alerts')->prefix('alerts')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\Industry\EducationAlertController::class, 'index']);
                Route::post('/report-now', [\App\Http\Controllers\Api\Industry\EducationAlertController::class, 'reportNow'])->middleware('throttle:5,1');
                Route::get('/settings', [\App\Http\Controllers\Api\Industry\EducationAlertController::class, 'settings']);
                Route::put('/settings', [\App\Http\Controllers\Api\Industry\EducationAlertController::class, 'saveSettings']);
            });
        });

        // Social Media Marketing & Meta Ads Automation Expansion (Phase 3).
        // Meta Ads Launcher & Auto-Budget Guard — separate permission tier
        // (launch-meta-ads) from manage-social-accounts above: connecting a
        // Page/Ad Account is asset administration, launching a real,
        // budget-spending campaign is a distinct, higher-stakes action a
        // Super Admin may want to grant separately. Seeded onto
        // social_marketer already in Phase 1's RolePermissionSeeder.
        // Client Management, User Creation, Multi-Role Permissions &
        // Feature Module Checklists refactor — explicit requirement:
        // block every /api/social/ads/* route for a client with the
        // 'meta_ads' module disabled. 'module.guard:meta_ads' runs
        // after permission:launch-meta-ads, inside the same
        // tenant.isolation/subscription.guard group both already sit
        // in. Disclosed, deliberately NOT extended to /social/ai/* (the
        // AI Copywriter embedded in this page's Launch Wizard) — the
        // spec named only /api/social/ads/*; see the audit report.
        // Client Admin Granular Permission Matrix — Social Ads Module
        // (View/Launch Ads/Edit Budget map 1:1 onto index/launch/
        // updateCplThreshold below; 'social_ads.delete_rules' has no
        // corresponding action here — AdCampaignController has no
        // delete-campaign endpoint — disclosed in
        // TeamController::MANAGED_PERMISSIONS' docblock and this
        // refactor's audit report; NOT invented here). pause/resume are
        // deliberately NOT covered by the new granular permissions (not
        // named in the spec's 4-item checklist) — they stay gated on
        // 'launch-meta-ads' alone, unchanged. module.guard:meta_ads stays
        // a group-level gate, applying to every action exactly as before.
        // Phase 9 Task 6 — target.account: a Super Admin acting on a selected client is
        // checked like that client's own users (active, route module, subscription for
        // writes) on every pre-Phase-9 Social group below; no capability is added.
        // Phase 10 Task 2 — Ads entitlement enforcement: the launcher now also
        // requires the `ads` capability (NOT `social`), for the tenant
        // (capability.guard:ads) and for a Super Admin's selected client
        // (target.account:meta_ads,ads). Reads stay allowed on an expired
        // subscription (subscription.guard / target.account), writes do not.
        Route::middleware(['module.guard:meta_ads', 'capability.guard:ads', 'target.account:meta_ads,ads'])->prefix('social/ads')->group(function () {
            Route::middleware('permission:launch-meta-ads|social_ads.view')->get('/', [AdCampaignController::class, 'index']);
            // Phase 10 Task 3 — Ads dashboard: stored campaign / spend / attribution data only, same read gates as the list.
            Route::middleware('permission:launch-meta-ads|social_ads.view')->get('/dashboard', [AdsDashboardController::class, 'show']);
            Route::middleware(['permission:launch-meta-ads|social_ads.launch', 'throttle:30,1'])->post('/dashboard/sync', [AdsDashboardController::class, 'sync']);
            Route::middleware(['permission:launch-meta-ads|social_ads.view', 'throttle:60,1'])->get('/delivery', [AdCampaignController::class, 'delivery']);
            // Owner request (2026-09-30): ad account currency / balance, and Meta location search for the launch form (reads).
            Route::middleware('permission:launch-meta-ads|social_ads.view')->get('/account', [AdCampaignController::class, 'account']);
            // 2026-12-13: the connected ad accounts and Pages the launch form lets the client choose from.
            Route::middleware('permission:launch-meta-ads|social_ads.launch')->get('/assets', [AdCampaignController::class, 'assets']);
            Route::middleware(['permission:launch-meta-ads|social_ads.launch', 'throttle:30,1'])->get('/creative-assets', [AdCampaignController::class, 'creativeAssets']);
            Route::middleware(['permission:launch-meta-ads|social_ads.launch', 'throttle:30,1'])->get('/page-setup', [AdCampaignController::class, 'pageSetup']);
            Route::middleware('permission:launch-meta-ads|social_ads.launch')->get('/locations', [AdCampaignController::class, 'locations'])->middleware('throttle:60,1');
            Route::middleware('permission:launch-meta-ads|social_ads.launch')->post('/reach-estimate', [AdCampaignController::class, 'reachEstimate'])->middleware('throttle:60,1');
            // 2026-12-02: detailed targeting search (interests, job titles, employers) and the ad account's pixels (reads).
            Route::middleware('permission:launch-meta-ads|social_ads.launch')->get('/targeting-search', [AdCampaignController::class, 'targetingSearch'])->middleware('throttle:60,1');
            Route::middleware('permission:launch-meta-ads|social_ads.launch')->get('/pixels', [AdCampaignController::class, 'pixels']);
            // QA fixes (2026-10-14): the Page's instant forms, for a lead-generation ad.
            Route::middleware(['permission:launch-meta-ads|social_ads.launch', 'throttle:20,1'])->get('/opportunities', \App\Http\Controllers\Api\AdOpportunitiesController::class);
            Route::middleware(['permission:launch-meta-ads|social_ads.launch', 'throttle:20,1'])->prefix('library')->group(function () {
                Route::get('/', [MetaLibraryController::class, 'index']);
                Route::post('/import', [MetaLibraryController::class, 'import']);
                Route::post('/studies', [MetaLibraryController::class, 'study']);
                Route::get('/studies/{id}', [MetaLibraryController::class, 'results'])->whereNumber('id');
            });
            Route::middleware('permission:launch-meta-ads|social_ads.launch')->get('/lead-forms', [AdCampaignController::class, 'leadForms']);
            Route::middleware(['permission:launch-meta-ads|social_ads.launch', 'throttle:10,1'])->post('/lead-forms', \App\Http\Controllers\Api\AdInstantFormController::class);
            Route::middleware('permission:launch-meta-ads|social_ads.launch')->post('/launch', [AdCampaignController::class, 'launch']);
            // 2026-12-13: drafts of the launch form, finished and launched later (same permission as launching).
            Route::middleware('permission:launch-meta-ads|social_ads.launch')->group(function () {
                Route::get('/drafts', [AdCampaignDraftController::class, 'index']);
                Route::get('/landing-pages', [AdLandingPageController::class, 'index']);
                Route::post('/landing-pages', [AdLandingPageController::class, 'store'])->middleware('throttle:20,1');
                Route::delete('/landing-pages/{id}', [AdLandingPageController::class, 'destroy'])->whereNumber('id')->middleware('throttle:30,1');
                Route::get('/drafts/{id}', [AdCampaignDraftController::class, 'show'])->where('id', '[0-9]{1,18}');
                Route::post('/drafts', [AdCampaignDraftController::class, 'store'])->middleware('throttle:60,1');
                Route::put('/drafts/{id}', [AdCampaignDraftController::class, 'update'])->where('id', '[0-9]{1,18}')->middleware('throttle:60,1');
                Route::delete('/drafts/{id}', [AdCampaignDraftController::class, 'destroy'])->where('id', '[0-9]{1,18}');
            });
            Route::middleware('permission:launch-meta-ads')->post('/{id}/pause', [AdCampaignController::class, 'pause'])->where('id', '[0-9]{1,18}');
            Route::middleware('permission:launch-meta-ads')->post('/{id}/resume', [AdCampaignController::class, 'resume'])->where('id', '[0-9]{1,18}');
            Route::middleware('permission:launch-meta-ads|social_ads.edit_budget')->patch('/{id}/cpl-threshold', [AdCampaignController::class, 'updateCplThreshold'])->where('id', '[0-9]{1,18}');
            Route::middleware('permission:launch-meta-ads|social_ads.edit_budget')->patch('/{id}/budget', [AdCampaignController::class, 'updateBudget'])->where('id', '[0-9]{1,18}');
        });

        // Social Media Marketing & Meta Ads Automation Expansion (Phase 4).
        // Ad Comment Auto-Responder — rule CRUD (CommentRulesPage).
        // Phase 10 Task 1 — Ads attribution foundation (read-only). Ads has its own
        // gates: meta_ads module + `ads` capability (NOT the `social` capability);
        // the controller re-checks the TARGET (SocialTargetGate::denialFor) and a
        // Super Admin must select a client (requireTargetAccount → 422).
        Route::middleware(['permission:launch-meta-ads|social_ads.view', 'module.guard:meta_ads', 'capability.guard:ads', 'target.account:meta_ads,ads'])->prefix('social/ads/attribution')->group(function () {
            Route::get('/', [AdAttributionController::class, 'index']);
            Route::get('/summary', [AdAttributionController::class, 'summary']);
        });

        Route::middleware(['permission:manage-comment-automation', 'module.guard:comment_automation', 'target.account:comment_automation'])->prefix('social/comment-rules')->group(function () {
            Route::get('/', [CommentAutomationRuleController::class, 'index']);
            Route::post('/', [CommentAutomationRuleController::class, 'store']);
            Route::put('/{id}', [CommentAutomationRuleController::class, 'update'])->whereNumber('id');
            Route::delete('/{id}', [CommentAutomationRuleController::class, 'destroy'])->whereNumber('id');
        });

        // Social Media Marketing & Meta Ads Automation Expansion (Phase 4).
        // Unified Social Inbox — gated on manage-social-leads (same tier
        // as the Instant Lead Bridge it surfaces alongside FB/IG DMs;
        // see SocialInboxController's docblock).
        Route::middleware(['permission:manage-social-leads', 'module.guard:social_inbox', 'target.account:social_inbox'])->prefix('social/inbox')->group(function () {
            Route::get('/threads', [SocialInboxController::class, 'threads']);
            Route::get('/threads/{id}/messages', [SocialInboxController::class, 'messages']);
            Route::post('/send', [SocialInboxController::class, 'send']);
        });

        // Social Media Marketing & Meta Ads Automation Expansion —
        // Final Phase. Instant Lead CRM — read-only list/detail over the
        // SAME Lead rows the Unified Social Inbox already surfaces as
        // synthetic 'lead:' threads (Phase 2's leads table). NOT part of
        // the literal Phase 1-4 spec text, but explicitly required by
        // this final phase's route/nav audit item 3 ("Instant Lead CRM
        // (/social/leads)") — no backend or frontend for it existed
        // before this. Same permission tier as the Inbox above
        // (manage-social-leads), since both surface the same underlying
        // data.
        Route::middleware(['permission:manage-social-leads', 'module.guard:lead_crm', 'target.account:lead_crm'])->prefix('social/leads')->group(function () {
            Route::get('/', [LeadController::class, 'index']);
            Route::middleware(['permission:send-messages', 'permission:manage-crm', 'permission:view-all-crm',
                'capability.guard:crm', 'throttle:30,1'])->group(function () {
                Route::post('/follow-up', [LeadController::class, 'followUp']);
                Route::get('/follow-ups', [LeadController::class, 'followUps']);
                Route::post('/follow-ups/{id}', [LeadController::class, 'controlFollowUp'])->whereNumber('id');
            });
            // 2026-12-02 (owner request): CSV / Excel of the list. Before /{id}, which has no whereNumber.
            Route::get('/export', [LeadController::class, 'export']);
            Route::get('/{id}', [LeadController::class, 'show'])->whereNumber('id');
            Route::post('/{id}/retry', [LeadController::class, 'retry'])->whereNumber('id')
                ->middleware(['permission:send-messages', 'throttle:10,1']);
        });

        /*
         * Phase 6 — CRM, Task 2. The CRM lead API (crm_leads/contacts,
         * created in Task 1). Entirely separate from /social/leads
         * directly above, which stays a read-only view over the existing
         * Meta/journey `leads` capture table — same word, different
         * domain, untouched by this phase.
         *
         * THREE GATES, each a different question, none redundant:
         *  - permission:manage-crm — RBAC: may this USER touch CRM data?
         *    Phase 6 Hardening (Issue 1) SPLIT THIS OUT of
         *    manage-social-leads, which these routes used in Task 2. A
         *    tenant's full CRM contact book is broader and more
         *    sensitive than a Meta Lead Ads capture list, and a Super
         *    Admin must be able to grant one without the other. The
         *    split changes the permission model only, not anyone's
         *    effective access: manage-crm is seeded onto exactly the
         *    roles that already held manage-social-leads (super_admin,
         *    admin, social_marketer) — see the
         *    add_manage_crm_permission migration.
         *    /api/social/leads directly above deliberately KEEPS
         *    manage-social-leads and is untouched by that split.
         *  - module.guard:lead_crm — the Super Admin's per-tenant toggle,
         *    mandatory for every new route in this group per the
         *    ARCHITECTURE ENFORCER rule above. 'lead_crm' is an existing
         *    Account::MODULES slug (no slug was invented) and is already
         *    what gates /social/leads.
         *  - capability.guard:crm — what the tenant's PLAN actually sold
         *    them (account_entitlements, via AccessControlService). A
         *    Super Admin can have the module on while the plan never
         *    included CRM; that must still be refused, and frontend route
         *    hiding is not a gate.
         * Order matches the chain the hardening brief specifies:
         * module -> permission -> capability, inside the group's own
         * tenant.isolation + subscription.guard.
         *
         * No /v1 prefix: /api/v1/* in this codebase is exclusively the
         * external, API-key-authenticated Developer API. These are
         * session-authenticated tenant-UI routes and belong here, the
         * same correction already recorded for /api/groups above.
         */
        /*
         * crm.target (post-Phase-6 fix) runs first: a Super Admin with no
         * client selected acts on their own platform CRM account, and a
         * Super Admin's target account must itself hold lead_crm + crm.
         * No-op for every other caller. See EnsureCrmTargetAccount.
         */
        Route::middleware(['crm.target', 'module.guard:lead_crm', 'permission:manage-crm', 'capability.guard:crm'])
            ->prefix('crm')
            ->group(function () {
                /*
                 * Task 9 — whereNumber() on every {id}: previously a
                 * non-numeric id (e.g. DELETE /crm/leads/bulk, which now
                 * sits beside a real /bulk/* prefix) reached an int-typed
                 * controller parameter and 500ed. It is now a plain 404.
                 */
                Route::prefix('leads')->group(function () {
                    Route::get('/', [CrmLeadController::class, 'index']);
                    Route::post('/', [CrmLeadController::class, 'store']);
                    // QA fixes (2026-10-14): leads from a CSV / Excel file.
                    // 2026-12-02 (owner request): + the sample file, the CSV / Excel export, and throttle:10,1 on import.
                    Route::post('/import', \App\Http\Controllers\Api\CrmLeadImportController::class)->middleware('throttle:10,1');
                    Route::get('/import-template', [\App\Http\Controllers\Api\CrmLeadImportController::class, 'template']);
                    Route::get('/export', [CrmLeadController::class, 'export']);
                    Route::get('/{id}', [CrmLeadController::class, 'show'])->whereNumber('id');
                    Route::match(['put', 'patch'], '/{id}', [CrmLeadController::class, 'update'])->whereNumber('id');
                    // Phase 10 Task 5 — manual conversion value for a converted, ad-attributed lead. CRM gates
                    // (this group) + the Ads permission here + the Ads entitlement of the target in the controller.
                    Route::middleware('permission:launch-meta-ads|social_ads.view')->group(function () {
                        Route::get('/{id}/conversion-value', [AdConversionValueController::class, 'show'])->whereNumber('id');
                        Route::patch('/{id}/conversion-value', [AdConversionValueController::class, 'update'])->whereNumber('id');
                    });
                    // Phase 6 Hardening (Issue 9). Never touches the
                    // Contact — see the controller action's docblock.
                    Route::delete('/{id}', [CrmLeadController::class, 'destroy'])->whereNumber('id');
                    /*
                     * Task 3 — explicit Contact reassignment. Its own
                     * action endpoint rather than a field on the update
                     * route above, so a general edit can never re-point a
                     * lead at another person by accident. Same three
                     * gates as every route in this group.
                     */
                    Route::patch('/{id}/contact', [CrmLeadController::class, 'reassignContact'])->whereNumber('id');
                    // Basic AI writing (2026-10-14): a WhatsApp follow-up draft from the lead's own details.
                    Route::post('/{id}/ai-follow-up', [\App\Http\Controllers\Api\AiWritingController::class, 'leadFollowUp'])->whereNumber('id')->middleware('throttle:20,1');
                    /*
                     * Task 4 — the explicit ownership action. Assign,
                     * reassign and unassign all land here; the general
                     * update route above keeps accepting
                     * assigned_user_id for existing clients, and both
                     * funnel through CrmLeadService::changeAssignee().
                     */
                    Route::patch('/{id}/assignee', [CrmLeadController::class, 'assignee'])->whereNumber('id');
                    /*
                     * Task 5 — the explicit lifecycle action. The
                     * general update route above keeps accepting
                     * `status` for existing clients, and both funnel
                     * through CrmLeadService's single status step.
                     */
                    Route::patch('/{id}/status', [CrmLeadController::class, 'status'])->whereNumber('id');
                    // CRM Sales Phase 1 — Convert Lead (idempotent) and Re-engage (a converted lead is final).
                    Route::post('/{id}/convert', [CrmLeadController::class, 'convert'])->whereNumber('id');
                    Route::post('/{id}/re-engage', [CrmLeadController::class, 'reEngage'])->whereNumber('id');

                    /*
                     * Phase 6 CRM Task 9 — bulk operations over up to
                     * CrmBulkLeadSelection::MAX_LEADS (100) leads: the four
                     * operations that exist individually, all or nothing,
                     * one transaction each. Same gates as this group; no
                     * bulk-specific permission. Not on /api/v1. See
                     * CrmLeadBulkController.
                     */
                    Route::prefix('bulk')->group(function () {
                        Route::post('assignee', [CrmLeadBulkController::class, 'assignee']);
                        Route::post('status', [CrmLeadBulkController::class, 'status']);
                        Route::post('tags/attach', [CrmLeadBulkController::class, 'attachTag']);
                        Route::post('tags/detach', [CrmLeadBulkController::class, 'detachTag']);
                    });

                    /*
                     * Phase 6 CRM Task 7 — tag assignment, one tag per
                     * call. Idempotent both ways (200 no-op when already
                     * attached / not attached). Never changes status.
                     * whereNumber: a non-numeric id is a plain 404.
                     */
                    Route::post('/{id}/tags/{tag}', [CrmLeadController::class, 'attachTag'])
                        ->whereNumber(['id', 'tag']);
                    Route::delete('/{id}/tags/{tag}', [CrmLeadController::class, 'detachTag'])
                        ->whereNumber(['id', 'tag']);
                });

                /*
                 * Phase 6 Hardening (Issue 2) — the Contacts API. Same
                 * three gates as leads above, by construction: it is the
                 * same route group, so a future endpoint cannot be added
                 * here with a weaker set by accident.
                 */
                /*
                 * Task 4 — the eligible-assignee selector. Same three
                 * gates as every other CRM route, and deliberately NOT
                 * /api/team/users, which is gated on manage-team and
                 * returns inactive, non-CRM users plus their contact
                 * details. See CrmAssigneeController.
                 */
                Route::get('assignees', [CrmAssigneeController::class, 'index']);

                /*
                 * CRM Sales Phase 1 — companies, deal pipeline stages, deals and activities.
                 * Same gates as every route in this group (crm.target, lead_crm module,
                 * manage-crm, crm capability); tenant-scoped lookups, identical 404s.
                 */
                Route::prefix('companies')->group(function () {
                    Route::get('/', [\App\Http\Controllers\Api\CrmCompanyController::class, 'index']);
                    Route::get('/export', [\App\Http\Controllers\Api\CrmCompanyController::class, 'export']); // 2026-12-02
                    Route::post('/', [\App\Http\Controllers\Api\CrmCompanyController::class, 'store']);
                    Route::get('/{id}', [\App\Http\Controllers\Api\CrmCompanyController::class, 'show'])->whereNumber('id');
                    Route::match(['put', 'patch'], '/{id}', [\App\Http\Controllers\Api\CrmCompanyController::class, 'update'])->whereNumber('id');
                    Route::delete('/{id}', [\App\Http\Controllers\Api\CrmCompanyController::class, 'destroy'])->whereNumber('id');
                });
                Route::prefix('stages')->group(function () {
                    Route::get('/', [\App\Http\Controllers\Api\CrmPipelineStageController::class, 'index']);
                    Route::post('/', [\App\Http\Controllers\Api\CrmPipelineStageController::class, 'store']);
                    Route::post('/reorder', [\App\Http\Controllers\Api\CrmPipelineStageController::class, 'reorder']);
                    Route::match(['put', 'patch'], '/{id}', [\App\Http\Controllers\Api\CrmPipelineStageController::class, 'update'])->whereNumber('id');
                    Route::delete('/{id}', [\App\Http\Controllers\Api\CrmPipelineStageController::class, 'destroy'])->whereNumber('id');
                });
                Route::prefix('deals')->group(function () {
                    Route::get('/', [\App\Http\Controllers\Api\CrmDealController::class, 'index']);
                    Route::get('/board', [\App\Http\Controllers\Api\CrmDealController::class, 'board']);
                    Route::get('/export', [\App\Http\Controllers\Api\CrmDealController::class, 'export']); // 2026-12-02
                    Route::post('/', [\App\Http\Controllers\Api\CrmDealController::class, 'store']);
                    Route::get('/{id}', [\App\Http\Controllers\Api\CrmDealController::class, 'show'])->whereNumber('id');
                    Route::match(['put', 'patch'], '/{id}', [\App\Http\Controllers\Api\CrmDealController::class, 'update'])->whereNumber('id');
                    Route::patch('/{id}/stage', [\App\Http\Controllers\Api\CrmDealController::class, 'stage'])->whereNumber('id');
                    Route::delete('/{id}', [\App\Http\Controllers\Api\CrmDealController::class, 'destroy'])->whereNumber('id');
                });
                /*
                 * CRM Sales Phases 2–6 — products, sales documents, payments, reminders,
                 * settings and the sales report. The CRM gates of this group, plus
                 * manage-crm-documents (catalogue, documents, sending, seller profile) or
                 * manage-crm-payments (payments, gateway, reminders).
                 */
                Route::middleware('permission:manage-crm-documents')->group(function () {
                    Route::get('products', [\App\Http\Controllers\Api\CrmProductController::class, 'index']);
                    Route::get('products/export', [\App\Http\Controllers\Api\CrmProductController::class, 'export']); // 2026-12-02
                    Route::post('products', [\App\Http\Controllers\Api\CrmProductController::class, 'store']);
                    Route::match(['put', 'patch'], 'products/{id}', [\App\Http\Controllers\Api\CrmProductController::class, 'update'])->whereNumber('id');
                    Route::delete('products/{id}', [\App\Http\Controllers\Api\CrmProductController::class, 'destroy'])->whereNumber('id');

                    Route::get('documents', [\App\Http\Controllers\Api\CrmDocumentController::class, 'index']);
                    Route::post('documents', [\App\Http\Controllers\Api\CrmDocumentController::class, 'store']);
                    Route::get('documents/{id}', [\App\Http\Controllers\Api\CrmDocumentController::class, 'show'])->whereNumber('id');
                    Route::match(['put', 'patch'], 'documents/{id}', [\App\Http\Controllers\Api\CrmDocumentController::class, 'update'])->whereNumber('id');
                    Route::delete('documents/{id}', [\App\Http\Controllers\Api\CrmDocumentController::class, 'destroy'])->whereNumber('id');
                    Route::post('documents/{id}/issue', [\App\Http\Controllers\Api\CrmDocumentController::class, 'issue'])->whereNumber('id');
                    Route::post('documents/{id}/status', [\App\Http\Controllers\Api\CrmDocumentController::class, 'status'])->whereNumber('id');
                    Route::post('documents/{id}/convert', [\App\Http\Controllers\Api\CrmDocumentController::class, 'convert'])->whereNumber('id');
                    Route::post('documents/{id}/credit-note', [\App\Http\Controllers\Api\CrmDocumentController::class, 'creditNote'])->whereNumber('id');
                    Route::get('documents/{id}/pdf', [\App\Http\Controllers\Api\CrmDocumentController::class, 'pdf'])->whereNumber('id');
                    Route::post('documents/{id}/send', [\App\Http\Controllers\Api\CrmDocumentController::class, 'send'])->whereNumber('id');
                    Route::get('documents/{id}/reminders', [\App\Http\Controllers\Api\CrmDocumentController::class, 'reminders'])->whereNumber('id');
                    Route::post('documents/{id}/attachment', [\App\Http\Controllers\Api\CrmDocumentController::class, 'uploadAttachment'])->whereNumber('id');
                    Route::get('documents/{id}/attachment', [\App\Http\Controllers\Api\CrmDocumentController::class, 'downloadAttachment'])->whereNumber('id');

                    Route::get('settings/profile', [\App\Http\Controllers\Api\CrmSalesSettingsController::class, 'profile']);
                    Route::put('settings/profile', [\App\Http\Controllers\Api\CrmSalesSettingsController::class, 'saveProfile']);
                    Route::get('reports/sales', \App\Http\Controllers\Api\CrmSalesReportController::class);
                });
                // QA fixes (2026-10-14) — lead routing (who gets a new lead, who is told,
                // leads from new WhatsApp numbers). Account-wide: members who see every lead.
                Route::middleware('permission:view-all-crm')->group(function () {
                    Route::get('lead-settings', [\App\Http\Controllers\Api\CrmLeadSettingController::class, 'show']);
                    Route::put('lead-settings', [\App\Http\Controllers\Api\CrmLeadSettingController::class, 'update']);
                });
                Route::middleware('permission:manage-crm-payments')->group(function () {
                    Route::get('payments', [\App\Http\Controllers\Api\CrmPaymentController::class, 'index']);
                    Route::get('payments/export', [\App\Http\Controllers\Api\CrmPaymentController::class, 'export']); // 2026-12-02
                    Route::post('payments', [\App\Http\Controllers\Api\CrmPaymentController::class, 'store']);
                    Route::get('payments/{id}', [\App\Http\Controllers\Api\CrmPaymentController::class, 'show'])->whereNumber('id');
                    Route::post('payments/{id}/allocate', [\App\Http\Controllers\Api\CrmPaymentController::class, 'allocate'])->whereNumber('id');
                    Route::post('payments/{id}/reverse', [\App\Http\Controllers\Api\CrmPaymentController::class, 'reverse'])->whereNumber('id');
                    Route::get('payments/{id}/receipt', [\App\Http\Controllers\Api\CrmPaymentController::class, 'receipt'])->whereNumber('id');
                    Route::post('payments/{id}/send-receipt', [\App\Http\Controllers\Api\CrmPaymentController::class, 'sendReceipt'])->whereNumber('id');
                    Route::post('documents/{id}/remind', [\App\Http\Controllers\Api\CrmDocumentController::class, 'remind'])->whereNumber('id');
                    Route::get('reminders', [\App\Http\Controllers\Api\CrmPaymentController::class, 'reminders']);
                    Route::post('reminders/{id}/approve', [\App\Http\Controllers\Api\CrmPaymentController::class, 'approveReminder'])->whereNumber('id');
                    Route::post('reminders/{id}/skip', [\App\Http\Controllers\Api\CrmPaymentController::class, 'skipReminder'])->whereNumber('id');

                    Route::get('settings/gateway', [\App\Http\Controllers\Api\CrmSalesSettingsController::class, 'gateway']);
                    Route::put('settings/gateway', [\App\Http\Controllers\Api\CrmSalesSettingsController::class, 'saveGateway']);
                    Route::get('settings/reminders', [\App\Http\Controllers\Api\CrmSalesSettingsController::class, 'reminders']);
                    Route::put('settings/reminders', [\App\Http\Controllers\Api\CrmSalesSettingsController::class, 'saveReminders']);
                });

                Route::prefix('activities')->group(function () {
                    Route::get('/', [\App\Http\Controllers\Api\CrmActivityController::class, 'index']);
                    Route::post('/', [\App\Http\Controllers\Api\CrmActivityController::class, 'store']);
                    Route::match(['put', 'patch'], '/{id}', [\App\Http\Controllers\Api\CrmActivityController::class, 'update'])->whereNumber('id');
                    Route::delete('/{id}', [\App\Http\Controllers\Api\CrmActivityController::class, 'destroy'])->whereNumber('id');
                });

                /*
                 * Task 6 — the Kanban/pipeline view. READ-ONLY: moving a
                 * lead between columns is a lifecycle change and goes
                 * through PATCH /crm/leads/{id}/status, which owns the
                 * transition matrix, the outcome bookkeeping and the
                 * audit trail. Same three gates as every route in this
                 * group; deliberately NOT added to /api/v1.
                 */
                Route::get('pipeline', [CrmPipelineController::class, 'index']);

                /*
                 * Task 12 — CRM analytics. READ-ONLY aggregates over
                 * crm_leads for the resolved account; inherits every gate
                 * of this group (no analytics-specific permission or
                 * capability — CRM entitlement covers it). Not on /api/v1.
                 * See CrmAnalyticsController / CrmAnalyticsService.
                 */
                Route::get('analytics', [CrmAnalyticsController::class, 'index']);

                /*
                 * Phase 6 CRM Task 7 — tenant-scoped lead tags. Inherits
                 * this group's module.guard:lead_crm + permission:manage-crm
                 * + capability.guard:crm and the outer tenant.isolation +
                 * subscription.guard; no tag-specific permission or
                 * capability exists. See CrmTagController.
                 */
                Route::prefix('tags')->group(function () {
                    Route::get('/', [CrmTagController::class, 'index']);
                    Route::post('/', [CrmTagController::class, 'store']);
                    Route::get('/{id}', [CrmTagController::class, 'show'])->whereNumber('id');
                    Route::match(['put', 'patch'], '/{id}', [CrmTagController::class, 'update'])->whereNumber('id');
                    Route::delete('/{id}', [CrmTagController::class, 'destroy'])->whereNumber('id');
                });

                Route::prefix('contacts')->group(function () {
                    Route::get('/', [CrmContactController::class, 'index']);
                    Route::post('/', [CrmContactController::class, 'store']);
                    // 2026-12-02 (owner request): CSV / Excel export, and import with a sample file.
                    Route::get('/export', [CrmContactController::class, 'export']);
                    Route::get('/import-template', [\App\Http\Controllers\Api\CrmContactImportController::class, 'template']);
                    Route::post('/import', [\App\Http\Controllers\Api\CrmContactImportController::class, 'import'])->middleware('throttle:10,1');
                    Route::get('/{id}', [CrmContactController::class, 'show'])->whereNumber('id');
                    Route::match(['put', 'patch'], '/{id}', [CrmContactController::class, 'update'])->whereNumber('id');
                    // Phase 6 Hardening (Issue 10). Refused with 409
                    // while leads or group memberships depend on it.
                    Route::delete('/{id}', [CrmContactController::class, 'destroy'])->whereNumber('id');
                    /*
                     * Round 2, Limitation 6 — Contact merge. POST with the
                     * action in the path, matching this codebase's existing
                     * action-endpoint style (/groups/{id}/recreate,
                     * /whatsapp/flows/{id}/toggle, /api-key/regenerate)
                     * rather than introducing a PATCH-with-verb convention.
                     * Registered AFTER /{id} so the literal segment can
                     * never be shadowed.
                     */
                    Route::post('/{source}/merge/{target}', [CrmContactController::class, 'merge'])->whereNumber(['source', 'target']);
                    // Task 3 — the Contact -> Leads half of the
                    // relationship. Returns CRM leads only, never raw
                    // capture rows.
                    Route::get('/{id}/leads', [CrmContactController::class, 'leads'])->whereNumber('id');
                });
            });

        // Social Media Marketing & Meta Ads Automation Expansion — Final
        // Phase. AI Ad Copywriter — gated the SAME tier as
        // launch-meta-ads (it is embedded in, and only useful from, the
        // Ad Creation Wizard on MetaAdsPage.tsx).
        Route::middleware(['permission:launch-meta-ads|social_ads.launch', 'target.account'])->prefix('social/ai')->group(function () {
            Route::post('/generate', [AICopywriterController::class, 'generate']);
            Route::post('/analyse', [AICopywriterController::class, 'analyse'])->middleware('throttle:10,1');
        });

        // Social/Ads Launcher Overhaul — Step 2. Multipart media upload
        // for the Ad Creation Wizard's creative step — same permission
        // tier as the AI Copywriter and the launcher itself, since all
        // three are steps of the one wizard. See SocialMediaController.
        // QA fixes (2026-10-14): the upload serves both the ads wizard and the organic post
        // composer — either permission (manage-social-accounts could not attach media). The
        // plan check lives in the menu / composer (a plan client's modules follow its plan).
        Route::middleware(['permission:launch-meta-ads|manage-social-accounts|social_ads.launch', 'target.account'])->prefix('social/media')->group(function () {
            // Red-team 2026-12-05: 50 MB per file — rate limited (the plan check is in the controller).
            Route::post('/upload', [SocialMediaController::class, 'upload'])->middleware('throttle:30,1');
        });

        // Social/Ads Launcher Overhaul — Step 3 (Organic Multi-Channel
        // Publishing Engine). Gated on manage-social-accounts + the
        // 'social_accounts' module (NOT launch-meta-ads/'meta_ads' — an
        // organic, budget-free post is asset administration/content
        // publishing, the same tier as connecting the asset itself in
        // Phase 1 above, not a paid-campaign action). Both the
        // permission and module slug already exist and are already
        // seeded/co-assigned (RolePermissionSeeder) — no seeder changes
        // needed. See OrganicPostController/OrganicPublishService.
        //
        // Phase 9 Task 3 — scheduling, cancel and retry added; the group now
        // also requires the `social` capability (the same guard as the
        // Social Accounts group above). Super Admin passes the route guards
        // but OrganicPublishService re-checks the TARGET account
        // (SocialTargetGate) on create and retry, and the worker re-checks it
        // before sending.
        Route::middleware(['module.guard:social_accounts', 'permission:manage-social-accounts', 'capability.guard:social', 'target.account:social_accounts,social'])->prefix('social/organic-posts')->group(function () {
            Route::get('/', [OrganicPostController::class, 'index']);
            Route::post('/', [OrganicPostController::class, 'store']);
            Route::get('/{id}', [OrganicPostController::class, 'show'])->whereNumber('id');
            Route::post('/{id}/cancel', [OrganicPostController::class, 'cancel'])->whereNumber('id');
            Route::post('/{id}/retry', [OrganicPostController::class, 'retry'])->whereNumber('id');
            Route::delete('/{id}', [OrganicPostController::class, 'destroy'])->whereNumber('id');
        });

        // Super Admin in Global View: target.account falls back to the Platform (Super Admin) account (the same
        // rule as every other Social route) instead of a 422; with no Platform account the controller still answers 422.
        // Phase 9 Task 4 — organic post insights. Read tier: view-social-analytics
        // (the existing read-only social analytics permission) + the same module
        // and capability as publishing. The controller re-checks the TARGET
        // account (SocialTargetGate) and scopes every post to it.
        Route::middleware(['module.guard:social_accounts', 'permission:view-social-analytics', 'capability.guard:social', 'target.account:social_accounts'])->prefix('social/organic-posts')->group(function () {
            Route::get('/insights/summary', [OrganicPostInsightsController::class, 'summary']);
            Route::get('/{id}/insights', [OrganicPostInsightsController::class, 'show'])->whereNumber('id');
            Route::post('/{id}/insights/refresh', [OrganicPostInsightsController::class, 'refresh'])->whereNumber('id');
        });

        // Phase 9 Task 5 — account-level social analytics dashboard (persisted
        // insight snapshots only). Read tier: view-social-analytics — deliberately
        // NOT manage-social-accounts, so view-only analytics users get it — plus
        // the social_accounts module and the `social` capability; the controller
        // re-checks the TARGET account (SocialTargetGate).
        Route::middleware(['module.guard:social_accounts', 'permission:view-social-analytics', 'capability.guard:social', 'target.account:social_accounts'])->prefix('social/analytics')->group(function () {
            Route::get('/dashboard', [SocialAnalyticsController::class, 'dashboard']);
            Route::get('/top-posts', [SocialAnalyticsController::class, 'topPosts']);
        });

        // Social Media Marketing & Meta Ads Automation Expansion — Final
        // Phase. White-Label Automated PDF Reporting — read-only
        // reporting surface, gated on view-social-analytics (the existing
        // read-only social reporting permission tier; NOT a new
        // permission, since a monthly report is analytics, not a new
        // write-capability like manage-comment-automation was).
        // /summary (JSON, for SocialReportsPage's recharts) is a
        // disclosed addition beyond the literal spec's single /generate
        // endpoint — the spec explicitly asks the SAME page to also show
        // "monthly metric graphs", which needs data in a chartable shape,
        // not PDF bytes.
        Route::middleware(['permission:view-social-analytics', 'module.guard:reports', 'target.account:reports'])->prefix('social/reports')->group(function () {
            Route::get('/summary', [SocialReportController::class, 'summary']);
            Route::get('/generate', [SocialReportController::class, 'generate']);
        });

        // UI overhaul: Team Users page — tenant Admin managing sub-users
        // under their own account. manage-team already exists in
        // RolePermissionSeeder (Admin only) but was unused until now.
        Route::middleware(['permission:manage-team', 'module.guard:team_management'])->prefix('team')->group(function () {
            Route::get('/users', [TeamController::class, 'index']);
            Route::post('/users', [TeamController::class, 'store']);
            Route::patch('/users/{id}', [TeamController::class, 'update']);
            Route::patch('/users/{id}/toggle', [TeamController::class, 'toggle']);
            Route::delete('/users/{id}', [TeamController::class, 'destroy']);
            Route::get('/roles', [TeamController::class, 'roles']);
            // 2026-12-02 (owner request) - the client's own roles with a View / Create / Edit / Delete matrix.
            // Access is by role only: the per-person permission routes (/users/{id}/permissions) are gone.
            Route::get('/access-roles', [\App\Http\Controllers\Api\ClientRoleController::class, 'index']);
            Route::post('/access-roles', [\App\Http\Controllers\Api\ClientRoleController::class, 'store'])->middleware('throttle:30,1');
            Route::put('/access-roles/built-in/{name}', [\App\Http\Controllers\Api\ClientRoleController::class, 'updateBuiltIn'])->where('name', '[a-z_]+')->middleware('throttle:30,1');
            Route::delete('/access-roles/built-in/{name}', [\App\Http\Controllers\Api\ClientRoleController::class, 'resetBuiltIn'])->where('name', '[a-z_]+');
            Route::put('/access-roles/{id}', [\App\Http\Controllers\Api\ClientRoleController::class, 'update'])->whereNumber('id')->middleware('throttle:30,1');
            Route::delete('/access-roles/{id}', [\App\Http\Controllers\Api\ClientRoleController::class, 'destroy'])->whereNumber('id');
        });

        // Module 6: Payment alert dispatch. send-messages is held by
        // every seeded role (Admin, User) — this is the same permission
        // already gating ordinary WhatsApp usage, not a new privilege tier.
        Route::middleware(['permission:send-messages', 'module.guard:send_alert'])->prefix('alerts')->group(function () {
            Route::post('/send', [PaymentAlertController::class, 'send']);
            // Send Alert "No template" option (owner request 2026-10-05) -- free-text/media send, bypassing templates entirely.
            Route::post('/send-direct', [PaymentAlertController::class, 'sendDirect']);
            Route::post('/bulk-upload', [PaymentAlertController::class, 'bulkUpload']);
            // Dynamic Templates & Variables System — Client Admin Dynamic
            // Form Engine: the approved-templates dropdown and its submit
            // action, both scoped to send-messages (the same permission
            // that already gates ordinary alert sending) rather than a
            // new one.
            Route::get('/message-templates', [MessageTemplateController::class, 'available']);
            Route::post('/send-template', [MessageTemplateController::class, 'send']);
            // Anti-Spam Bulk Dispatch -- one call queues N recipients
            // (recipient_phones: string[]) as individually-delayed,
            // rate-limited jobs instead of sending them all inline. See
            // MessageTemplateController::sendBulk()'s own docblock.
            Route::post('/send-template-bulk', [MessageTemplateController::class, 'sendBulk']);
            // Strict Bulk Messaging Limit & Tier-Based Cooldown -- lets the
            // Send Alert page show its cooldown countdown banner up front,
            // not only after a blocked send attempt. See
            // MessageTemplateController::bulkCooldownStatus()'s own docblock.
            Route::get('/bulk-cooldown-status', [MessageTemplateController::class, 'bulkCooldownStatus']);
            // Batch sends from an Excel/CSV list (Send Notification page only). Session-authenticated: not part of the Developer API.
            // The linked, active WhatsApp numbers a send can go out from (default first).
            Route::get('/sender-numbers', [\App\Http\Controllers\Api\SenderNumberController::class, 'index']);
            // Bulk: the numbers typed on the Send page (up to 30), sent from the ticked numbers in turn. Kept in the batch history.
            Route::post('/bulk-sends', [\App\Http\Controllers\Api\BulkSendController::class, 'store']);
            Route::get('/message-batches', [\App\Http\Controllers\Api\MessageBatchController::class, 'index']);
            Route::post('/message-batches', [\App\Http\Controllers\Api\MessageBatchController::class, 'store']);
            Route::post('/message-batches/{id}/pause', [\App\Http\Controllers\Api\MessageBatchController::class, 'pause'])->whereNumber('id');
            Route::post('/message-batches/{id}/resume', [\App\Http\Controllers\Api\MessageBatchController::class, 'resume'])->whereNumber('id');
            Route::post('/message-batches/{id}/stop', [\App\Http\Controllers\Api\MessageBatchController::class, 'stop'])->whereNumber('id');
            // QA fixes (2026-10-14): send a batch's failed numbers again.
            Route::post('/message-batches/{id}/retry-failed', [\App\Http\Controllers\Api\MessageBatchController::class, 'retryFailed'])->whereNumber('id');
            // Tiered Template Approval Workflow for 3-Tier Hierarchy --
            // the entry point rules 1/2 assume exists: a plain Client
            // Admin/User submitting a template REQUEST for their own
            // account (never Super Admin or Agent -- those author
            // directly via the pre-existing /api/message-templates
            // store() below, gated by manage-templates). Same
            // send-messages tier as every other route in this /alerts
            // group -- content-authoring-adjacent, not a new privilege.
            // Status is decided server-side by TemplateService
            // ::resolveCreationStatus() purely from the caller's OWN
            // account.agent_id -- never client-supplied.
            Route::post('/message-templates/request', [MessageTemplateController::class, 'submitRequest']);
            // Basic AI writing for every client (2026-10-14): a template draft for the request form and a
            // message for "No template". Charged to the client's AI credits; throttled per user.
            Route::post('/message-templates/ai-generate', [\App\Http\Controllers\Api\AiWritingController::class, 'templateDraft'])->middleware('throttle:20,1');
            Route::post('/ai-write', [\App\Http\Controllers\Api\AiWritingController::class, 'message'])->middleware('throttle:20,1');
            // GET /api/alerts/message-templates/mine -- every template on
            // the caller's own account regardless of status, so a plain
            // Client Admin/User (who can never reach the permission:
            // manage-templates index() below) can see what they've
            // requested and its current review status. Registered BEFORE
            // GET /message-templates/{id}-style routes would ever be
            // added here to avoid an ambiguous /mine vs /{id} match (this
            // group has no such {id} route today, but this ordering
            // guards against one being added later without noticing).
            Route::get('/message-templates/mine', [MessageTemplateController::class, 'myTemplates']);
            // Session-authenticated list/cancel for a scheduled send -- template or "No template", individual or
            // group -- the internal counterpart of the Developer API's own DELETE /v1/scheduled-messages/{id}.
            Route::get('/scheduled-messages', [\App\Http\Controllers\Api\ScheduledMessageController::class, 'index']);
            Route::post('/scheduled-messages/{id}/cancel', [\App\Http\Controllers\Api\ScheduledMessageController::class, 'cancel'])->whereNumber('id');
        });

        // Group Messaging Phase 2: Contact Group Management APIs. Same
        // send-messages permission tier as /alerts above (managing a
        // recipient list is part of the same "can send WhatsApp
        // messages" privilege, not a new one) PLUS module.guard:
        // contact_groups — a paid addon, so even a user who holds
        // send-messages is blocked unless their tenant's allowed_modules
        // includes it (see EnsureModuleEnabledMiddleware's
        // CUSTOM_RESPONSES map for the GROUP_MODULE_DISABLED shape this
        // returns instead of the generic MODULE_DISABLED one). Follows
        // the Architecture Enforcer rule above — module-gated at the
        // API itself, not just the frontend.
        //
        // [Disclosed correction]: the request that created these routes
        // specified /api/v1/groups paths. /v1 in this codebase is
        // exclusively the external, auth.apikey-gated Developer API
        // surface (see the 'auth.apikey' route group above) — nesting
        // session-authenticated tenant-UI routes there would make them
        // unreachable from the web app (which authenticates with a
        // Sanctum bearer token, not an API key). These live under the
        // same tenant.isolation/subscription.guard group as every other
        // internal page instead, at /api/groups* (no /v1).
        // [Re-scoped 2026-10-07, disclosed]: module.guard:contact_groups removed from this whole
        // group -- internal_segment groups are now a free, always-on baseline feature (no module
        // gate at all); a native_wa_group remains gated, but separately, by `whatsapp_groups`
        // (capability.guard below) and a numeric term allowance checked inline in the controller --
        // see ContactGroupController's own re-scoping docblock.
        // 2026-10-18 -- module.guard:contact_groups back: a plan-based client has the module only
        // with WhatsApp sending or the native-groups add-on (Account::planModules); every other
        // account keeps it as the free baseline, so for them nothing changes.
        Route::middleware(['permission:send-messages', 'module.guard:contact_groups'])->prefix('groups')->group(function () {
            // After a downgrade: the client chooses which of its Native WhatsApp Groups stay open for the term.
            Route::post('/keep', [ContactGroupController::class, 'keep']);
            Route::get('/', [ContactGroupController::class, 'index']);
            Route::post('/create', [ContactGroupController::class, 'store']);
            // [New, "select an existing group"]: lists the tenant's REAL
            // WhatsApp groups (via Baileys' groupFetchAllParticipating(),
            // through NativeWhatsAppGroupService) that are not yet
            // imported as a ContactGroup, so the frontend can offer
            // "pick an existing group" alongside "+ Create Group".
            // Registered as a literal path, not '/{id}', so it can never
            // collide with the DELETE/{id} route below.
            //
            // Phase 5 P5-C -- available-native / import-native / recreate
            // act only on Native WhatsApp Groups, so they carry the
            // `whatsapp_groups` capability at the route. create,
            // add-contacts and send-template also serve contact lists and
            // check the capability for native groups only
            // (NativeGroupEntitlement).
            Route::get('/available-native', [ContactGroupController::class, 'availableNativeGroups'])->middleware('capability.guard:whatsapp_groups');
            // [New, "select an existing group"]: adopts one of the
            // groups listed above as a ContactGroup row, importing its
            // real current member list. See
            // NativeGroupCreationService::importExisting()'s docblock
            // for why this never dispatches CreateNativeWhatsAppGroupJob
            // the way /create's native_wa_group path does.
            Route::post('/import-native', [ContactGroupController::class, 'importNative'])->middleware('capability.guard:whatsapp_groups');
            Route::post('/add-contacts', [ContactGroupController::class, 'addContacts']);
            // "Manage Members" -- list a group's members (paginated) and remove one. Internal
            // segment groups only; a Native WhatsApp Group's membership is read-only here, changed
            // only from WhatsApp itself (see ContactGroupController::removeContact()'s docblock).
            Route::get('/{id}/contacts', [ContactGroupController::class, 'listContacts'])->whereNumber('id');
            // 2026-12-02 - members from / to an Excel or CSV file, and the sample file.
            Route::get('/contacts/import-template', [ContactGroupController::class, 'contactsImportTemplate']);
            Route::post('/{id}/contacts/import', [ContactGroupController::class, 'importContactsFile'])->whereNumber('id')->middleware('throttle:10,1');
            Route::get('/{id}/contacts/export', [ContactGroupController::class, 'exportContacts'])->whereNumber('id')->middleware('throttle:10,1');
            Route::delete('/{id}/contacts/{memberId}', [ContactGroupController::class, 'removeContact'])->whereNumber(['id', 'memberId']);
            Route::delete('/{id}', [ContactGroupController::class, 'destroy']);
            // [New, disclosed]: previously there was NO session-authenticated
            // way to send a message to a group at all — GroupMessageDispatcher
            // was only reachable from the external, API-key-gated
            // /api/v1/send-message endpoint. This is the internal, Sanctum
            // counterpart the Send Alert screen now calls. Same
            // permission:send-messages gate as every other route in this
            // group — no new permission tier.
            Route::post('/{id}/send-template', [ContactGroupController::class, 'sendTemplate']);
            // [New, disclosed]: one-click response to a native_wa_group
            // stuck at sync_status='failed' (initial creation failure, or
            // a later send failure now also flips this — see
            // ProcessGroupDispatchJob). See recreate()'s own docblock for
            // the disclosed duplicate-group risk this carries.
            Route::post('/{id}/recreate', [ContactGroupController::class, 'recreate'])->middleware('capability.guard:whatsapp_groups');
        });

        // Role- and plan-aware Dashboard widgets in one request (aggregates only).
        Route::get('/dashboard/overview', [DashboardOverviewController::class, 'show']);
        Route::get('/dashboard/setup', [OperationsController::class, 'setup']);

        // Module 7: analytics KPIs/charts — same sensitivity tier as
        // ordinary WhatsApp usage (aggregate numbers only, no customer PII).
        Route::middleware('permission:view-analytics')->prefix('analytics')->group(function () {
            Route::get('/summary', [AnalyticsController::class, 'summary']);
            Route::get('/charts', [AnalyticsController::class, 'charts']);
            // Super Admin only (enforced in the controller via is_super_admin,
            // not a separate permission — every seeded role already holds
            // view-analytics). Platform-wide KPIs for the Super Admin Dashboard.
            Route::get('/global-summary', [AnalyticsController::class, 'globalSummary']);
        });

        // Module 7: message logs + exports — gated separately from
        // view-analytics because these expose row-level customer PII
        // (phone numbers, names) rather than aggregates. Not granted to
        // the 'user' role by default — see RolePermissionSeeder.
        Route::middleware('permission:view-logs')->group(function () {
            // QA fixes (2026-10-14): module.guard:message_logs here too — a plan without
            // message logs (the CRM-only plan) could still read them through the API.
            Route::middleware('module.guard:message_logs')->group(function () {
                Route::get('/alerts/logs', [MessageLogController::class, 'index']);
                Route::get('/alerts/logs/{id}', [MessageLogController::class, 'show']);

                Route::prefix('exports')->group(function () {
                    Route::get('/csv', [ExportController::class, 'csv']);
                    Route::get('/pdf', [ExportController::class, 'pdf']);
                });
            });

            // [New feature, disclosed]: Message Logs / Audit Trail — the
            // new unified view across every dispatch pathway
            // (message_dispatch_logs), deliberately a separate endpoint
            // from /alerts/logs above rather than a rename/replacement of
            // it — see MessageDispatchLogController's own docblock for why.
            // Additionally wrapped in module.guard:analytics (unlike its
            // /alerts/logs sibling above) — this route is new, so it
            // follows the Architecture Enforcer rule documented above:
            // module-gated at the API itself, not just the frontend. No
            // 'whatsapp' module slug exists (Account::MODULES) — 'analytics'
            // matches this route's own frontend module gate (App.tsx /
            // AppLayout.tsx) exactly.
            Route::middleware('module.guard:message_logs')->group(function () {
                Route::get('/message-logs', [MessageDispatchLogController::class, 'index']);
                // 2026-12-02 - CSV / Excel of the list, same filters and scope.
                Route::get('/message-logs/export', [MessageDispatchLogController::class, 'export'])->middleware('throttle:10,1');
                // "View" action: the complete record for one row, same scoping as the list.
                Route::get('/message-logs/{id}', [MessageDispatchLogController::class, 'show'])->whereNumber('id');
                // "Resend" action (owner request 2026-10-05) -- a real outbound send (costs
                // quota), so on top of the view-logs + module.guard:message_logs this whole
                // group already requires, it additionally requires send-messages -- the same
                // permission Send Alert itself is gated by.
                Route::post('/message-logs/{id}/resend', [MessageDispatchLogController::class, 'resend'])
                    ->whereNumber('id')
                    ->middleware('permission:send-messages');
            });
        });

        // Role-Based Login Audit Logging Architecture — held by ALL three
        // default roles (RolePermissionSeeder), each scoped differently
        // by AuditLogController::scopedQuery(). Sits inside
        // subscription.guard like view-logs above, not alongside the
        // notification inbox — reading platform audit history is an
        // active-subscription admin-console feature, not a
        // "tell me my account lapsed" notice.
        Route::middleware('permission:view-audit-logs')->prefix('audit-logs')->group(function () {
            Route::get('/', [AuditLogController::class, 'index']);
            Route::get('/csv', [AuditLogController::class, 'csv']);
            Route::get('/pdf', [AuditLogController::class, 'pdf']);
        });

        // Advanced Broadcast Engine + Mail Template Manager. Composing and
        // sending broadcasts is treated the same as manage-chatbot/
        // manage-team above: an active-subscription admin-console feature.
        Route::middleware(['permission:manage-notifications', 'module.guard:notifications'])->group(function () {
            Route::prefix('notification-templates')->group(function () {
                Route::get('/', [NotificationTemplateController::class, 'index']);
                // Template editor "Send test email" — to the caller only. Before '/{id}'.
                Route::post('/test', [NotificationTemplateController::class, 'sendTest'])->middleware('throttle:10,1');
                Route::get('/{id}', [NotificationTemplateController::class, 'show']);
                // Master (system) templates: back to the built-in default. Super Admin only (enforced in the controller).
                Route::post('/{id}/reset', [NotificationTemplateController::class, 'reset']);
                Route::post('/', [NotificationTemplateController::class, 'store']);
                Route::put('/{id}', [NotificationTemplateController::class, 'update']);
                Route::delete('/{id}', [NotificationTemplateController::class, 'destroy']);
            });

            Route::prefix('notification-broadcasts')->group(function () {
                Route::get('/', [NotificationBroadcastController::class, 'index']);
                Route::post('/', [NotificationBroadcastController::class, 'store']);
            });

            // Mail Log — Track Record of Mail Sends. Same permission as
            // the broadcast engine it records, since it's read-only
            // evidence of what that engine did.
            Route::get('/mail-logs', [MailLogController::class, 'index']);
        });
    });

    // Platform admin: account provisioning & billing. Deliberately NOT
    // behind tenant.isolation/subscription.guard — these operate across
    // every tenant and only Super Admin holds manage-accounts (seeded in
    // Module 2), so permission:manage-accounts alone is the correct gate.
    // 2026-12-02 red-team fixes: throttle:admin-api (the admin API had no rate limit) and
    // {id} limited to 1-18 digits for the whole group (a non-numeric or 20-digit id used to
    // reach the int-typed controller argument and fail with a 500 instead of a 404).
    Route::middleware(['permission:manage-accounts', 'throttle:admin-api'])->prefix('admin')->where(['id' => '[0-9]{1,18}'])->group(function () {
        Route::get('/accounts', [AccountController::class, 'index']);
        // 2026-12-02 - the Clients list as CSV / Excel (same filters, an Agent only its own clients).
        Route::get('/accounts/export', [AccountController::class, 'export'])->middleware('throttle:10,1');
        Route::post('/accounts', [AccountController::class, 'store']);
        // Plans for the Create Client form (registered before '/accounts/{id}').
        Route::get('/accounts/plan-options', [AccountController::class, 'planOptions']);
        // Super Admin Dashboard Enhancement — "Expiring in 7 Days" metric
        // card + modal. MUST be registered before the '/accounts/{id}'
        // route immediately below it — otherwise Laravel would match
        // "expiring-soon" as the {id} segment first and this route would
        // never be reached.
        // Agent summary: every Agent with its login and client counts, plus the direct
        // clients. Super Admin only (an Agent also holds manage-accounts). Registered before
        // '/accounts/{id}' so 'agent-summary' is not read as an id.
        Route::middleware('role:super_admin')->get('/accounts/agent-summary', [AccountController::class, 'agentSummary']);
        // [New feature, disclosed]: Super Admin's own send-only WhatsApp
        // account (the is_platform_device row) for the header switcher —
        // see AccountController::platformDevice()'s docblock. role:super_admin
        // specifically, not permission:manage-accounts (which an Agent also
        // holds) — an Agent must never reach this account. Registered
        // before '/accounts/{id}' for the same reason as agent-summary above.
        Route::middleware('role:super_admin')->get('/accounts/platform-device', [AccountController::class, 'platformDevice']);
        Route::get('/accounts/expiring-soon', [AccountController::class, 'expiringSoon']);
        Route::get('/accounts/{id}', [AccountController::class, 'show']);
        Route::put('/accounts/{id}', [AccountController::class, 'update']);
        Route::put('/accounts/{id}/subscription', [AccountController::class, 'updateSubscription']);
        // 2026-12-02 (owner request): put an existing client on a plan from Edit Client (invoice + recorded payment).
        Route::post('/accounts/{id}/change-plan', [AccountController::class, 'changePlan']);
        // Support's free server-IP reset for a shared-hosting client (Super Admin only, audited).
        Route::middleware('role:super_admin')->post('/accounts/{id}/reset-ip-edit-count', [\App\Http\Controllers\Api\Admin\ServerIpAdminController::class, 'resetEditCount']);
        // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 4) —
        // Agent Quota Pool & Allocation. Same permission:manage-accounts
        // gate as every other route in this group; the actual
        // Agent-vs-pool restriction lives in AccountController::
        // updateQuota()/QuotaService, not in route middleware.
        Route::put('/accounts/{id}/quota', [AccountController::class, 'updateQuota']);
        // Absolute Super Admin Control — Dynamic Client Privilege Toggles.
        Route::patch('/accounts/{id}/permissions', [AccountController::class, 'updatePermissions']);
        // Phase 11 Task 1 — assign industries to an account (Super Admin: any; Agent: own sub-clients).
        Route::get('/accounts/{id}/industries', [AccountIndustryController::class, 'show']);
        Route::put('/accounts/{id}/industries', [AccountIndustryController::class, 'update']);

        // Phase 1 Foundation, Task 7 — Capability entitlement grant/revoke,
        // write-time checked against ProviderCapabilityService::supports()
        // so an incompatible (provider, capability) pair can never be
        // granted. Super-Admin-only (see AccountController::
        // grantEntitlement()'s docblock for why an Agent is not yet
        // allowed here).
        // Phase 5 Task 8 — the READ half of the grant/revoke pair below,
        // for the Super Admin entitlement panel. Agent-scoped by the same
        // assertCallerCanAccessAccount() guard every other {id} action
        // in AccountController uses.
        Route::get('/accounts/{id}/entitlements', [AccountController::class, 'listEntitlements']);
        Route::post('/accounts/{id}/entitlements', [AccountController::class, 'grantEntitlement']);
        Route::delete('/accounts/{id}/entitlements/{capability}', [AccountController::class, 'revokeEntitlement']);

        /*
         * Phase 5 Task 10 — Super-Admin plan management (create/modify,
         * including the capability bundle). Named 'plans-management' so
         * it cannot be confused with the pre-existing, customer-facing
         * read-only '/plans' checkout listing, which is untouched.
         *
         * Super-Admin-only inside the controller as well as here: a plan
         * is a GLOBAL object, so unlike the account entitlement routes
         * above there is deliberately no Agent path.
         */
        Route::get('/plans-management', [PlanManagementController::class, 'index']);
        Route::post('/plans-management', [PlanManagementController::class, 'store']);
        Route::put('/plans-management/{slug}', [PlanManagementController::class, 'update']);
        // Custom-plan price calculator: the Super Admin's price list (2026-10-15).
        Route::get('/custom-plan-pricing', [PlanManagementController::class, 'pricing']);
        Route::put('/custom-plan-pricing', [PlanManagementController::class, 'updatePricing']);

        // Phase 1 Foundation, Task 12 — Agent Selling Entitlements.
        // Super-Admin-only grant/revoke of which Capabilities an Agent
        // may resell to its own sub-clients; GET is readable by Super
        // Admin (any Agent) or the Agent itself (its own only) — see
        // AccountController::assertCallerCanViewSellingEntitlements().
        Route::post('/accounts/{id}/selling-entitlements', [AccountController::class, 'grantSellingEntitlement']);
        Route::delete('/accounts/{id}/selling-entitlements/{capability}', [AccountController::class, 'revokeSellingEntitlement']);
        Route::get('/accounts/{id}/selling-entitlements', [AccountController::class, 'listSellingEntitlements']);

        // Agent Commission Foundation — Super-Admin-only configuration
        // of one Agent's DB-driven commission rule. Same
        // permission:manage-accounts gate as the rest of this group, PLUS
        // an explicit isSuperAdmin() check inside the controller (see
        // AccountController::setCommissionRule()).
        Route::put('/accounts/{id}/commission-rule', [AccountController::class, 'setCommissionRule']);

        // Phase 8 Task 1 — Credit System Foundation. Reads: Super Admin
        // (any account) or an Agent (its own sub-clients). Writes: Super
        // Admin only, idempotency key required — see AdminCreditController.
        Route::get('/accounts/{id}/credits', [AdminCreditController::class, 'show']);
        Route::post('/accounts/{id}/credits/grant', [AdminCreditController::class, 'grant']);
        Route::post('/accounts/{id}/credits/adjust', [AdminCreditController::class, 'adjust']);
        Route::post('/accounts/{id}/credits/refund', [AdminCreditController::class, 'refund']);

        // Absolute Super Admin Control — Password Override. Same
        // permission:manage-accounts gate as the rest of this group, PLUS
        // an explicit isSuperAdmin() check inside the controller (see
        // AdminUserController's docblock for why permission alone isn't
        // a strict enough guarantee here).
        Route::post('/users/{id}/change-password', [AdminUserController::class, 'changePassword']);

        // BUILD: Fully Dynamic Categorized Route Master & Nested
        // Permission Matrix UI. /permissions-tree is read by BOTH Super
        // Admin and Agent callers (both hold manage-accounts, the gate
        // on this whole group) to render CreateAccountModal.tsx's
        // dynamic "Module & Feature Access" checklist —
        // RouteMasterController::tree() does the Agent-vs-Super-Admin
        // filtering internally. /route-categories and /system-routes
        // (RouteMasterPage.tsx's CRUD surface) are additionally
        // self-guarded to Super-Admin-only inside the controller — see
        // its docblock for why that isn't a second route-level
        // permission tier. Deliberately NOT placed under /api/v1/ as
        // originally specified — see RouteMasterController's docblock
        // for the disclosed naming correction.
        Route::get('/permissions-tree', [RouteMasterController::class, 'tree']);

        Route::get('/route-categories', [RouteMasterController::class, 'categories']);
        Route::post('/route-categories', [RouteMasterController::class, 'storeCategory']);
        Route::put('/route-categories/{id}', [RouteMasterController::class, 'updateCategory']);
        Route::delete('/route-categories/{id}', [RouteMasterController::class, 'destroyCategory']);

        Route::get('/system-routes', [RouteMasterController::class, 'routes']);
        Route::post('/system-routes', [RouteMasterController::class, 'storeRoute']);
        Route::put('/system-routes/{id}', [RouteMasterController::class, 'updateRoute']);
        Route::delete('/system-routes/{id}', [RouteMasterController::class, 'destroyRoute']);
    });

    // IMPLEMENT: Dynamic Route Master with Super-Admin Bypass & Global
    // Audit Tracking — requirement 4's "Super-Admin Audit Trail UI".
    // Deliberately its OWN permission tier (view-activity-logs), not
    // manage-accounts — an Agent holds manage-accounts too, but this
    // platform-wide CRUD activity trail is Super-Admin-only per the
    // literal spec, unlike /admin/accounts above.
    Route::middleware('permission:view-activity-logs')->prefix('admin')->group(function () {
        Route::get('/activity-logs', [ActivityLogController::class, 'index']);
        Route::get('/activity-logs/modules', [ActivityLogController::class, 'modules']);
    });

    // Dynamic Templates & Variables System — Super Admin Template
    // Designer & Approval Panel. Platform-wide content management, not
    // tenant-scoped data, so this sits outside tenant.isolation exactly
    // like the /admin/accounts group above — permission:manage-templates
    // (Super-Admin-only, RolePermissionSeeder) is the whole gate.
    Route::middleware('permission:manage-templates')->prefix('message-templates')->group(function () {
        Route::get('/', [MessageTemplateController::class, 'index']);
        Route::post('/', [MessageTemplateController::class, 'store']);
        // Phase 8 Task 13 — "Generate with AI" draft for the Template
        // Designer form; never creates a MessageTemplate row itself.
        Route::post('/ai-generate', [AITemplateController::class, 'generate']);
        Route::put('/{id}', [MessageTemplateController::class, 'update']);
        Route::patch('/{id}/approve', [MessageTemplateController::class, 'approve']);
        Route::patch('/{id}/reject', [MessageTemplateController::class, 'reject']);
        Route::delete('/{id}', [MessageTemplateController::class, 'destroy']);
    });

    // Strict 1-Template-Per-Client & Testing Gate — spec names this exact
    // path (/api/admin/templates/{id}/test), distinct from the
    // /message-templates prefix every other template route uses above;
    // kept as its own literal route rather than folding it in, so the
    // documented endpoint path matches exactly what integrators/QA were
    // told to expect. Same permission:manage-templates gate as every
    // other template-management action.
    Route::middleware('permission:manage-templates')->post('/admin/templates/{id}/test', [MessageTemplateController::class, 'test']);

    // Super Admin WhatsApp Device Integration — device overview across
    // every tenant. Deliberately `role:super_admin`, NOT
    // `permission:manage-accounts` (what this route used until the
    // WhatsApp production-readiness audit caught it) — `adminIndex()`
    // returns EVERY tenant's device status/company name completely
    // unscoped (no agent_id filter at all, unlike AccountController's
    // callerAgentScopeId() pattern), and manage-accounts is ALSO held by
    // Agent (RolePermissionSeeder, added in the later 3-Tier Hierarchy
    // phase for a different reason — managing its own Sub-Client
    // accounts). Sharing manage-accounts here let any Agent see every
    // OTHER Agent's/direct client's WhatsApp connection status too — a
    // real cross-tenant information-disclosure gap this route's own
    // original docblock never anticipated. The actual link/disconnect/
    // reconnect actions reuse the existing tenant-scoped /whatsapp/*
    // routes below with ?account_id=, so only the listing endpoint lives
    // here. See WhatsAppController::adminIndex()'s docblock for the
    // disclosed "every tenant's device" interpretation.
    Route::middleware('role:super_admin')->get('/admin/whatsapp/devices', [WhatsAppController::class, 'adminIndex']);

    // Public API authorized-server binding - Super Admin only: view bindings, decide server-change requests,
    // revoke / re-bind a server, disable a key's API access. Never returns a key, credential or hash.
    Route::middleware('role:super_admin')->prefix('admin/api-access')->group(function () {
        Route::get('/', [ApiKeyBindingAdminController::class, 'index']);
        // Phase 4 Task 14 -- must be registered before the /{keyId}/... routes below so the literal
        // path segment is never swallowed by the {keyId} wildcard.
        Route::get('/legacy-retirement-gate', [ApiKeyBindingAdminController::class, 'legacyRetirementGate']);
        Route::get('/change-requests', [ApiKeyBindingAdminController::class, 'changeRequests']);
        Route::post('/change-requests/{requestId}/approve', [ApiKeyBindingAdminController::class, 'approve'])->whereNumber('requestId');
        Route::post('/change-requests/{requestId}/reject', [ApiKeyBindingAdminController::class, 'reject'])->whereNumber('requestId');
        Route::post('/{keyId}/revoke', [ApiKeyBindingAdminController::class, 'revoke'])->whereNumber('keyId');
        // Phase 4 Task 12 — Super Admin equivalent of the tenant-only DELETE /api/developer/api-keys/{id}.
        Route::delete('/{keyId}', [ApiKeyBindingAdminController::class, 'destroy'])->whereNumber('keyId');
        Route::post('/{keyId}/rebind', [ApiKeyBindingAdminController::class, 'rebind'])->whereNumber('keyId');
        Route::post('/{keyId}/disable', [ApiKeyBindingAdminController::class, 'disable'])->whereNumber('keyId');
        Route::post('/{keyId}/enable', [ApiKeyBindingAdminController::class, 'enable'])->whereNumber('keyId');
        // Phase 4 Task 9
        Route::post('/{keyId}/cooldown', [ApiKeyBindingAdminController::class, 'overrideCooldown'])->whereNumber('keyId');
        Route::get('/{keyId}/events', [ApiKeyBindingAdminController::class, 'events'])->whereNumber('keyId');
    });

    // Super Admin WhatsApp Device Integration — the Super Admin's OWN
    // scannable WhatsApp test device (Account::platformDevice()), used by
    // MessageTemplateController::test() to fire test-sends for ANY
    // template. Deliberately `role:super_admin`, same fix and same
    // reasoning as the listing route above — and doubly so here: letting
    // Agent reach this at all would mean an Agent could start-session or
    // LOG OUT the one shared device every tenant's template approval
    // depends on, exactly the "cross-tenant abuse surface" that
    // MessageTemplateController::test()'s own docblock already explicitly
    // excludes Agent from via a DIFFERENT path (the test-fire endpoint) —
    // this self-device group was the gap that same exclusion missed. See
    // WhatsAppController::selfDeviceStatus()'s docblock for why these
    // don't reuse the generic per-tenant /whatsapp/* routes below.
    Route::middleware('role:super_admin')->prefix('admin/whatsapp/self-device')->group(function () {
        Route::get('/', [WhatsAppController::class, 'selfDeviceStatus']);
        Route::post('/start-session', [WhatsAppController::class, 'selfDeviceStartSession']);
        Route::post('/logout', [WhatsAppController::class, 'selfDeviceLogout']);
    });

    // Module 8: platform's own Razorpay/Stripe merchant credential vault
    // (used to COLLECT payments FROM tenants) — a distinct, dedicated
    // permission (manage-billing-settings) from manage-accounts, so this
    // can later be delegated to a finance role without also granting full
    // tenant/account management. Not tenant-scoped, so it sits alongside
    // /admin/accounts rather than inside tenant.isolation.
    Route::middleware('permission:manage-billing-settings')->prefix('admin/billing')->group(function () {
        Route::get('/gateway-settings', [GatewaySettingsController::class, 'index']);
        Route::post('/gateway-settings/phonepe/test', [GatewaySettingsController::class, 'testPhonePe']);
        Route::post('/gateway-settings/{gateway}', [GatewaySettingsController::class, 'update']);

        // Dynamic System & Mail Configuration — Super Admin SMTP setup,
        // same 'Admin Gateway Settings' screen/permission as the payment
        // gateway credentials above.
        Route::get('/mail-settings', [MailSettingsController::class, 'show']);
        Route::put('/mail-settings', [MailSettingsController::class, 'update']);
        Route::post('/mail-settings/test', [MailSettingsController::class, 'sendTest']);
    });

    // Quota Exhaustion Request Workflow — Super Admin AND Agent
    // review/approval (Agent-Routed Quota Top-Up Requests). Gated on
    // manage-accounts, not manage-billing-settings, on purpose: an Agent
    // already holds manage-accounts (same tier as /admin/accounts) but
    // must never reach true platform settings (gateway/mail credentials
    // above), which stay manage-billing-settings-only. Super Admin holds
    // both permissions via PERMISSIONS, so this is a pure widening, not a
    // narrowing, of who can reach this group. QuotaRequestController
    // itself scopes an Agent caller to only its OWN Sub-Clients'
    // requests (index()) and refuses to approve any other tenant's
    // (approve()) — a directly-onboarded Admin (Account::agent_id ===
    // null) is only ever reachable by Super Admin.
    Route::middleware('permission:manage-accounts')->prefix('admin/quota-requests')->group(function () {
        Route::get('/', [QuotaRequestController::class, 'index']);
        Route::post('/{id}/approve', [QuotaRequestController::class, 'approve']);
        // QA fixes (2026-10-14): a request can be turned down (it used to stay pending forever).
        Route::post('/{id}/reject', [QuotaRequestController::class, 'reject'])->whereNumber('id');
    });

    // Social Media Marketing & Meta Ads Automation Expansion (Phase 1).
    // Platform-level Meta/LinkedIn/Google OAuth App credential vault —
    // same tier and shape as /admin/billing/gateway-settings above, its
    // own dedicated permission (manage-social-settings) rather than
    // manage-billing-settings so it can be delegated separately.
    Route::middleware('permission:manage-social-settings')->prefix('admin/social')->group(function () {
        Route::get('/provider-configs', [SocialGatewayController::class, 'index']);
        Route::post('/provider-configs/{provider}', [SocialGatewayController::class, 'update']);
    });

    // Phase 8 Task 12 (continued) — platform-level AI provider/model
    // settings (AiGatewayController), same shape and tier as the
    // Social provider-configs group just above.
    Route::middleware('permission:manage-ai-settings')->prefix('admin/ai')->group(function () {
        Route::get('/provider-settings', [AiGatewayController::class, 'index']);
        Route::post('/provider-settings/{provider}', [AiGatewayController::class, 'update']);
    });
});
