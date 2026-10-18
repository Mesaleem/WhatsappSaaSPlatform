import { render, screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import PlanCard, { planFeatureLines, type PlanCardPlan } from './PlanCard';

const base: PlanCardPlan = {
  key: 'starter', label: 'Starter', description: 'Unlimited messages over QR.', engine_type: 'qr', billing_model: 'unlimited',
  total_allocated_messages: null, duration_days: 30, total_amount: '599.00',
  limits: { max_users: 1, max_meta_templates: null, max_flows: null, max_broadcasts_per_month: null, marketing_message_limit: null }, features: ['External API Calls'],
};

describe('PlanCard', () => {
  it('derives the same lines everywhere, with "1 team user" in the singular', () => {
    expect(planFeatureLines(base)).toEqual(['Unlimited messages', 'WhatsApp via QR scan', '1 WhatsApp number included', '1 team user', 'External API Calls', 'Customer support 24×7']);
  });

  it('uses the Super Admin lines for a plan when they are set', () => {
    expect(planFeatureLines(base, [{ plan: 'starter', features: ['Line A', ' ', 'Line B'] }])).toEqual(['Line A', 'Line B', 'Customer support 24×7']);
    // A list that already promises support keeps its own wording, without a second support line.
    expect(planFeatureLines(base, [{ plan: 'starter', features: ['Line A', 'Priority support 24x7'] }])).toEqual(['Line A', 'Priority support 24x7']);
  });

  it('shows a wallet plan as pay per message, with the rates box above the features and one button', () => {
    const meta: PlanCardPlan = {
      ...base, key: 'meta_growth', label: 'Meta Growth', engine_type: 'meta', billing_model: 'wallet', total_amount: '4999.00', limits: null, features: [],
      message_rates: { marketing: 1.09, utility: 0.145, authentication: 0.145, service: 0.145 }, free_service_per_month: 1000,
    };
    render(<PlanCard plan={meta} badge="Current plan" action={<button type="button">Upgrade</button>} />);

    const card = screen.getByTestId('plan-meta_growth');
    expect(within(card).getByText('Current plan')).toBeTruthy();
    expect(within(card).getByText('₹4,999')).toBeTruthy();
    expect(within(card).getByRole('button', { name: 'Upgrade' })).toBeTruthy();
    expect(within(card).getByTestId('rates-meta_growth')).toBeTruthy();
    expect(within(card).getByText('Pay per message from your prepaid wallet')).toBeTruthy();
    expect(within(card).queryByText('Unlimited messages')).toBeNull();
  });
});
