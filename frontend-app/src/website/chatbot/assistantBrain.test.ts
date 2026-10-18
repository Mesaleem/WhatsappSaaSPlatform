import { describe, expect, it } from 'vitest';

import type { PublicPlan, SiteContent } from '../../types/site';
import { createBrain, parseNeeds, planHighlights, suggestPlan } from './assistantBrain';

const plan = (p: Partial<PublicPlan> & Pick<PublicPlan, 'key' | 'label' | 'total_amount' | 'engine_type'>): PublicPlan => ({
  description: null, billing_model: 'unlimited', total_allocated_messages: null, duration_days: 30, price: p.total_amount, tax_amount: '0',
  features: [], sends_messages: true, limits: { max_users: 1, max_meta_templates: null, max_flows: null, max_broadcasts_per_month: null, marketing_message_limit: null },
  ...p,
});

const PLANS: PublicPlan[] = [
  plan({ key: 'starter', label: 'Starter', total_amount: '599.00', engine_type: 'qr', features: ['External API Calls'] }),
  plan({ key: 'crm', label: 'CRM', total_amount: '999.00', engine_type: 'qr', sends_messages: false, features: ['CRM', 'External API Calls'],
    limits: { max_users: 3, max_meta_templates: 0, max_flows: 0, max_broadcasts_per_month: 0, marketing_message_limit: 0 } }),
  plan({ key: 'meta_growth', label: 'Meta Growth', total_amount: '1999.00', engine_type: 'meta', billing_model: 'wallet', features: ['External API Calls', 'Journey Automation'],
    limits: { max_users: 3, max_meta_templates: null, max_flows: 3, max_broadcasts_per_month: 10, marketing_message_limit: null },
    message_rates: { marketing: 1.09, utility: 0.145, authentication: 0.145, service: 0.145 }, free_service_per_month: 1000 }),
  plan({ key: 'meta_pro', label: 'Meta Pro', total_amount: '2999.00', engine_type: 'meta', billing_model: 'wallet',
    features: ['Ads', 'AI', 'CRM', 'External API Calls', 'Journey Automation', 'Social Media'],
    limits: { max_users: 5, max_meta_templates: null, max_flows: 10, max_broadcasts_per_month: 20, marketing_message_limit: null } }),
];

const SITE = {
  brand: { name: 'WapHub', description: 'WapHub is a WhatsApp marketing and CRM platform.', trial_days: 14, signup_enabled: true, support_email: 'help@waphub.test' },
  features: { modules: [
    { icon: 'x', title: 'Built-in CRM', description: 'Leads, pipeline and invoices.', bullets: ['Quotations and invoices on WhatsApp'] },
    { icon: 'y', title: 'Journey Builder & chatbots', description: 'Automatic replies 24×7.', bullets: ['Keyword rules'] },
  ] },
  faq: { items: [{ question: 'Do I need a separate phone for WhatsApp?', answer: 'No, you can link your existing number by scanning a QR code.' }] },
  about: {}, home: {}, pricing: { plan_features: [] }, contact: {}, legal: {},
} as unknown as SiteContent;

const brain = createBrain(SITE, PLANS);

describe('assistant brain', () => {
  it('tells what the product is, in English or Hinglish', () => {
    expect(brain.answer('What is WapHub?').text).toContain('WhatsApp marketing and CRM platform');
    expect(brain.answer('waphub kya hai').text).toContain('WhatsApp marketing and CRM platform');
  });

  it('answers prices, a named plan and how to buy with a link to sign up', () => {
    const prices = brain.answer('plans ka price kitna hai');
    expect(prices.plans?.map((p) => p.key)).toEqual(['starter', 'crm', 'meta_growth', 'meta_pro']);
    expect(planHighlights(PLANS[1])).toEqual(['WhatsApp by QR', 'CRM documents on WhatsApp', 'CRM', '3 users']);
    expect(planHighlights(PLANS[3])).toEqual(['Official Meta API', 'Pay per message', 'Chatbot & journeys', 'CRM', 'Facebook & Instagram', 'Meta Ads', 'AI', '5 users']);
    const pro = brain.answer('Tell me about Meta Pro');
    expect(pro.plan?.key).toBe('meta_pro');
    expect(pro.links?.[0]).toEqual({ label: 'Start with Meta Pro', to: '/signup?plan=meta_pro' });
    expect(brain.answer('kaise kharid sakte hai').links?.map((l) => l.to)).toContain('/signup');
  });

  it('finds a feature module and an FAQ answer', () => {
    expect(brain.answer('does it have a chatbot?').text).toContain('Journey Builder');
    expect(brain.answer('do i need a separate phone').text).toContain('scanning a QR code');
  });

  it('starts the complaint and tracking flows', () => {
    expect(brain.answer('my messages are not working').flow).toBe('raise');
    expect(brain.answer('mera issue hai').flow).toBe('raise');
    expect(brain.answer('status of WH-7K3M9Q').flow).toBe('track');
    // "whatsapp" is not a complaint ID (wh + 6 letters).
    expect(brain.answer('mera whatsapp message nahi ja raha, issue hai').flow).toBe('raise');
  });

  it('suggests a plan from a requirement sentence', () => {
    const a = brain.answer('I need CRM, chatbot and Facebook for 4 users, which plan?');
    expect(a.plan?.key).toBe('meta_pro');
    expect(a.links?.[0].to).toBe('/signup?plan=meta_pro');
  });

  it('links signed-in visitors to Billing instead of sign up', () => {
    const signedIn = createBrain(SITE, PLANS, { signedIn: true });
    expect(signedIn.answer('Tell me about Starter').links?.[0]).toEqual({ label: 'Buy Starter', to: '/billing' });
  });
});

describe('suggestPlan', () => {
  it('picks the cheapest plan that covers everything', () => {
    expect(suggestPlan(PLANS, ['bulk']).plan?.key).toBe('starter');
    expect(suggestPlan(PLANS, ['crm']).plan?.key).toBe('crm');
    expect(suggestPlan(PLANS, ['crm', 'bulk']).plan?.key).toBe('meta_pro');
    expect(suggestPlan(PLANS, ['chatbot']).plan?.key).toBe('meta_growth');
    expect(suggestPlan(PLANS, ['bulk'], 3).plan?.key).toBe('meta_growth');
  });

  it('counts native groups as an add-on on a QR plan', () => {
    const s = suggestPlan(PLANS, ['groups', 'bulk']);
    expect(s.plan?.key).toBe('starter');
    expect(s.covered).toContain('Send to WhatsApp groups (add-on)');
  });

  it('says what is missing when no plan covers it (groups need QR, the official API has none)', () => {
    const s = suggestPlan(PLANS, ['groups', 'official']);
    expect(s.missing.length).toBeGreaterThan(0);
  });

  it('reads needs and users from text', () => {
    expect(parseNeeds('mujhe crm aur chatbot chahiye 3 users ke liye')).toEqual({ needs: ['crm', 'chatbot'], users: 3 });
    expect(parseNeeds('official green tick api with groups').needs).toEqual(['groups', 'official', 'api']);
  });
});

describe('requirements in any words', () => {
  it('suggests a plan from a described requirement and says what it understood', () => {
    const a = brain.answer('hamari coaching hai, students ko fees reminder bhejna hai aur leads bhi manage karni hai, 3 log use karenge');
    expect(a.plan?.key).toBe('meta_pro');
    expect(a.text).toContain('From what you told me');
    expect(a.text).toContain('3 user logins');
  });

  it('works from the business alone', () => {
    expect(brain.answer('I run a small shop and want to send offers to my customers').plan?.key).toBe('starter');
    expect(brain.answer('we are a real estate agency').plan?.key).toBe('meta_pro');
  });

  it('still answers a plain feature question as a feature', () => {
    expect(brain.answer('does it have a chatbot?').plan).toBeUndefined();
  });
});

describe('use cases', () => {
  it('answers where the product can be used, not the About text again', () => {
    const site = { ...SITE, home: { industries: [{ title: 'Retail & e-commerce', description: 'Order updates and offers.' }] } } as unknown as SiteContent;
    const a = createBrain(site, PLANS).answer('WHERE I CAN USE THE WAPHUB');
    expect(a.text).toContain('web browser');
    expect(a.bullets?.[0]).toContain('Retail & e-commerce');
  });
});
