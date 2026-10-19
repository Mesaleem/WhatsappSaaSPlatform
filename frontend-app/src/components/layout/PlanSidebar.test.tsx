import { render, screen } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { describe, expect, it, vi } from 'vitest';

import AppLayout from './AppLayout';

/**
 * Plan-wise sidebar (owner request 2026-10-18): a client admin on each plan sees exactly the menu
 * the plan promises. The inputs are what /auth/me returns for each plan (effective modules from
 * PlanModules::forPlanTerms, the capability map) and the client admin role's real permissions
 * (RolePermissionSeeder) -- backend PlanRouteAccessTest checks the same plans' routes.
 */

vi.mock('../../core/context/TenantContext', () => ({
  useTenant: () => ({ selectedAccountId: null, selectedAccount: null, accounts: [], isLoadingAccounts: false, canSwitchClients: false, selectAccount: vi.fn() }),
}));
vi.mock('../../core/hooks/useEffectiveHasModule', async () => {
  const { useAuth } = await import('../../core/context/AuthContext');
  return { useEffectiveHasModule: () => useAuth().hasModule };
});
vi.mock('./Header', () => ({ default: () => null }));

/** The client admin role's permissions (RolePermissionSeeder, 2026-10-18). */
const ADMIN_PERMISSIONS = [
  'launch-meta-ads', 'manage-chatbot', 'manage-comment-automation', 'manage-crm', 'manage-crm-documents', 'manage-crm-payments',
  'manage-developer-settings', 'manage-education', 'manage-notifications', 'manage-roles', 'manage-social-accounts', 'manage-social-leads',
  'manage-subscriptions', 'manage-team', 'manage-whatsapp-setup', 'send-messages', 'view-all-crm', 'view-analytics', 'view-audit-logs',
  'view-education', 'view-industry-modules', 'view-logs', 'view-social-analytics',
];

const BASE = ['dashboard', 'analytics', 'billing', 'notifications'];
const SEND = ['whatsapp_setup', 'send_alert', 'templates', 'message_logs', 'contact_groups'];

/** plan => [effective modules, capabilities held] -- as /auth/me returns them. */
const PLANS: Record<string, [string[], string[]]> = {
  starter: [[...BASE, ...SEND, 'developer_api'], ['whatsapp_send', 'external_api']],
  crm: [[...BASE, 'team_management', 'lead_crm', 'developer_api', 'whatsapp_setup'], ['crm', 'external_api']],
  meta_growth: [[...BASE, 'team_management', ...SEND, 'chatbot', 'developer_api'], ['whatsapp_send', 'journey_automation', 'external_api']],
  meta_pro: [
    [...BASE, 'team_management', ...SEND, 'lead_crm', 'chatbot', 'meta_ads', 'social_accounts', 'social_inbox', 'comment_automation', 'reports', 'developer_api'],
    ['whatsapp_send', 'journey_automation', 'crm', 'ads', 'social', 'ai', 'external_api'],
  ],
};

const current: { modules: string[]; caps: string[]; engine: string } = { modules: [], caps: [], engine: 'qr' };

vi.mock('../../core/context/AuthContext', () => ({
  useAuth: () => ({
    isLoading: false,
    isAuthenticated: true,
    user: {
      id: 1, account_id: 7, account: { id: 7, account_type: 'client', effective_modules: current.modules, engine_type: current.engine },
      permissions: ADMIN_PERMISSIONS, roles: ['admin'],
      capabilities: Object.fromEntries(current.caps.map((c) => [c, true])),
    },
    hasPermission: (p: string) => ADMIN_PERMISSIONS.includes(p),
    hasRole: (r: string) => r === 'admin',
    isSuperAdmin: () => false,
    hasModule: (m: string) => current.modules.includes(m),
    isReadOnly: () => false,
    refreshUser: () => Promise.resolve(),
  }),
}));

function sidebarFor(plan: string): string[] {
  [current.modules, current.caps] = PLANS[plan];
  current.engine = plan.startsWith('meta_') ? 'meta' : 'qr';
  const { unmount } = render(
    <MemoryRouter initialEntries={['/']}>
      <Routes>
        <Route element={<AppLayout />}>
          <Route path="/" element={<div>home</div>} />
        </Route>
      </Routes>
    </MemoryRouter>,
  );
  const labels = screen.getAllByRole('link').map((a) => (a.textContent ?? '').trim()).filter(Boolean);
  unmount();
  return labels;
}

const CRM_ITEMS = ['CRM Leads', 'CRM Pipeline', 'CRM Deals', 'CRM Tasks', 'CRM Contacts', 'CRM Companies', 'Sales Dashboard', 'Quotes & Invoices', 'Payments Received', 'Products', 'Sales Settings', 'CRM Tags', 'CRM Analytics'];
const SOCIAL_ITEMS = ['Social Accounts', 'Social Inbox', 'Comment Rules', 'Social Analytics', 'Social Reports'];
const ADS_ITEMS = ['Meta Ads Launcher', 'Ads Dashboard'];
// A client's own templates live in Send Notification -> My Templates; "Template Manager" is the Super Admin / agent tool.
const SEND_ITEMS = ['Send Notification', 'WhatsApp Inbox', 'Contact Groups', 'Message Logs'];
// Meta plans (2026-10-18): Channels instead of WhatsApp Setup, plus Meta Templates, Broadcast and WhatsApp Flows.
const META_ITEMS = ['Channels', 'Meta Templates', 'Broadcast', 'WhatsApp Flows'];

describe('Sidebar per plan (client admin)', () => {
  it('never shows the Super Admin / agent tools to a client admin, on any plan', () => {
    for (const plan of Object.keys(PLANS)) {
      const s = sidebarFor(plan);
      for (const item of ['QR Templates', 'Manage Clients', 'Plans', 'Support Tickets', 'Quota Top-Up Requests', 'Route Master']) expect(s, `${plan}: ${item}`).not.toContain(item);
    }
  });

  it('Starter: sending, logs and API for one user — no team, chatbot, social, ads or CRM', () => {
    const s = sidebarFor('starter');
    for (const item of [...SEND_ITEMS, 'Developer API', 'Billing & Plans', 'Add-ons', 'Help & Support', 'Dashboard', 'Analytics']) expect(s, item).toContain(item);
    for (const item of ['Team Users', 'Chatbot Rules', 'Journey Builder', ...SOCIAL_ITEMS, ...ADS_ITEMS, ...CRM_ITEMS, 'Instant Lead CRM']) expect(s, item).not.toContain(item);
  });

  it('CRM: the CRM, team and WhatsApp setup — no sending tools, chatbot, social or ads', () => {
    const s = sidebarFor('crm');
    for (const item of ['WhatsApp Setup', 'Team Users', 'Developer API', 'CRM Leads', 'Quotes & Invoices', 'Help & Support']) expect(s, item).toContain(item);
    for (const item of ['Send Notification', 'WhatsApp Inbox', 'Contact Groups', 'Message Logs', 'Chatbot Rules', 'Journey Builder', ...SOCIAL_ITEMS, ...ADS_ITEMS, 'Instant Lead CRM']) expect(s, item).not.toContain(item);
  });

  it('Meta Growth: sending, chatbot and journeys, team — no CRM, social or ads', () => {
    const s = sidebarFor('meta_growth');
    for (const item of [...SEND_ITEMS, 'Chatbot Rules', 'Journey Builder', 'Team Users', 'Developer API', 'Help & Support']) expect(s, item).toContain(item);
    for (const item of [...SOCIAL_ITEMS, ...ADS_ITEMS, ...CRM_ITEMS, 'Instant Lead CRM']) expect(s, item).not.toContain(item);
  });

  it('Meta items (Channels, Meta Templates, Broadcast, WhatsApp Flows) only on the Meta plans', () => {
    for (const plan of ['meta_growth', 'meta_pro']) {
      const s = sidebarFor(plan);
      for (const item of META_ITEMS) expect(s, `${plan}: ${item}`).toContain(item);
      expect(s, `${plan}: WhatsApp Setup is called Channels`).not.toContain('WhatsApp Setup');
    }
    for (const plan of ['starter', 'crm']) {
      const s = sidebarFor(plan);
      for (const item of META_ITEMS) expect(s, `${plan}: ${item}`).not.toContain(item);
      expect(s, `${plan}: WhatsApp Setup`).toContain('WhatsApp Setup');
    }
  });

  it('Meta Pro: everything — sending, chatbot, CRM, social and Meta Ads', () => {
    const s = sidebarFor('meta_pro');
    for (const item of [...SEND_ITEMS, 'Chatbot Rules', 'Journey Builder', 'Team Users', ...SOCIAL_ITEMS, ...ADS_ITEMS, 'CRM Leads', 'Help & Support']) expect(s, item).toContain(item);
  });
});
