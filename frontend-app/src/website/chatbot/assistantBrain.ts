import type { PublicPlan, SiteContent } from '../../types/site';
import { formatRupees, periodLabel } from '../../components/plans/PlanCard';

/**
 * The website assistant's knowledge (owner request 2026-10-18). Everything it says comes from the
 * live website content (Website Content, edited by the Super Admin) and the live plans, so an edit
 * there changes the answers too -- nothing about features or prices is hard-coded here except the
 * few platform rules in LIMITS. Pure functions: no React, no requests.
 *
 *  - answer(): a free-text question (English or Hinglish) -> the best matching answer.
 *  - suggestPlan(): what the visitor needs -> the cheapest plan that covers all of it, or Custom.
 */

export interface BotLink {
  label: string;
  to: string;
}

export type BotFlow = 'suggest' | 'raise' | 'track';

export interface BotAnswer {
  text: string;
  bullets?: string[];
  links?: BotLink[];
  /** Quick replies offered after this answer. */
  chips?: string[];
  /** A guided flow the widget should start (plan wizard, complaint form, tracking form). */
  flow?: BotFlow;
  /** The plan the answer recommends, for the widget's plan card. */
  plan?: PublicPlan;
  /** The built-in knowledge had no answer: the widget asks the AI fallback (POST /public/assistant). */
  unknown?: boolean;
  /** Several plans to show side by side as compact cards (the "Plans & pricing" answer). */
  plans?: PublicPlan[];
}

export type Need = 'bulk' | 'chatbot' | 'crm' | 'social' | 'ads' | 'groups' | 'official' | 'api' | 'ai';

export const NEED_LABELS: Record<Need, string> = {
  bulk: 'Bulk & scheduled WhatsApp messages',
  chatbot: 'Chatbot & auto-replies',
  crm: 'CRM: leads, quotations, invoices',
  groups: 'Send to WhatsApp groups',
  official: 'Official Meta API (green tick)',
  social: 'Facebook & Instagram',
  ads: 'Meta Ads',
  ai: 'AI writing & replies',
  api: 'Developer API & webhooks',
};

export const MENU = ['What is WapHub?', 'Features', 'Plans & pricing', 'Suggest a plan for me', 'How do I buy?', 'Raise a complaint', 'Track my complaint', 'Talk to sales'];

/** Platform rules that are not in the website copy (true for every plan as built). */
const LIMITS = [
  'WhatsApp groups work only on a QR-scan number — the official Meta API cannot send to groups. On the QR plans, native groups are a paid add-on.',
  'On the official Meta API, a message to a customer who has not written to you in the last 24 hours must use a template approved by Meta, and is charged per message from your message wallet.',
  'The CRM plan uses WhatsApp only to send quotations, invoices and receipts from the CRM — not bulk messages.',
  'Starter has one user login and no chatbot or Facebook & Instagram — those come with the Meta plans.',
];

// ------------------------------------------------------------------ text helpers

const STOP = new Set(
  'a an the is are am was be to of in on for and or with my me i you your we our it this that what how can do does please pls plz hai hain kya ka ki ke ko se me mein mai main mujhe hum tum aap ye yeh wo woh kaise karna karne kar krna krne kr sakta sakte sakti skte bhi to toh ho hota hoga na nahi tell about'.split(
    ' ',
  ),
);

export function normalise(text: string): string {
  return ` ${text.toLowerCase().replace(/[^a-z0-9₹\s-]/g, ' ').replace(/\s+/g, ' ').trim()} `;
}

function tokens(text: string): string[] {
  return normalise(text)
    .split(' ')
    .filter((t) => t.length > 1 && !STOP.has(t));
}

const has = (n: string, words: string[]) => words.some((w) => n.includes(` ${w} `) || (w.includes(' ') && n.includes(w)));

/** Share of the entry's significant words found in the question (0..1), weighted by matches. */
function overlap(question: string[], entry: string): number {
  const words = new Set(tokens(entry));
  if (words.size === 0) return 0;
  const hits = question.filter((t) => words.has(t) || [...words].some((w) => w.length > 4 && (w.startsWith(t) || t.startsWith(w)))).length;
  return hits === 0 ? 0 : hits / Math.sqrt(words.size) + hits * 0.4;
}

// ------------------------------------------------------------------ plans

const price = (p: PublicPlan) => Number(p.total_amount || p.price || 0);

export function planFor(plan: PublicPlan, need: Need): 'yes' | 'addon' | 'no' {
  const f = plan.features ?? [];
  const sends = plan.engine_type !== 'none' && plan.sends_messages !== false;
  switch (need) {
    case 'bulk':
      return sends ? 'yes' : 'no';
    case 'chatbot':
      return f.includes('Journey Automation') ? 'yes' : 'no';
    case 'crm':
      return f.includes('CRM') ? 'yes' : 'no';
    case 'social':
      return f.includes('Social Media') ? 'yes' : 'no';
    case 'ads':
      return f.includes('Ads') ? 'yes' : 'no';
    case 'ai':
      return f.includes('AI') ? 'yes' : 'no';
    case 'api':
      return f.includes('External API Calls') ? 'yes' : 'no';
    case 'official':
      return plan.engine_type === 'meta' ? 'yes' : 'no';
    case 'groups':
      if (plan.engine_type !== 'qr') return 'no';
      return f.includes('WhatsApp Groups') ? 'yes' : 'addon';
  }
}

function usersOk(plan: PublicPlan, users: number): boolean {
  const max = plan.limits?.max_users;
  return max === undefined || max === null || max >= users;
}

/** A plan in a few short tags for the chat's plan cards: connection, messages, key features, users. */
export function planHighlights(plan: PublicPlan): string[] {
  const f = plan.features ?? [];
  const tags: string[] = [];
  tags.push(plan.engine_type === 'meta' ? 'Official Meta API' : plan.engine_type === 'qr' ? 'WhatsApp by QR' : 'No WhatsApp');
  if (plan.engine_type !== 'none') {
    if (plan.sends_messages === false) tags.push('CRM documents on WhatsApp');
    else if (plan.billing_model === 'wallet') tags.push('Pay per message');
    else if (plan.billing_model === 'unlimited' || plan.total_allocated_messages === null) tags.push('Unlimited messages');
    else tags.push(`${plan.total_allocated_messages.toLocaleString('en-IN')} messages`);
  }
  if (f.includes('Journey Automation')) tags.push('Chatbot & journeys');
  if (f.includes('CRM')) tags.push('CRM');
  if (f.includes('Social Media')) tags.push('Facebook & Instagram');
  if (f.includes('Ads')) tags.push('Meta Ads');
  if (f.includes('AI')) tags.push('AI');
  const users = plan.limits?.max_users;
  tags.push(users === null || users === undefined ? 'Unlimited users' : users === 1 ? '1 user' : `${users} users`);
  return tags;
}

export function planSummary(plan: PublicPlan): string {
  return `${plan.label} — ${formatRupees(plan.total_amount)} / ${periodLabel(plan.duration_days)}`;
}

export interface Suggestion {
  plan: PublicPlan | null;
  covered: string[];
  notes: string[];
  missing: string[];
}

/** The cheapest plan that covers every need (an add-on counts, and is mentioned); else the closest one, or none. */
export function suggestPlan(plans: PublicPlan[], needs: Need[], users = 1): Suggestion {
  const wanted = needs.length > 0 ? needs : (['bulk'] as Need[]);
  const sorted = [...plans].sort((a, b) => price(a) - price(b));

  const fits = sorted.filter((p) => usersOk(p, users) && wanted.every((n) => planFor(p, n) !== 'no'));
  const describe = (plan: PublicPlan): Suggestion => {
    const notes: string[] = [];
    const covered: string[] = [];
    const missing: string[] = [];
    for (const n of wanted) {
      const state = planFor(plan, n);
      if (state === 'yes') covered.push(NEED_LABELS[n]);
      else if (state === 'addon') {
        covered.push(`${NEED_LABELS[n]} (add-on)`);
        notes.push('Native WhatsApp groups are a paid add-on on this plan — add them any time from Add-ons.');
      } else missing.push(NEED_LABELS[n]);
    }
    if (!usersOk(plan, users)) missing.push(`${users} user logins`);
    else if (users > 1) covered.push(`${users} user logins`);
    if (plan.billing_model === 'wallet' && plan.message_rates) {
      notes.push(
        `Messages are paid per message from a prepaid wallet: marketing ₹${plan.message_rates.marketing}, utility ₹${plan.message_rates.utility}${plan.free_service_per_month ? `, and the first ${plan.free_service_per_month.toLocaleString('en-IN')} service replies each month are free` : ''}.`,
      );
    }
    return { plan, covered, notes, missing };
  };

  if (fits.length > 0) return describe(fits[0]);

  // Nothing covers everything: the plan that covers the most (cheapest first), and what it lacks.
  let best: PublicPlan | null = null;
  let bestScore = -1;
  for (const p of sorted) {
    const score = wanted.filter((n) => planFor(p, n) !== 'no').length + (usersOk(p, users) ? 0.5 : 0);
    if (score > bestScore) {
      best = p;
      bestScore = score;
    }
  }
  return best ? describe(best) : { plan: null, covered: [], notes: [], missing: wanted.map((n) => NEED_LABELS[n]) };
}

/** Needs and a user count read from a sentence: "I need CRM and a chatbot for 3 users". */
export function parseNeeds(text: string): { needs: Need[]; users: number | null } {
  const n = normalise(text);
  const needs: Need[] = [];
  const add = (need: Need, words: string[]) => {
    if (has(n, words) && !needs.includes(need)) needs.push(need);
  };
  add('crm', ['crm', 'lead', 'leads', 'invoice', 'invoices', 'quotation', 'quotations', 'pipeline', 'deals', 'receipt', 'receipts']);
  add('chatbot', ['chatbot', 'bot', 'auto reply', 'auto-reply', 'autoreply', 'journey', 'journeys', 'automation', 'flow', 'flows', 'automatic reply']);
  add('social', ['facebook', 'instagram', 'insta', 'fb', 'social']);
  add('ads', ['ads', 'ad', 'advert', 'advertising', 'lead ads', 'meta ads']);
  add('groups', ['group', 'groups']);
  add('official', ['official', 'green tick', 'verified', 'meta api', 'cloud api', 'business api', 'blue tick']);
  add('api', ['api', 'webhook', 'webhooks', 'integration', 'integrate', 'developer']);
  add('ai', ['ai', 'artificial', 'gpt']);
  add('bulk', ['bulk', 'broadcast', 'campaign', 'campaigns', 'marketing', 'promotion', 'promotional', 'send messages', 'messages', 'message', 'reminder', 'reminders', 'otp', 'notification', 'notifications']);
  const m = n.match(/(\d{1,4})\s*(users?|logins?|log ins?|members?|team|staff|people|employees|agents|log|bande|admi)/);
  return { needs, users: m ? Number(m[1]) : null };
}

/** A business described without features ("I run a coaching centre"): what such a business usually needs. */
export function needsForBusiness(text: string): Need[] {
  const n = normalise(text);
  if (has(n, ['real estate', 'property', 'properties', 'builder', 'broker'])) return ['bulk', 'crm', 'ads'];
  if (has(n, ['agency', 'agencies', 'digital marketing'])) return ['bulk', 'chatbot', 'social', 'ads'];
  if (has(n, ['clinic', 'hospital', 'doctor', 'salon', 'spa', 'gym', 'appointment', 'appointments'])) return ['bulk', 'chatbot'];
  if (has(n, ['ecommerce', 'e-commerce', 'online store', 'shopify', 'woocommerce', 'd2c'])) return ['bulk', 'chatbot', 'api'];
  if (has(n, ['school', 'college', 'coaching', 'institute', 'tuition', 'classes', 'academy', 'shop', 'store', 'retail', 'restaurant', 'cafe', 'hotel', 'business', 'dukaan', 'dukan', 'kirana'])) return ['bulk'];
  return [];
}

const REQUIREMENT_WORDS = [
  'need', 'needs', 'want', 'wants', 'require', 'requirement', 'requirements', 'looking for', 'chahiye', 'chaiye', 'chahie', 'chahte', 'i have', 'we have', 'i run', 'we run', 'we are',
  'my business', 'our business', 'my company', 'our company', 'for my', 'for our', 'mera', 'meri', 'mere', 'hamara', 'hamari', 'humara', 'hume', 'humein', 'hamein', 'mujhe', 'muje', 'humko',
  'plan', 'suggest', 'recommend', 'which', 'konsa', 'kaunsa', 'best', 'right', 'should i', 'lena', 'karni', 'karna', 'bhejna', 'bhejne',
];

/** "CRM, chatbot and 4 user logins" -- what the assistant understood from the visitor. */
export function describeNeeds(needs: Need[], users: number): string {
  const parts: string[] = needs.map((n) => NEED_SHORT[n]);
  if (users > 1) parts.push(`${users} user logins`);
  if (parts.length <= 1) return parts[0] ?? '';
  return `${parts.slice(0, -1).join(', ')} and ${parts[parts.length - 1]}`;
}

const NEED_SHORT: Record<Need, string> = {
  bulk: 'WhatsApp messages to your customers',
  chatbot: 'a chatbot / auto-replies',
  crm: 'a CRM for leads, quotations and invoices',
  groups: 'sending to WhatsApp groups',
  official: 'the official Meta API',
  social: 'Facebook & Instagram',
  ads: 'Meta Ads',
  ai: 'AI writing',
  api: 'an API for your own software',
};

export function suggestionAnswer(plans: PublicPlan[], needs: Need[], users: number, buyLink: (plan: PublicPlan) => BotLink, understood = false): BotAnswer {
  const s = suggestPlan(plans, needs, users);
  const heard = understood && needs.length > 0 ? `From what you told me, you need ${describeNeeds(needs, users)}. ` : '';
  if (!s.plan || s.missing.length > 0) {
    return {
      text: heard + (s.plan
        ? `No single plan covers all of that. The closest is ${planSummary(s.plan)}, but it does not include: ${s.missing.join(', ')}. Our team can build a custom plan for you.`
        : 'No plan covers that yet — our team can build a custom plan for you.'),
      bullets: s.plan ? s.covered.map((c) => `✓ ${c}`) : undefined,
      links: [{ label: 'Talk to sales', to: '/contact' }, { label: 'Compare plans', to: '/pricing' }],
      plan: s.plan ?? undefined,
      chips: ['Raise a complaint', 'Plans & pricing'],
    };
  }
  return {
    text: `${heard}${s.plan.label} covers it all for ${formatRupees(s.plan.total_amount)} / ${periodLabel(s.plan.duration_days)}.`,
    bullets: [...s.covered.map((c) => `✓ ${c}`), ...s.notes],
    links: [buyLink(s.plan), { label: 'Compare plans', to: '/pricing' }],
    plan: s.plan,
    chips: ['How do I buy?', 'Suggest a plan for me'],
  };
}

// ------------------------------------------------------------------ answers

interface Entry {
  /** Words that identify the topic (question side). */
  keys: string;
  /** The answer text's own words count a little, so a detailed question still finds it. */
  body: string;
  answer: () => BotAnswer;
}

export interface Brain {
  answer: (question: string) => BotAnswer;
  greeting: () => BotAnswer;
  about: () => BotAnswer;
  features: () => BotAnswer;
  pricing: () => BotAnswer;
  howToBuy: () => BotAnswer;
  contact: () => BotAnswer;
  limits: () => BotAnswer;
  /** Where to buy a plan: Billing when signed in, else sign up (or Contact when sign-up is off). */
  buyLink: (plan: PublicPlan) => BotLink;
}

export function createBrain(site: SiteContent | null, plans: PublicPlan[], opts: { signedIn: boolean } = { signedIn: false }): Brain {
  const brand = site?.brand ?? {};
  const name = brand.name || 'WapHub';
  const trialDays = brand.trial_days ?? 14;
  const signupEnabled = brand.signup_enabled !== false;
  const modules = site?.features?.modules ?? [];
  const faq = site?.faq?.items ?? [];
  const configured = site?.pricing?.plan_features ?? [];

  const buyLink = (plan: PublicPlan): BotLink =>
    opts.signedIn
      ? { label: `Buy ${plan.label}`, to: '/billing' }
      : signupEnabled
        ? { label: `Start with ${plan.label}`, to: `/signup?plan=${encodeURIComponent(plan.key)}` }
        : { label: `Ask for ${plan.label}`, to: '/contact' };

  const about = (): BotAnswer => ({
    text: brand.description || site?.about?.subtitle || `${name} helps businesses talk to their customers on WhatsApp.`,
    bullets: [
      ...(site?.about?.story ?? []).slice(0, 2),
      ...(site?.about?.mission ? [site.about.mission] : []),
    ].filter(Boolean),
    links: [{ label: 'About us', to: '/about' }, { label: 'See all features', to: '/features' }],
    chips: ['Features', 'Plans & pricing', 'Suggest a plan for me'],
  });

  const features = (): BotAnswer => ({
    text: `Here is what you can do with ${name}:`,
    bullets: modules.map((m) => `${m.title} — ${m.description}`),
    links: [{ label: 'All features', to: '/features' }],
    chips: [...modules.slice(0, 4).map((m) => m.title), 'What can it not do?'],
  });

  const pricing = (): BotAnswer => ({
    text: plans.length > 0 ? `We have ${plans.length} monthly plans — start with a ${trialDays}-day free trial. Tap a plan for details:` : 'Our plans are on the Pricing page.',
    plans,
    links: [{ label: 'Compare all plans', to: '/pricing' }],
    chips: ['Suggest a plan for me', 'How do I buy?'],
  });

  const planDetail = (plan: PublicPlan): BotAnswer => {
    const lines = configured.find((c) => c.plan === plan.key)?.features ?? [];
    const rates = plan.billing_model === 'wallet' && plan.message_rates
      ? [`Per message: marketing ₹${plan.message_rates.marketing}, utility ₹${plan.message_rates.utility}, authentication ₹${plan.message_rates.authentication}, service ₹${plan.message_rates.service}${plan.free_service_per_month ? ` (first ${plan.free_service_per_month.toLocaleString('en-IN')} service messages a month free)` : ''}`]
      : [];
    return {
      text: `${planSummary(plan)}.${plan.description ? ` ${plan.description}` : ''}`,
      bullets: [...lines, ...rates],
      links: [buyLink(plan), { label: 'Compare plans', to: '/pricing' }],
      plan,
      chips: ['Suggest a plan for me', 'How do I buy?'],
    };
  };

  const howToBuy = (): BotAnswer => ({
    text: opts.signedIn ? 'You are signed in — buy or change your plan on Billing & Plans:' : 'Buying takes a couple of minutes:',
    bullets: opts.signedIn
      ? ['Open Billing & Plans.', 'Pick the plan and pay online, or ask for an invoice and pay by bank transfer.', 'Your plan starts as soon as the payment is confirmed.']
      : [
          'Open Pricing and pick the plan that fits (or ask me to suggest one).',
          signupEnabled ? `Create your account — the first ${trialDays} days are free.` : 'Contact us and we will set up your account.',
          'Pay from Billing & Plans: online, or ask for an invoice.',
          'Connect your WhatsApp number and start sending.',
        ],
    links: opts.signedIn
      ? [{ label: 'Billing & Plans', to: '/billing' }]
      : [{ label: 'See pricing', to: '/pricing' }, ...(signupEnabled ? [{ label: 'Start free trial', to: '/signup' }] : [{ label: 'Contact us', to: '/contact' }])],
    chips: ['Suggest a plan for me', 'Plans & pricing'],
  });

  const contact = (): BotAnswer => ({
    text: 'You can reach our team here:',
    bullets: [
      brand.support_email ? `Email: ${brand.support_email}` : '',
      brand.support_phone ? `Phone / WhatsApp: ${brand.support_phone}` : '',
      brand.business_hours ? `Hours: ${brand.business_hours}` : '',
      site?.contact?.response_time ?? '',
    ].filter(Boolean),
    links: [{ label: 'Contact page', to: '/contact' }],
    chips: ['Raise a complaint', 'Suggest a plan for me'],
  });

  const limits = (): BotAnswer => ({
    text: `Good to know before you buy — what ${name} does not do:`,
    bullets: LIMITS,
    links: [{ label: 'Compare plans', to: '/pricing' }],
    chips: ['Suggest a plan for me', 'Talk to sales'],
  });

  const industries = site?.home?.industries ?? [];
  const useCases = (): BotAnswer => ({
    text: `${name} works for any business that talks to customers on WhatsApp. It runs in your web browser — on a computer, tablet or phone — so there is nothing to install.`,
    bullets: [
      ...industries.map((i) => `${i.title} — ${i.description}`),
      'Connect your own WhatsApp number by scanning a QR code, or use the official Meta API (green tick).',
    ],
    links: [{ label: 'See all features', to: '/features' }],
    chips: ['Features', 'Suggest a plan for me', 'Plans & pricing'],
  });

  const greeting = (): BotAnswer => ({
    text: `Hi! I'm the ${name} assistant. Ask me anything about ${name}, its features and plans — or raise and track a complaint. What would you like to do?`,
    chips: MENU,
  });

  const entries: Entry[] = [
    { keys: `about what is ${name} company kaun introduction overview`, body: brand.description ?? '', answer: about },
    { keys: 'where use uses using used usage industry industries business businesses who for kaha kahan kahaan kis kiske case cases device devices mobile phone computer laptop install', body: industries.map((i) => i.title).join(' '), answer: useCases },
    { keys: 'features feature what can do services capabilities kya kya kar sakta use cases modules', body: modules.map((m) => m.title).join(' '), answer: features },
    { keys: 'price prices pricing plan plans cost costs kitna rate rates charges charge fees paisa rupees monthly per message wallet', body: plans.map((p) => p.label).join(' '), answer: pricing },
    { keys: 'buy purchase kharid kharidna subscribe subscription signup sign up register payment pay kaise le start get started', body: '', answer: howToBuy },
    { keys: 'trial free demo test try', body: '', answer: () => ({ ...howToBuy(), text: signupEnabled ? `Yes — every new account gets a ${trialDays}-day free trial. No payment is needed to start.` : 'Contact us and we will set up a demo for you.' }) },
    { keys: 'contact phone email call sales talk baat number address hours reach', body: '', answer: contact },
    { keys: 'cannot cant can not limitation limitations not possible nahi nhi kya nahi drawback missing', body: '', answer: limits },
    ...modules.map((m) => ({
      keys: `${m.title} ${m.title}`,
      body: `${m.description} ${(m.bullets ?? []).join(' ')}`,
      answer: (): BotAnswer => ({
        text: `${m.title}: ${m.description}`,
        bullets: m.bullets ?? [],
        links: [{ label: 'All features', to: '/features' }],
        chips: ['Suggest a plan for me', 'Plans & pricing'],
      }),
    })),
    ...faq.map((f) => ({
      keys: f.question,
      body: f.answer,
      answer: (): BotAnswer => ({ text: f.answer, chips: ['Plans & pricing', 'Suggest a plan for me', 'Talk to sales'] }),
    })),
  ];

  const answer = (question: string): BotAnswer => {
    const n = normalise(question);
    const q = tokens(question);

    // A complaint ID, or asking about one -> tracking.
    // A complaint ID is "WH-" + 6 (the dash is required: "whatsapp" is wh + 6 letters too).
    if (/\bwh[-\s][a-hj-np-z2-9]{6}\b/i.test(question) || (has(n, ['track', 'status', 'complaint id', 'ticket id']) && has(n, ['complaint', 'ticket', 'issue', 'id', 'track']))) {
      return { text: 'Sure — enter your complaint ID and email and I will show its status and our replies.', flow: 'track' };
    }
    if (has(n, ['complaint', 'complain', 'issue', 'problem', 'not working', 'nahi chal', 'nhi chal', 'kaam nahi', 'error', 'shikayat', 'ticket', 'support', 'help desk', 'bug', 'refund'])) {
      return { text: 'Sorry to hear that. Tell me what happened and our support team will get back to you — you will get a complaint ID to track it.', flow: 'raise' };
    }
    if (has(n, ['hi', 'hello', 'hey', 'hii', 'namaste', 'namaskar', 'good morning', 'good evening']) && q.length <= 2) return greeting();

    // A named plan.
    const named = plans.find((p) => n.includes(` ${p.label.toLowerCase()} `) || n.includes(` ${p.key.replace(/_/g, ' ')} `));
    if (named && !has(n, ['suggest', 'recommend', 'which', 'konsa', 'kaunsa', 'best'])) return planDetail(named);

    // A requirement in any words -> a plan suggestion: "I need CRM and a chatbot for 3 users",
    // "hamari coaching hai, students ko fees reminder bhejna hai", "we are a real estate agency".
    const parsed = parseNeeds(question);
    const describes = has(n, REQUIREMENT_WORDS);
    const business = needsForBusiness(question);
    const needs = [...new Set<Need>([...parsed.needs, ...business])];
    if (needs.length > 0 && (describes || parsed.users !== null || needs.length >= 2 || business.length > 0)) {
      return suggestionAnswer(plans, needs, parsed.users ?? 1, buyLink, true);
    }
    if (describes && has(n, ['plan', 'plans', 'suggest', 'recommend', 'konsa', 'kaunsa', 'which'])) {
      return { text: 'Happy to help you choose. Tell me about your business in your own words, or pick everything you need:', flow: 'suggest' };
    }

    let best: Entry | null = null;
    let bestScore = 0;
    for (const e of entries) {
      const score = overlap(q, e.keys) * 2 + overlap(q, e.body) * 0.6;
      if (score > bestScore) {
        best = e;
        bestScore = score;
      }
    }
    if (best && bestScore >= 1) return best.answer();

    return {
      text: `I'm not sure I understood that. I can tell you about ${name}, its features and plans, suggest a plan, or pass your question to our team as a complaint.`,
      chips: MENU,
      unknown: true,
    };
  };

  return { answer, greeting, about, features, pricing, howToBuy, contact, limits, buyLink };
}
