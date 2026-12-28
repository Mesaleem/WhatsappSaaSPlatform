import TourHost from '../../tours/TourHost';
import { useCallback, useEffect, useMemo, useRef, useState, type ComponentType } from 'react';
import { NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';
import AppErrorBoundary from '../common/AppErrorBoundary';
import {
  Lock,
  BarChart3,
  Bot,
  Building2,
  ChevronsLeft,
  ChevronsRight,
  ClipboardList,
  Columns3,
  Handshake,
  ListChecks,
  FileText,
  Wallet,
  Package,
  SlidersHorizontal,
  TrendingUp,
  GraduationCap,
  PieChart,
  Code2,
  Contact,
  CreditCard,
  Activity,
  History,
  Inbox,
  LayoutDashboard,
  Layers,
  Puzzle,
  Megaphone,
  MessageSquare,
  QrCode,
  FileBarChart,
  Rocket,
  Send,
  Settings,
  Share2,
  Smartphone,
  Sparkles,
  Tags,
  Target,
  UserSearch,
  Users,
  Zap,
  X,
  Globe,
  Headset,
  LifeBuoy,
} from 'lucide-react';
import { useAuth } from '../../core/context/AuthContext';
import { useTenant } from '../../core/context/TenantContext';
import { useEffectiveHasModule } from '../../core/hooks/useEffectiveHasModule';
import type { AccountModule } from '../../types/account';
import { indigo, NAV_TINTS, activeGradient, type Tint } from '../../theme/signalIndigo';
import Header from './Header';
import LogoMark from '../common/LogoMark';
import { ThemeProvider } from '../../core/theme/ThemeContext';
import { usePageTitle } from '../../utils/usePageTitle';
import { hasIndustryModule } from './industryNav';
import { useIndustryModuleKeys } from './useIndustryModuleKeys';

/** Automatic /auth/me refreshes (navigation, tab focus) happen at most this often. */
const AUTO_REFRESH_MIN_MS = 30_000;

interface NavItem {
  label: string;
  to: string;
  icon: ComponentType<{ className?: string }>;
  tint: Tint;
  /** Omit to show for any authenticated user (e.g. Dashboard, WhatsApp Setup). */
  permission?: string;
  /** Phase 10 Task 3 — shown when the user holds ANY of these (the backend's `permission:a|b`). */
  anyPermission?: string[];
  /**
   * Shown to a user with a tenant account_id, OR to Super Admin/Agent once
   * they've selected a client/the platform device in the header switcher
   * (hasAccount in AppLayout follows "own account, or the selection", same
   * pattern as hasModule) — hidden for Super Admin in Global View, unless
   * `alwaysForSuperAdmin` also overrides that below.
   */
  requiresAccount?: boolean;
  /**
   * Overrides requiresAccount's Global-View gate for Super Admin only —
   * shown unconditionally, like Dashboard/Plans, no selection needed.
   * "Send Notification" is the only item using this (explicitly
   * requested); "WhatsApp Setup" deliberately does NOT get it — Device
   * Settings is Super Admin's own dedicated connect screen for the same
   * platform-device row, so a duplicate entry point here was asked to
   * stay out. Meaningless (never checked) for anyone but Super Admin.
   */
  alwaysForSuperAdmin?: boolean;
  /** Only shown to Super Admin, regardless of permission. */
  superAdminOnly?: boolean;
  /**
   * 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 3 UI) — shown
   * only to a user whose own account_type is 'agent' (never Super
   * Admin, regardless of any other flag). "My Clients" is the only
   * item using this today; it deliberately points at the same
   * `/admin/accounts` route as the Super-Admin-only "Manage Clients"
   * item above (AccountsPage itself already renders correctly for
   * either viewer — Phase 1's ownedByAgent() scoping and Phase 3's
   * AccountsPage "Filter by Agent" UI both key off the caller's own
   * type server/client-side, not off which nav item was clicked) —
   * see isNavItemVisible/resolvePageTitle below for how the resulting
   * duplicate `to` is handled safely.
   */
  agentOnly?: boolean;
  /**
   * Hidden from Super Admin even though they hold the permission (Super
   * Admin bypasses ordinary permission checks — see isNavItemVisible
   * below). Send Alert is the only item using this: Super Admin now
   * tests templates from Template Manager's "Send Template" action
   * (through their own scanned device), not the per-client Send Alert
   * flow.
   */
  hiddenForSuperAdmin?: boolean;
  /**
   * Absolute Super Admin Control — hidden for a non-Super-Admin whose
   * account has this module disabled (Account.allowed_modules). Super
   * Admin is never affected by this, even while a client is selected.
   */
  requiresModule?: AccountModule;
  /**
   * Phase 6 CRM Task 8 — hide unless the /auth/me `capabilities` map grants
   * this slug (Super Admin bypasses). Same rule as ProtectedRoute's
   * `capability` prop; UX only, capability.guard is the boundary.
   */
  requiresCapability?: string;
  /** Phase 11 Task 1 — "industry.module" key that must be in /auth/me `industry_modules` (Super Admin has no own account, so never sees these). */
  requiresIndustryModule?: string;
  /** Only on a plan that runs on the official Meta API (account.engine_type 'meta'); Super Admin always sees it. */
  requiresMetaEngine?: boolean;
  /** Hidden on a Meta-engine plan, where a Meta-named item replaces it (e.g. WhatsApp Setup -> Channels). */
  hideForMetaEngine?: boolean;
  /**
   * Social Media Marketing & Meta Ads Automation Expansion (Phase 1).
   * Hides this item for the listed exact role slugs, regardless of
   * `permission`. Needed ONLY for items with no `permission` gate of
   * their own (e.g. "WhatsApp Setup" is requiresAccount-only, so a
   * social_marketer would otherwise see it) — every other item in this
   * spec (Billing, Developer API) is already hidden for social_marketer
   * automatically, because that role simply isn't granted those
   * permissions (RolePermissionSeeder). Never checked for Super Admin
   * (superAdminOnly items aside, Super Admin bypasses ordinary gates).
   */
  hiddenForRoles?: string[];
}

/**
 * Single source of truth for both the sidebar's link list AND the header's
 * dynamic page title (matched by the longest `to` prefix of the current
 * path) — one array instead of two, so a new nav item can never desync
 * from the title lookup. Each item's `tint` is a deliberate, semantic
 * color (see theme/signalIndigo.ts) — not a decorative cycle.
 */
/**
 * Absolute Super Admin Control — every item below whose feature maps to
 * an Account::MODULES slug now carries `requiresModule` so a disabled
 * module is hidden regardless of the viewer's permission (this is the
 * fix for the reported "Developer API" bug: the permission check alone
 * was never enough, since a role can hold a permission while the tenant
 * account has the matching module turned off). 'Dashboard' is
 * deliberately exempt — it's the app's landing/fallback route (see
 * UnauthorizedPage's "Back to dashboard" link and the catch-all "*"
 * redirect in App.tsx), so gating it risks locking an account out with
 * nowhere left to land; disabling it was already a no-op everywhere else
 * in the app before this fix and remains one now, by design.
 */
/**
 * [Bug fix, disclosed - Sidebar/Social-Suite module gating gap]:
 * 'Social Accounts' was the only Social Suite nav item that actually
 * carried `requiresModule` (see the "closes a previously-disclosed gap"
 * comment on Account::MODULES' 'social_accounts' slug) - the other five
 * Social Suite items (Meta Ads Launcher, Social Inbox, Comment Rules,
 * Instant Lead CRM, Social Reports) were gated ONLY by `permission`, with
 * no `requiresModule` at all. RolePermissionSeeder grants their
 * underlying permissions (launch-meta-ads, manage-social-leads,
 * manage-comment-automation, view-social-analytics) to 'admin' /
 * 'social_marketer' UNCONDITIONALLY - a role grant, not a per-tenant
 * setting - so disabling the Social Media suite for a client's account
 * (Account.allowed_modules, via Module & Feature Access / applySocialPlan())
 * never hid these five items: the permission check alone was always
 * satisfied regardless of the tenant's module state. This is the
 * confirmed root cause of "customer still sees Social Media items after
 * Social Media is disabled" - NOT a permission cache or localStorage
 * staleness issue (Account's model cache already invalidates correctly
 * on save, /auth/me and login() already return a fresh
 * `account.allowed_modules` on every call, and this file's own
 * `hasModule`-driven useMemo already recomputes whenever `user` changes -
 * all verified by reading the full chain end-to-end before this fix).
 * Each item now carries its own SOCIAL_SUITE_MODULES slug, matching
 * 'Social Accounts' exactly.
 */
const NAV_ITEMS: NavItem[] = [
  { label: 'Dashboard', to: '/', icon: LayoutDashboard, tint: NAV_TINTS.dashboard },
  { label: 'Analytics', to: '/analytics', icon: BarChart3, tint: NAV_TINTS.analytics, permission: 'view-analytics', requiresModule: 'analytics' },
  // [New feature, disclosed]: "view-logs" (row-level recipient PII), not
  // "view-analytics" — see App.tsx's route comment for the full
  // reasoning. Message Logs Governance Fix: requiresModule was
  // 'analytics' (piggybacked on the Analytics page's gate, itself a
  // correction of the request's literal, nonexistent 'whatsapp' slug);
  // now its own 'message_logs' slug under WHATSAPP_SUITE_MODULES, so a
  // Super Admin can toggle it independently in "Module & Feature Access".
  { label: 'Message Logs', to: '/message-logs', icon: ClipboardList, tint: NAV_TINTS.analytics, permission: 'view-logs', requiresModule: 'message_logs' },
  // Advanced Broadcast Engine + Mail Template Manager — super_admin
  // (via PERMISSIONS) and admin only.
  { label: 'Notifications', to: '/notifications', icon: Megaphone, tint: NAV_TINTS.chatbot, permission: 'manage-notifications', requiresModule: 'notifications' },
  { label: 'Manage Clients', to: '/admin/accounts', icon: Building2, tint: NAV_TINTS.accounts, superAdminOnly: true },
  // Customer support (2026-10-18): complaints from the website chatbot and Help & Support.
  { label: 'Support Tickets', to: '/admin/support', icon: Headset, tint: NAV_TINTS.accounts, superAdminOnly: true },
  { label: 'My Clients', to: '/admin/accounts', icon: Building2, tint: NAV_TINTS.accounts, agentOnly: true },
  { label: 'Team Users', to: '/users', icon: Users, tint: NAV_TINTS.team, permission: 'manage-team', requiresModule: 'team_management' },
  // [Bugfix, disclosed]: hiddenForSuperAdmin added -- requiresAccount's
  // hasAccount check (user.account_id OR selectedAccountId) treats the
  // Platform Device the same as any real client, so this item re-appeared
  // the moment Super Admin selected it in the header switcher, even though
  // the alwaysForSuperAdmin docblock above already says it was asked to
  // stay out for Super Admin entirely -- Device Settings is Super Admin's
  // one connect screen for its own device AND every client's (see its own
  // page docblock), so there is no case where Super Admin still needs this
  // duplicate entry point. Unaffected for every non-Super-Admin caller.
  // QA fixes (2026-10-14): connecting / disconnecting is admin-level (manage-whatsapp-setup).
  { label: 'WhatsApp Setup', to: '/settings/whatsapp', icon: QrCode, tint: NAV_TINTS.whatsapp, permission: 'manage-whatsapp-setup', requiresAccount: true, requiresModule: 'whatsapp_setup', hiddenForRoles: ['social_marketer'], hiddenForSuperAdmin: true, hideForMetaEngine: true },
  // Meta plans (2026-10-18, like Connexxa): the same setup page, named for what it holds -- the connected numbers.
  { label: 'Channels', to: '/channels', icon: Smartphone, tint: NAV_TINTS.whatsapp, permission: 'manage-whatsapp-setup', requiresAccount: true, requiresModule: 'whatsapp_setup', hiddenForRoles: ['social_marketer'], hiddenForSuperAdmin: true, requiresMetaEngine: true },
  // [Bugfix, disclosed]: hiddenForSuperAdmin dropped - Super Admin already
  // holds 'send-messages' (PERMISSIONS) and the /alerts/send route has no
  // extra guard, so this was reachable by direct URL even while hidden
  // from the sidebar; SendAlertPage.tsx already drives its number/template
  // list off TenantContext's selectedAccountId, same as every other
  // Agent-facing page, so it works for Super Admin the moment a client is
  // selected. requiresAccount added instead, so it only shows once a
  // client is actually selected (same "WhatsApp Setup" pattern just above).
  // [Behavior change, disclosed, explicitly requested]: visible for Super
  // Admin ALWAYS (Global View too, no switch needed) - unlike WhatsApp
  // Setup just above, which Super Admin deliberately does NOT get this
  // treatment for: Device Settings is already Super Admin's dedicated
  // connect/reconnect screen for "Your WhatsApp Test Device" (same
  // platform-device row), so a second, redundant entry point here was
  // explicitly asked to stay out. alwaysForSuperAdmin is scoped to this
  // ONE item - see isNavItemVisible's requiresAccount check.
  { label: 'Send Notification', to: '/alerts/send', icon: Send, tint: NAV_TINTS.send, requiresAccount: true, alwaysForSuperAdmin: true, permission: 'send-messages', requiresModule: 'send_alert' },
  // QA fixes (2026-10-14): customers' WhatsApp conversations, with replies.
  // Meta plans (2026-10-18): own templates with Meta's status, and bulk template sending.
  { label: 'Meta Templates', to: '/meta-templates', icon: FileText, tint: NAV_TINTS.send, requiresAccount: true, permission: 'send-messages', requiresModule: 'send_alert', hiddenForSuperAdmin: true, requiresMetaEngine: true },
  { label: 'Broadcast', to: '/broadcast', icon: Megaphone, tint: NAV_TINTS.send, requiresAccount: true, permission: 'send-messages', requiresModule: 'send_alert', hiddenForSuperAdmin: true, requiresMetaEngine: true },
  { label: 'WhatsApp Inbox', to: '/whatsapp/inbox', icon: Inbox, tint: NAV_TINTS.whatsapp, requiresAccount: true, permission: 'send-messages', requiresModule: 'send_alert' },
  // Group Messaging — Module-to-UI Sync architecture rule (explicit
  // instruction): gated by requiresModule: 'contact_groups' like every
  // other module-backed item in this list. [Disclosed, superseded
  // behavior]: this item previously omitted requiresModule on purpose,
  // specifically so ContactGroupsPage's locked-upsell card (for a
  // tenant without this paid addon) stayed reachable through normal
  // sidebar navigation. Adding requiresModule here is a real,
  // intentional behavior change, not a bugfix: a tenant WITHOUT
  // 'contact_groups' no longer sees this item in the sidebar at all,
  // so they can no longer discover the locked/upsell card by
  // browsing — only by a direct URL/bookmark (App.tsx's route still
  // has no `module` guard, left as-is, so that direct link still
  // renders the locked card rather than a 403). Icon kept as `Contact`
  // rather than the requested `Users` — 'Team Users' below already
  // uses the Users icon; reusing it here would make two different
  // sidebar items visually identical.
  { label: 'Contact Groups', to: '/contact-groups', icon: Contact, tint: NAV_TINTS.whatsapp, permission: 'send-messages', requiresModule: 'contact_groups' },
  // Dynamic Templates & Variables System — Template Designer & Approval
  // Panel. Tiered Template Approval Workflow for 3-Tier Hierarchy widened
  // this from Super-Admin-only to also an Agent (Reseller) reviewing
  // their own Sub-Clients' submissions -- `permission` (not
  // `superAdminOnly`, which would hide it from every non-Super-Admin
  // unconditionally) is the correct gate here: Super Admin bypasses the
  // permission check as usual, and 'manage-templates' is now seeded onto
  // the 'agent' role too (RolePermissionSeeder) -- so visibility here
  // stays in lockstep with the backend's own Super-Admin-or-Agent gate
  // (MessageTemplateController) without a second flag to keep in sync.
  // 2026-10-19 (owner request): QR and Meta templates are managed apart.
  { label: 'QR Templates', to: '/admin/templates', icon: Sparkles, tint: NAV_TINTS.accounts, permission: 'manage-templates' },
  { label: 'Meta Templates', to: '/admin/templates/meta', icon: FileText, tint: NAV_TINTS.accounts, permission: 'manage-templates', superAdminOnly: true },
  // whatsapp.view (Team permission matrix) opens the rules too, like the API (QA fixes, 2026-10-14).
  { label: 'Chatbot Rules', to: '/chatbot', icon: Bot, tint: NAV_TINTS.chatbot, anyPermission: ['manage-chatbot', 'whatsapp.view'], requiresModule: 'chatbot' },
  // Module 5 — No-Code WhatsApp Journey Builder. Same permission/module
  // tier as Chatbot Rules directly above (see routes/api.php's docblock
  // for why this reuses that tier rather than a new permission slug).
  // QA fixes (2026-10-14): journeys need the journey_automation capability (the API refuses without it).
  { label: 'Journey Builder', to: '/chatbot/journeys', icon: Target, tint: NAV_TINTS.chatbot, anyPermission: ['manage-chatbot', 'whatsapp.view'], requiresModule: 'chatbot', requiresCapability: 'journey_automation' },
  // Meta WhatsApp Flows -- in-chat forms (2026-10-18): Meta plans only.
  { label: 'WhatsApp Flows', to: '/whatsapp/meta-flows', icon: ClipboardList, tint: NAV_TINTS.chatbot, anyPermission: ['manage-chatbot', 'whatsapp.view'], requiresModule: 'chatbot', requiresCapability: 'journey_automation', requiresMetaEngine: true },
  { label: 'Developer API', to: '/developer', icon: Code2, tint: NAV_TINTS.developer, permission: 'manage-developer-settings', requiresModule: 'developer_api' },
  // Social Media Marketing & Meta Ads Automation Expansion (Phase 1).
  // "Module & Feature Access" modal reorganization: 'social_accounts' is
  // now a real ACCOUNT_MODULES slug (Social Media Suite), closing the
  // gap disclosed in an earlier task — this nav item is gated the same
  // way every other module-backed item above it is.
  // Phase 9 Task 1 — the connection routes now require the existing `social` capability (capability.guard:social); the nav mirrors it.
  { label: 'Social Accounts', to: '/social/accounts', icon: Share2, tint: NAV_TINTS.social, permission: 'manage-social-accounts', requiresModule: 'social_accounts', requiresCapability: 'social' },
  // Social Media Marketing & Meta Ads Automation Expansion (Phase 4).
  // QA fixes (2026-10-14): the social capability too, like the API.
  { label: 'Social Inbox', to: '/social/inbox', icon: Inbox, tint: NAV_TINTS.social, permission: 'manage-social-leads', requiresModule: 'social_inbox', requiresCapability: 'social' },
  { label: 'Comment Rules', to: '/social/comment-rules', icon: MessageSquare, tint: NAV_TINTS.social, permission: 'manage-comment-automation', requiresModule: 'comment_automation', requiresCapability: 'social' },
  // Phase 9 Task 5 — same gates as /api/social/analytics/* (view-only analytics users see it too).
  { label: 'Social Analytics', to: '/social/analytics', icon: PieChart, tint: NAV_TINTS.social, permission: 'view-social-analytics', requiresModule: 'social_accounts', requiresCapability: 'social' },
  { label: 'Social Reports', to: '/social/reports', icon: FileBarChart, tint: NAV_TINTS.social, permission: 'view-social-analytics', requiresModule: 'reports', requiresCapability: 'social' },
  // Social Media Marketing & Meta Ads Automation Expansion (Phase 3).
  { label: 'Meta Ads Launcher', to: '/social/ads', icon: Rocket, tint: NAV_TINTS.social, anyPermission: ['launch-meta-ads', 'social_ads.view'], requiresModule: 'meta_ads', requiresCapability: 'ads' },
  { label: 'Ads Dashboard', to: '/social/ads/dashboard', icon: BarChart3, tint: NAV_TINTS.social, anyPermission: ['launch-meta-ads', 'social_ads.view'], requiresModule: 'meta_ads', requiresCapability: 'ads' },
  // Meta lead-ad leads need a connected Page (social), not only the CRM (QA fixes, 2026-10-14).
  { label: 'Instant Lead CRM', to: '/social/leads', icon: UserSearch, tint: NAV_TINTS.social, permission: 'manage-social-leads', requiresModule: 'lead_crm', requiresCapability: 'social' },
  // Social Media Marketing & Meta Ads Automation Expansion — Final Phase.
  // Phase 6 CRM Task 8 — the CRM frontend. Same three gates the backend
  // puts on every /api/crm/* route: manage-crm + lead_crm module + crm
  // capability.
  { label: 'CRM Leads', to: '/crm/leads', icon: UserSearch, tint: NAV_TINTS.social, permission: 'manage-crm', requiresModule: 'lead_crm', requiresCapability: 'crm' },
  { label: 'CRM Pipeline', to: '/crm/pipeline', icon: Columns3, tint: NAV_TINTS.social, permission: 'manage-crm', requiresModule: 'lead_crm', requiresCapability: 'crm' },
  // CRM Sales Phase 1 — deals (the sale pipeline), follow-up tasks and customer companies; same three gates.
  { label: 'CRM Deals', to: '/crm/deals', icon: Handshake, tint: NAV_TINTS.social, permission: 'manage-crm', requiresModule: 'lead_crm', requiresCapability: 'crm' },
  { label: 'CRM Tasks', to: '/crm/tasks', icon: ListChecks, tint: NAV_TINTS.social, permission: 'manage-crm', requiresModule: 'lead_crm', requiresCapability: 'crm' },
  { label: 'CRM Contacts', to: '/crm/contacts', icon: Contact, tint: NAV_TINTS.social, permission: 'manage-crm', requiresModule: 'lead_crm', requiresCapability: 'crm' },
  { label: 'CRM Companies', to: '/crm/companies', icon: Building2, tint: NAV_TINTS.social, permission: 'manage-crm', requiresModule: 'lead_crm', requiresCapability: 'crm' },
  // CRM Sales Phases 2–6 — documents and money; the CRM gates plus manage-crm-documents / manage-crm-payments.
  { label: 'Sales Dashboard', to: '/crm/sales', icon: TrendingUp, tint: NAV_TINTS.social, permission: 'manage-crm-documents', requiresModule: 'lead_crm', requiresCapability: 'crm' },
  { label: 'Quotes & Invoices', to: '/crm/documents', icon: FileText, tint: NAV_TINTS.social, permission: 'manage-crm-documents', requiresModule: 'lead_crm', requiresCapability: 'crm' },
  { label: 'Payments Received', to: '/crm/payments', icon: Wallet, tint: NAV_TINTS.social, permission: 'manage-crm-payments', requiresModule: 'lead_crm', requiresCapability: 'crm' },
  { label: 'Products', to: '/crm/products', icon: Package, tint: NAV_TINTS.social, permission: 'manage-crm-documents', requiresModule: 'lead_crm', requiresCapability: 'crm' },
  { label: 'Sales Settings', to: '/crm/settings', icon: SlidersHorizontal, tint: NAV_TINTS.social, permission: 'manage-crm-documents', requiresModule: 'lead_crm', requiresCapability: 'crm' },
  { label: 'CRM Tags', to: '/crm/tags', icon: Tags, tint: NAV_TINTS.social, permission: 'manage-crm', requiresModule: 'lead_crm', requiresCapability: 'crm' },
  // Phase 6 CRM Task 12 — same three gates; the API is GET /api/crm/analytics.
  { label: 'CRM Analytics', to: '/crm/analytics', icon: PieChart, tint: NAV_TINTS.social, permission: 'manage-crm', requiresModule: 'lead_crm', requiresCapability: 'crm' },
  // Phase 11 — the "Industry" group sits HERE (after CRM, before Administration/Billing). Each shipped industry
  // module adds one item with `requiresIndustryModule: '<industry>.<module>'` plus its own permission.
  // Education (Task 2): Students and Classes/Batches are one landing page, gated by the students module key.
  { label: 'Education', to: '/education', icon: GraduationCap, tint: NAV_TINTS.social, permission: 'view-education', requiresIndustryModule: 'education.students' },
  { label: 'Billing & Plans', to: '/billing', icon: CreditCard, tint: NAV_TINTS.billing, permission: 'manage-subscriptions', requiresModule: 'billing' },
  { label: 'Add-ons', to: '/add-ons', icon: Puzzle, tint: NAV_TINTS.billing, permission: 'manage-subscriptions', requiresModule: 'billing' },
  // BUILD: Fully Dynamic Categorized Route Master & Nested Permission
  // Matrix UI — Super-Admin-only, same tier as the other platform-admin
  // nav items above/below it.
  // Phase 5 Task 12 — plan management, Super Admin only.
  { label: 'Plans', to: '/admin/plans', icon: Layers, tint: NAV_TINTS.gateway, superAdminOnly: true },
  { label: 'Payment Gateway Settings', to: '/admin/billing/gateway-settings', icon: Settings, tint: NAV_TINTS.gateway, superAdminOnly: true },
  // Social Media Marketing & Meta Ads Automation Expansion (Phase 2).
  { label: 'Social Gateway Settings', to: '/admin/social-settings', icon: Settings, tint: NAV_TINTS.social, superAdminOnly: true },
  // Phase 8 Task 12 (continued) — platform AI provider/model settings, same tier as the two gateway-settings items above.
  { label: 'AI Gateway Settings', to: '/admin/ai-settings', icon: Bot, tint: NAV_TINTS.gateway, superAdminOnly: true },
  // Public marketing website: page text, pricing intro, legal pages, contact-form inbox.
  { label: 'Website Content', to: '/admin/website', icon: Globe, tint: NAV_TINTS.gateway, superAdminOnly: true },
  { label: 'Website Analytics', to: '/admin/website/analytics', icon: BarChart3, tint: NAV_TINTS.gateway, superAdminOnly: true },
  // Super Admin WhatsApp Device Integration — link/view/disconnect/reconnect any client's device from one screen.
  { label: 'Device Settings', to: '/admin/device-settings', icon: Smartphone, tint: NAV_TINTS.whatsapp, superAdminOnly: true },
  { label: 'API Access', to: '/admin/api-access', icon: Settings, tint: NAV_TINTS.gateway, superAdminOnly: true },
  // IMPLEMENT: Dynamic Route Master with Super-Admin Bypass & Global
  // Audit Tracking — requirement 4. Labeled 'Activity Logs' (not 'Audit
  // Logs', which already exists below for login history) so the two
  // distinct audit surfaces are never confused in the sidebar.
  { label: 'Activity Logs', to: '/admin/audit-logs', icon: Activity, tint: NAV_TINTS.gateway, superAdminOnly: true },
  // Role-Based Login Audit Logging Architecture — held by all three
  // default roles (RolePermissionSeeder), scoped per-role server-side.
  { label: 'Audit Logs', to: '/audit-logs', icon: History, tint: NAV_TINTS.gateway, permission: 'view-audit-logs' },
  // Quota Exhaustion Request Workflow & Custom Invoice Generation —
  // Agent-Routed Quota Top-Up Requests widened this from Super-Admin-only
  // to also an Agent reviewing its own Sub-Clients' requests. permission
  // (not superAdminOnly, which would hide it from every non-Super-Admin
  // unconditionally) is the correct gate here, same precedent as
  // Template Manager above: Super Admin bypasses the permission check as
  // usual, and manage-accounts is what an Agent already holds — this
  // stays in lockstep with the backend's own Super-Admin-or-owning-Agent
  // gate (QuotaRequestController) without a second flag to keep in sync.
  { label: 'Quota Top-Up Requests', to: '/admin/quota-requests', icon: Zap, tint: NAV_TINTS.billing, permission: 'manage-accounts' },
  // Customer support (2026-10-18): every signed-in user can raise and follow complaints (no plan or
  // permission needed -- a client whose plan lapsed most needs it). The Super Admin has the queue instead.
  { label: 'Help & Support', to: '/support', icon: LifeBuoy, tint: NAV_TINTS.dashboard, hiddenForSuperAdmin: true },
];

/**
 * Sidebar Dual-Highlight Fix (2026-09-16) — [Bugfix, disclosed, root
 * cause]: react-router's <NavLink> without `end` treats ANY pathname
 * that starts with its own `to` as active, including a deeper nested
 * route. 'Chatbot Rules' (`/chatbot`) and 'Journey Builder'
 * (`/chatbot/journeys`) are the one pair in NAV_ITEMS where this
 * actually collides — visiting Journey Builder made BOTH items light up,
 * since `/chatbot/journeys` starts with `/chatbot`. `resolvePageTitle`
 * below already avoids this exact trap via "longest matching prefix
 * wins"; the sidebar's `end` prop had no equivalent, so this gives it
 * one: true whenever some OTHER nav item is itself a deeper path under
 * this one (`other.to` starts with `${to}/`), which forces an exact-path
 * match for a route that would otherwise swallow its own child route's
 * highlight. Computed once here (NAV_ITEMS is a fixed module-level
 * constant, not per-render state) rather than inline in the JSX below.
 * No other pair in NAV_ITEMS is nested today, so this is a no-op change
 * in behavior for every item except Chatbot Rules; it also self-heals
 * for any future nav item added under an existing one, instead of
 * needing another one-off `to === '/chatbot'` special case.
 */
function hasNestedSibling(to: string): boolean {
  return NAV_ITEMS.some((other) => other.to !== to && other.to.startsWith(`${to}/`));
}

function isNavItemVisible(
  item: NavItem,
  opts: {
    isSuperAdmin: boolean;
    isAgent: boolean;
    hasAccount: boolean;
    hasPermission: (p: string) => boolean;
    hasModule: (m: AccountModule) => boolean;
    hasRole: (roleName: string) => boolean;
    hasCapability: (slug: string) => boolean;
    hasIndustryModule?: (key: string) => boolean;
    metaEngine?: boolean;
  },
): boolean {
  if (item.superAdminOnly) return opts.isSuperAdmin;
  if (item.agentOnly) return opts.isAgent;
  if (item.hiddenForSuperAdmin && opts.isSuperAdmin) return false;
  if (!opts.isSuperAdmin && item.hiddenForRoles?.some((role) => opts.hasRole(role))) return false;
  if (item.requiresAccount && !opts.hasAccount && !(item.alwaysForSuperAdmin && opts.isSuperAdmin)) return false;
  if (item.permission && !opts.isSuperAdmin && !opts.hasPermission(item.permission)) return false;
  if (item.anyPermission && !opts.isSuperAdmin && !item.anyPermission.some((p) => opts.hasPermission(p))) return false;
  if (item.requiresModule && !opts.isSuperAdmin && !opts.hasModule(item.requiresModule)) return false;
  if (item.requiresCapability && !opts.isSuperAdmin && !opts.hasCapability(item.requiresCapability)) return false;
  if (item.requiresIndustryModule && !(opts.hasIndustryModule?.(item.requiresIndustryModule) ?? false)) return false;
  if (item.requiresMetaEngine && !opts.isSuperAdmin && !opts.metaEngine) return false;
  if (item.hideForMetaEngine && !opts.isSuperAdmin && opts.metaEngine) return false;
  return true;
}

/** Longest matching `to` prefix wins, so "/admin/billing/gateway-settings" doesn't fall through to "/billing"'s title. */
function resolvePageTitle(pathname: string, items: NavItem[]): string {
  let best: NavItem | null = null;
  for (const item of items) {
    const matches = item.to === '/' ? pathname === '/' : pathname.startsWith(item.to);
    if (matches && (!best || item.to.length > best.to.length)) {
      best = item;
    }
  }
  return best?.label ?? 'Dashboard';
}

/** The logged-in app shell, with the user's chosen accent colour and light/dark mode. */
export default function AppLayout() {
  const { user } = useAuth();
  return (
    <ThemeProvider userId={user?.id}>
      <AppShell />
    </ThemeProvider>
  );
}

function AppShell() {
  const { user, hasPermission, isSuperAdmin, hasRole, refreshUser } = useAuth();
  // Tenant-aware nav gating: a Super Admin/Agent acting as a selected
  // client sees that client's modules (e.g. an Agent's onboarded client
  // with WhatsApp Setup enabled, even when the Agent's own account
  // doesn't have it) instead of always the caller's own account — same
  // "own account, or the selected client" pattern hasIndustryModuleKey
  // below already follows. See useEffectiveHasModule's own docblock.
  const hasModule = useEffectiveHasModule();
  const location = useLocation();
  const [isCollapsed, setIsCollapsed] = useState(false);
  const [mobileOpen, setMobileOpen] = useState(false);
  // Header "Refresh": re-mounts the current page so it fetches its data again, and
  // re-reads the signed-in user (plan, modules) -- no full browser reload needed.
  const [refreshKey, setRefreshKey] = useState(0);
  const refreshPage = useCallback(() => {
    setRefreshKey((k) => k + 1);
    void refreshUser();
  }, [refreshUser]);

  // The mobile drawer closes on every navigation and on Esc.
  useEffect(() => setMobileOpen(false), [location.pathname]);
  useEffect(() => {
    if (!mobileOpen) return;
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && setMobileOpen(false);
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [mobileOpen]);

  // [Bugfix, disclosed]: requiresAccount (e.g. "WhatsApp Setup") used only
  // the caller's OWN account_id, so it stayed hidden for a Super Admin no
  // matter which client was selected in the header switcher (Super Admin
  // has no account_id of its own) - unlike hasModule above, which already
  // follows "own account, or the selected client". An Agent was unaffected
  // (its own account_id is never null), so this only ever broke Super Admin.
  const { selectedAccountId } = useTenant();
  const superAdmin = isSuperAdmin();
  const hasAccount = !!(user?.account_id || selectedAccountId);
  // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 3 UI).
  const isAgent = !superAdmin && user?.account?.account_type === 'agent';

  // Absent map (older /auth/me) = no invented denial; see ProtectedRoute.
  const capabilities = user?.capabilities;
  const hasCapability = useCallback(
    (slug: string) => (capabilities ? Boolean(capabilities[slug]) : true),
    [capabilities],
  );

  // Phase 11 — usable "industry.module" keys for the account being viewed (own account, or the selected client).
  const { keys: industryKeys } = useIndustryModuleKeys();
  const hasIndustryModuleKey = useCallback((key: string) => hasIndustryModule(industryKeys, key), [industryKeys]);
  // Meta-only areas (WhatsApp Flows): the plan runs on the official Meta API.
  const metaEngine = user?.account?.engine_type === 'meta';

  const visibleItems = useMemo(
    () =>
      NAV_ITEMS.filter((item) =>
        isNavItemVisible(item, { isSuperAdmin: superAdmin, isAgent, hasAccount, hasPermission, hasModule, hasRole, hasCapability, hasIndustryModule: hasIndustryModuleKey, metaEngine }),
      ),
    [superAdmin, isAgent, hasAccount, hasPermission, hasModule, hasRole, hasCapability, hasIndustryModuleKey, metaEngine],
  );

  // Session Re-hydration & Refresh (Module-to-UI Sync architecture
  // rule). AppLayout is a layout route (App.tsx wraps every
  // authenticated page in this one instance via <Outlet/>) — it mounts
  // exactly ONCE per session and stays mounted across every in-app
  // navigation, so this is the correct single place for this, not any
  // one page. `visibleItems` above is already fully reactive to
  // `hasModule`/`user` (a plain useMemo, no stale local copy) — the gap
  // was never that computation, it was that nothing re-fetched
  // /auth/me after the initial login, so a Super Admin's change made
  // in another tab/session was invisible here until a hard refresh
  // remounted the whole app. Two triggers, no polling: every in-app
  // navigation (covers "toggled it, then just used the sidebar"), and
  // the browser tab regaining focus (covers "toggled it in another
  // tab, then switched back to this one without navigating anywhere
  // in it"). [Disclosed limit]: a tab left open and idle, never
  // navigated and never refocused, will not update on its own — true
  // push/polling would be needed for that and was not asked for here.
  // [Disclosed]: previously lived as a Dashboard-only mount effect;
  // consolidated here so it applies to every module-gated nav item,
  // not just the ones Dashboard happens to render.
  //
  // Scale (2026-10-14): both triggers are throttled to one /auth/me per
  // AUTO_REFRESH_MIN_MS, so clicking through ten pages or flicking between
  // tabs no longer sends ten requests per user. The header Refresh button
  // (refreshPage) and the explicit refreshUser() calls after a payment or a
  // profile change are not throttled.
  const lastAutoRefresh = useRef(0);
  const autoRefreshUser = useCallback(() => {
    const now = Date.now();
    if (now - lastAutoRefresh.current < AUTO_REFRESH_MIN_MS) return;
    lastAutoRefresh.current = now;
    void refreshUser();
  }, [refreshUser]);

  useEffect(() => {
    autoRefreshUser();
  }, [location.pathname, autoRefreshUser]);

  useEffect(() => {
    window.addEventListener('focus', autoRefreshUser);
    return () => window.removeEventListener('focus', autoRefreshUser);
  }, [autoRefreshUser]);

  // 2026-12-02 (owner): on the Free Trial the features of the paid plans stay in the menu, locked; a click
  // goes to Billing to upgrade. Only what the plan hides is shown locked - never what the person's role hides.
  const onTrial = !superAdmin && Boolean(user?.account?.on_trial);
  const navigate = useNavigate();
  const lockedItems = useMemo(() => {
    if (!onTrial) return [];
    const shown = new Set(visibleItems);
    return NAV_ITEMS.filter((item) => !shown.has(item) && !item.requiresMetaEngine
      && isNavItemVisible(item, { isSuperAdmin: false, isAgent, hasAccount, hasPermission: () => true, hasModule: () => true, hasRole, hasCapability: () => true, hasIndustryModule: () => true, metaEngine }));
  }, [onTrial, visibleItems, isAgent, hasAccount, hasRole, metaEngine]);

  const pageTitle = location.pathname === '/crm/lead-settings' ? 'Lead assignment & alerts' : resolvePageTitle(location.pathname, visibleItems);
  usePageTitle(pageTitle);

  // Below the lg breakpoint the sidebar is a slide-in drawer, opened from the
  // header's menu button and closed by a tap outside, Esc or any navigation.
  // "Collapsed" (icons only) is a desktop-only state.
  const collapsed = isCollapsed && !mobileOpen;

  return (
    <div className="flex h-[100dvh] overflow-hidden" style={{ background: indigo.canvas }}>
      {mobileOpen && (
        <div
          className="fixed inset-0 z-40 bg-slate-950/50 backdrop-blur-[1px] lg:hidden"
          onClick={() => setMobileOpen(false)}
          aria-hidden="true"
        />
      )}

      {/* Sidebar */}
      <aside
        id="app-sidebar"
        className={`fixed inset-y-0 left-0 z-50 flex w-72 max-w-[85vw] flex-col bg-white shadow-2xl transition-transform duration-200 lg:static lg:z-auto lg:max-w-none lg:flex-shrink-0 lg:translate-x-0 lg:shadow-none lg:transition-all ${
          mobileOpen ? 'translate-x-0' : '-translate-x-full'
        } ${collapsed ? 'lg:w-16' : 'lg:w-64'}`}
        style={{ borderRight: `1px solid ${indigo.border}` }}
        aria-label="Main navigation"
      >
        <div className="flex h-14 items-center gap-2.5 px-4" style={{ borderBottom: `1px solid ${indigo.border}` }}>
          <LogoMark className="h-7 w-7 flex-shrink-0" />
          {!collapsed && (
            <span className="truncate font-display text-sm font-bold" style={{ color: indigo.ink }}>
              WapHub
            </span>
          )}
          <button
            type="button"
            onClick={() => setMobileOpen(false)}
            className="ml-auto rounded-lg p-1.5 hover:bg-slate-100 lg:hidden"
            style={{ color: indigo.muted }}
            aria-label="Close menu"
          >
            <X className="h-5 w-5" />
          </button>
        </div>

        <nav className="flex-1 space-y-1 overflow-y-auto px-2.5 py-3">
          {visibleItems.map((item) => (
            <NavLink
              key={`${item.to}::${item.label}`}
              to={item.to}
              data-tour={'nav:' + item.to}
              end={item.to === '/' || hasNestedSibling(item.to)}
              className={({ isActive }) =>
                `flex items-center gap-3 rounded-xl px-2.5 py-2 text-sm font-medium transition ${
                  isActive ? 'font-semibold text-white' : 'hover:bg-slate-50'
                }`
              }
              style={({ isActive }) => ({
                background: isActive ? activeGradient : undefined,
                color: isActive ? '#FFFFFF' : indigo.ink,
              })}
              title={collapsed ? item.label : undefined}
            >
              {({ isActive }) => (
                <>
                  <span
                    className="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-lg"
                    style={{
                      background: isActive ? 'rgba(255,255,255,.22)' : item.tint.bg,
                      color: isActive ? '#FFFFFF' : item.tint.fg,
                    }}
                  >
                    <item.icon className="h-4 w-4" />
                  </span>
                  {!collapsed && <span className="truncate">{item.label}</span>}
                </>
              )}
            </NavLink>
          ))}
          {lockedItems.length > 0 && (
            <div className="mt-3 border-t pt-3" style={{ borderColor: indigo.border }} data-testid="trial-locked-nav">
              {!collapsed && <p className="px-2.5 pb-1 text-[11px] font-semibold uppercase tracking-wide" style={{ color: indigo.muted }}>Upgrade to unlock</p>}
              {lockedItems.map((item) => (
                <button
                  key={`locked::${item.to}::${item.label}`}
                  type="button"
                  onClick={() => { setMobileOpen(false); navigate(`/billing?upgrade=${encodeURIComponent(item.to)}`); }}
                  className="flex w-full items-center gap-3 rounded-xl px-2.5 py-2 text-left text-sm font-medium opacity-70 transition hover:bg-slate-50 hover:opacity-100"
                  style={{ color: indigo.muted }}
                  title={collapsed ? `${item.label} — upgrade to unlock` : 'Not in the free trial — upgrade to unlock'}
                  aria-label={`${item.label} (locked — upgrade)`}
                >
                  <span className="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-lg bg-slate-100">
                    <item.icon className="h-4 w-4" />
                  </span>
                  {!collapsed && <span className="flex-1 truncate">{item.label}</span>}
                  {!collapsed && <Lock className="h-3.5 w-3.5" />}
                </button>
              ))}
            </div>
          )}
        </nav>

        <div className="hidden p-2 lg:block" style={{ borderTop: `1px solid ${indigo.border}` }}>
          <button
            onClick={() => setIsCollapsed((v) => !v)}
            className="flex w-full items-center justify-center gap-2 rounded-lg px-3 py-2 text-xs font-medium hover:bg-slate-50"
            style={{ color: indigo.muted }}
          >
            {isCollapsed ? <ChevronsRight className="h-4 w-4" /> : <ChevronsLeft className="h-4 w-4" />}
            {!isCollapsed && 'Collapse'}
          </button>
        </div>
      </aside>

      {/* Main column */}
      <div className="flex min-w-0 flex-1 flex-col">
        <Header pageTitle={pageTitle} onOpenMenu={() => setMobileOpen(true)} menuOpen={mobileOpen} onRefresh={refreshPage} />

        <main className="flex-1 overflow-y-auto">
          {/* A page that fails keeps the sidebar and header; another page clears the error (2026-10-18). */}
          <AppErrorBoundary resetKey={`${location.pathname}:${refreshKey}`}>
            <Outlet key={refreshKey} />
          </AppErrorBoundary>
          {/* Product tours: welcome tour on first login (from the items this user can see), page tours on first visit. */}
          <TourHost visibleRoutes={visibleItems.map((item) => item.to)} />
        </main>
      </div>
    </div>
  );
}
