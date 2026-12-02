import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi, type Mock } from 'vitest';

import CreateAccountModal from './CreateAccountModal';
import accountService from '../../services/accountService';
import type { Account, ClientPlanOption } from '../../types/account';

vi.mock('../../services/accountService', () => ({
  default: { planOptions: vi.fn(), create: vi.fn(), listAgents: vi.fn(), update: vi.fn(), updateSubscription: vi.fn(), changePlan: vi.fn() },
}));

const auth = { superAdmin: true };
vi.mock('../../core/context/AuthContext', () => ({
  useAuth: () => ({
    user: auth.superAdmin ? { id: 1, account: null } : { id: 2, account: { id: 9, account_type: 'agent' } },
    isSuperAdmin: () => auth.superAdmin,
    hasModule: () => true,
  }),
}));

const starter: ClientPlanOption = {
  key: 'starter', label: 'Starter', description: null, engine_type: 'qr', billing_model: 'unlimited',
  total_allocated_messages: null, duration_days: 30, price: 599, tax_amount: 0, total_amount: 599,
  capabilities: [{ slug: 'whatsapp_send', label: 'WhatsApp Messaging' }],
  modules: ['dashboard', 'analytics', 'billing', 'team_management', 'notifications', 'whatsapp_setup', 'send_alert'],
};
const growth: ClientPlanOption = {
  ...starter, key: 'growth', label: 'Growth', price: 1999, tax_amount: 0, total_amount: 1999,
  capabilities: [{ slug: 'crm', label: 'CRM' }],
};

async function fillClient(user: ReturnType<typeof userEvent.setup>) {
  await user.type(screen.getByPlaceholderText('Acme Textiles Pvt. Ltd.'), 'Acme');
  await user.type(screen.getByPlaceholderText('Jane Doe'), 'Asha');
  await user.type(screen.getByPlaceholderText('jane@acme.com'), 'asha@acme.test');
  await user.type(screen.getByLabelText('Primary Phone'), '9800000000');
  await user.type(screen.getByLabelText('Admin Phone Number'), '9800000001');
  await user.type(screen.getByPlaceholderText('••••••••'), 'secret-pass');
}

describe('Create Client — plan', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    auth.superAdmin = true;
    (accountService.planOptions as Mock).mockResolvedValue({ data: [starter, growth], tax_rate: 0 });
    (accountService.create as Mock).mockResolvedValue({ id: 5 });
    (accountService.listAgents as Mock).mockResolvedValue([]);
  });

  it('requires the phone numbers (2026-12-02)', async () => {
    const user = userEvent.setup();
    render(<CreateAccountModal account={null} onClose={vi.fn()} onSaved={vi.fn()} />);
    await screen.findByTestId('plan-summary');
    await user.type(screen.getByPlaceholderText('Acme Textiles Pvt. Ltd.'), 'Acme');
    await user.type(screen.getByPlaceholderText('Jane Doe'), 'Asha');
    await user.type(screen.getByPlaceholderText('jane@acme.com'), 'asha@acme.test');
    await user.type(screen.getByPlaceholderText('••••••••'), 'secret-pass');
    await user.click(screen.getByRole('button', { name: 'Create Client' }));
    expect(await screen.findByText('Enter a valid primary phone number.')).toBeTruthy();

    await user.type(screen.getByLabelText('Primary Phone'), '9800000000');
    await user.click(screen.getByRole('button', { name: 'Create Client' }));
    expect(await screen.findByText('Enter a valid phone number for the admin.')).toBeTruthy();
    expect(accountService.create).not.toHaveBeenCalled();
  });

  it('defaults to the first plan, shows its terms and sends the plan instead of manual terms', async () => {
    const user = userEvent.setup();
    const onSaved = vi.fn();
    render(<CreateAccountModal account={null} onClose={vi.fn()} onSaved={onSaved} />);

    const summary = await screen.findByTestId('plan-summary');
    expect(within(summary).getByText('Starter')).toBeTruthy();
    expect(within(summary).getByText('Unlimited messages')).toBeTruthy();
    expect((screen.getByLabelText('Amount paid') as HTMLInputElement).value).toBe('599');
    // The manual subscription fields are hidden in plan mode.
    expect(screen.queryByText('Billing Model')).toBeNull();

    await user.selectOptions(screen.getByLabelText('Plan'), 'growth');
    expect((screen.getByLabelText('Amount paid') as HTMLInputElement).value).toBe('1999');
    await user.clear(screen.getByLabelText('Amount paid'));
    await user.type(screen.getByLabelText('Amount paid'), '2000');
    await user.selectOptions(screen.getByLabelText('Payment method'), 'upi');
    await user.type(screen.getByLabelText('Receipt / transaction ID'), 'UPI-1');
    await fillClient(user);
    await user.click(screen.getByRole('button', { name: 'Create Client' }));

    const payload = (accountService.create as Mock).mock.calls[0][0];
    expect(payload).toMatchObject({ plan_key: 'growth', plan_total: 2000, payment_method: 'upi', transaction_id: 'UPI-1', allowed_modules: growth.modules });
    expect(payload.engine_type).toBeUndefined();
    expect(payload.expires_at).toBeUndefined();
    expect(onSaved).toHaveBeenCalled();
  });

  it('lets the Super Admin switch to Custom terms', async () => {
    const user = userEvent.setup();
    render(<CreateAccountModal account={null} onClose={vi.fn()} onSaved={vi.fn()} />);

    await screen.findByTestId('plan-summary');
    await user.selectOptions(screen.getByLabelText('Plan'), 'custom');

    expect(screen.queryByTestId('plan-summary')).toBeNull();
    expect(screen.getByText('Billing Model')).toBeTruthy();
  });

  it('shows the plan modules and limits read-only instead of a module checklist', async () => {
    (accountService.planOptions as Mock).mockResolvedValue({
      data: [{ ...starter, limits: { max_users: 2, max_meta_templates: null, max_flows: null, max_broadcasts_per_month: 0, marketing_message_limit: null } }],
      tax_rate: 0,
    });
    render(<CreateAccountModal account={null} onClose={vi.fn()} onSaved={vi.fn()} />);

    const modules = await screen.findByTestId('plan-modules');
    expect(within(modules).getByText('Modules from the plan')).toBeTruthy();
    expect(within(modules).getAllByText(/./).length).toBeGreaterThan(3);
    expect(screen.getByTestId('plan-limits').textContent).toContain('2 team users');
    expect(screen.getByTestId('plan-limits').textContent).toContain('No broadcasts / month');
    // No per-client checklist (Route Master) in plan mode.
    expect(screen.queryByText('Module & Feature Access')).toBeNull();
  });

  it('does not offer Custom terms to an Agent', async () => {
    auth.superAdmin = false;
    render(<CreateAccountModal account={null} onClose={vi.fn()} onSaved={vi.fn()} />);

    await screen.findByTestId('plan-summary');
    const options = within(screen.getByLabelText('Plan')).getAllByRole('option').map((o) => (o as HTMLOptionElement).value);
    expect(options).toEqual(['starter', 'growth']);
  });
});

// 2026-12-02 (owner request): Edit Client had no plan dropdown. A client can now be moved onto a plan.
const existingClient = {
  id: 42, company_name: 'Old Co', primary_phone: '9800000000', status: 'active', account_type: 'client', agent_id: null,
  allowed_modules: null, modules_from_plan: true, effective_modules: [], module_assignment: 'both', max_users_limit: null,
  current_subscription: {
    id: 7, account_id: 42, engine_type: 'qr', billing_model: 'unlimited', rate_per_message: null, total_allocated_messages: null,
    used_messages: 0, price_paid: 599, payment_mode: 'cash', starts_at: '2026-11-01T00:00:00Z', expires_at: '2026-12-01T00:00:00Z', status: 'active',
  },
} as unknown as Account;

describe('Edit Client — change plan', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    auth.superAdmin = true;
    (accountService.planOptions as Mock).mockResolvedValue({ data: [starter, growth], tax_rate: 0 });
    (accountService.listAgents as Mock).mockResolvedValue([]);
    (accountService.update as Mock).mockResolvedValue({ id: 42 });
    (accountService.updateSubscription as Mock).mockResolvedValue({ id: 7 });
    (accountService.changePlan as Mock).mockResolvedValue({ message: 'Plan changed.', data: { id: 42 }, plan_key: 'growth' });
  });

  it('shows a plan dropdown that keeps the current plan by default', async () => {
    const user = userEvent.setup();
    const onSaved = vi.fn();
    render(<CreateAccountModal account={existingClient} onClose={vi.fn()} onSaved={onSaved} />);

    const select = await screen.findByLabelText('Change plan');
    await screen.findByRole('option', { name: /Growth/ });
    expect((select as HTMLSelectElement).value).toBe('');
    expect(within(select).getAllByRole('option').map((o) => (o as HTMLOptionElement).value)).toEqual(['', 'starter', 'growth']);
    expect(screen.queryByTestId('plan-summary')).toBeNull();

    await user.click(screen.getByRole('button', { name: 'Save Changes' }));

    expect(accountService.changePlan).not.toHaveBeenCalled();
    expect(accountService.updateSubscription).toHaveBeenCalled();
    expect(onSaved).toHaveBeenCalled();
  });

  it('switches the client to the chosen plan instead of saving manual terms', async () => {
    const user = userEvent.setup();
    const onSaved = vi.fn();
    render(<CreateAccountModal account={existingClient} onClose={vi.fn()} onSaved={onSaved} />);

    await screen.findByRole('option', { name: /Growth/ });
    await user.selectOptions(screen.getByLabelText('Change plan'), 'growth');
    expect(await screen.findByTestId('plan-summary')).toBeTruthy();
    // The manual subscription editor is replaced by the plan.
    expect(screen.queryByText('Billing Model')).toBeNull();
    await user.selectOptions(screen.getByLabelText('Payment method'), 'upi');
    await user.type(screen.getByLabelText('Receipt / transaction ID'), 'UPI-9');
    await user.click(screen.getByRole('button', { name: 'Save Changes' }));

    expect(accountService.update).toHaveBeenCalledWith(42, expect.objectContaining({ company_name: 'Old Co' }));
    expect(accountService.updateSubscription).not.toHaveBeenCalled();
    expect((accountService.changePlan as Mock).mock.calls[0][0]).toBe(42);
    expect((accountService.changePlan as Mock).mock.calls[0][1]).toMatchObject({ plan_key: 'growth', plan_total: 1999, payment_method: 'upi', transaction_id: 'UPI-9' });
    expect(onSaved).toHaveBeenCalled();
  });

  it('does not offer a plan change for an agent account', async () => {
    render(<CreateAccountModal account={{ ...existingClient, account_type: 'agent' } as Account} onClose={vi.fn()} onSaved={vi.fn()} />);

    await screen.findByText('Subscription & Engine Config');
    expect(screen.queryByLabelText('Change plan')).toBeNull();
    expect(accountService.planOptions).not.toHaveBeenCalled();
  });
});
