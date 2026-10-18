import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import PlanCompareModal from './PlanCompareModal';
import type { PlanCardPlan } from './PlanCard';

const plans: PlanCardPlan[] = [
  { key: 'starter', label: 'Starter', description: null, engine_type: 'qr', billing_model: 'unlimited', total_allocated_messages: null, duration_days: 30, total_amount: '599.00',
    limits: { max_users: 1, max_meta_templates: null, max_flows: null, max_broadcasts_per_month: null, marketing_message_limit: null },
    sends_messages: true, features: ['External API Calls'] },
  { key: 'crm', label: 'CRM', description: null, engine_type: 'qr', billing_model: 'unlimited', total_allocated_messages: null, duration_days: 30, total_amount: '999.00',
    limits: { max_users: 3, max_meta_templates: 0, max_flows: 0, max_broadcasts_per_month: 0, marketing_message_limit: 0 }, sends_messages: false, features: ['CRM', 'External API Calls'] },
  { key: 'meta_pro', label: 'Meta Pro', description: null, engine_type: 'meta', billing_model: 'wallet', total_allocated_messages: null, duration_days: 30, total_amount: '2999.00',
    limits: { max_users: 5, max_meta_templates: 30, max_flows: 10, max_broadcasts_per_month: 20, marketing_message_limit: null },
    sends_messages: true, features: ['Journey Automation', 'CRM', 'Social Media', 'Ads', 'AI', 'External API Calls'],
    message_rates: { marketing: 1.09, utility: 0.145, authentication: 0.145, service: 0.145 }, free_service_per_month: 1000 },
];

const row = (title: string) => screen.getByRole('rowheader', { name: title }).closest('tr') as HTMLTableRowElement;
const cells = (title: string) => within(row(title)).getAllByRole('cell').map((c) => c.textContent || c.querySelector('[aria-label]')?.getAttribute('aria-label'));

describe('PlanCompareModal', () => {
  it('compares every plan side by side from the plan data', () => {
    render(<PlanCompareModal plans={plans} onClose={() => {}} />);

    expect(screen.getByRole('dialog', { name: 'Compare plans' })).toBeTruthy();
    // The last column is "Custom" (a plan built with sales).
    expect(cells('Price')).toEqual(['₹599 / month', '₹999 / month', '₹2,999 / month', 'Custom']);
    expect(cells('Messages')).toEqual(['Unlimited', 'CRM documents only', 'Pay per message', 'Custom']);
    expect(cells('Marketing message')).toEqual(['Included', 'Not included', '₹1.09', 'Custom']);
    expect(cells('Service message')).toEqual(['Included', 'Included', '₹0.145', 'Custom']);
    expect(cells('Free service messages / month')).toEqual(['Unlimited', 'Unlimited', '1,000', 'Custom']);
    expect(cells('Team users')).toEqual(['1', '3', '5', 'Custom']);
    expect(cells('Message templates')).toEqual(['Unlimited', 'Not included', '30', 'Custom']);
    // Starter has no journey builder, so no flows (not "Unlimited").
    expect(cells('Journeys / flows')).toEqual(['Not included', 'Not included', '10', 'Custom']);
    expect(cells('Chatbot & journey builder')).toEqual(['Not included', 'Not included', 'Included', 'Custom']);
    expect(cells('CRM')).toEqual(['Not included', 'Included', 'Included', 'Custom']);
    expect(cells('Send messages')).toEqual(['Included', 'Not included', 'Included', 'Custom']);
    expect(cells('Contact groups')).toEqual(['Included', 'Not included', 'Included', 'Custom']);
    // Native WhatsApp groups: a paid add-on on the QR plans (Starter, CRM); Meta cannot do groups.
    expect(cells('Native WhatsApp groups')).toEqual(['Add-on', 'Add-on', 'Not included', 'Custom']);
    expect(screen.getByText('WhatsApp message rates (India, from 1 Oct 2026)')).toBeTruthy();
    expect(cells('Customer support 24×7')).toEqual(['Included', 'Included', 'Included', 'Custom']);
  });

  it('closes on the close button and on Escape', () => {
    const onClose = vi.fn();
    render(<PlanCompareModal plans={plans} onClose={onClose} />);

    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    fireEvent.keyDown(window, { key: 'Escape' });
    expect(onClose).toHaveBeenCalledTimes(2);
  });
});
