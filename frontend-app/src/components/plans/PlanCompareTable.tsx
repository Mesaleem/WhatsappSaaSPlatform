import { Fragment, type ReactNode } from 'react';
import { Check, Info, Minus } from 'lucide-react';
import type { PlanLimits } from '../../types/account';
import { formatRupees, periodLabel, type PlanCardPlan } from './PlanCard';

/**
 * "Compare plans" (2026-10-18, like AiSensy's): every plan side by side, built from the same plan
 * data as the cards, so the website and the app's Billing page always agree with the plans
 * themselves -- prices, the WhatsApp message rates, limits and features. An optional "Custom"
 * column stands for a plan built with sales.
 */

/** capability label (plans' `features`) -> what the customer reads, in display order */
const FEATURE_ROWS: { label: string; title: string; hint?: string }[] = [
  { label: 'WhatsApp Messaging', title: 'Send messages', hint: 'Single, bulk and CSV sends, templates, scheduled messages and the WhatsApp inbox.' },
  { label: 'Journey Automation', title: 'Chatbot & journey builder', hint: 'Keyword auto-replies and visual journeys that run 24×7.' },
  { label: 'CRM', title: 'CRM', hint: 'Leads, pipeline, deals, companies, tasks, quotations, invoices and payments.' },
  { label: 'Social Media', title: 'Facebook & Instagram', hint: 'Connect Pages, publish posts and answer comments and messages in one inbox.' },
  { label: 'Ads', title: 'Meta Ads', hint: 'Launch click-to-WhatsApp and lead ads and follow their results.' },
  { label: 'AI', title: 'AI writing & replies', hint: 'Write templates and posts with AI and use AI replies in journeys.' },
  { label: 'External API Calls', title: 'Developer API & webhooks', hint: 'Send from your own software with an API key and receive webhooks.' },
];
const KNOWN = new Set([...FEATURE_ROWS.map((r) => r.label), 'WhatsApp Groups']);

const LIMIT_ROWS: { key: keyof PlanLimits; title: string }[] = [
  { key: 'max_users', title: 'Team users' },
  { key: 'max_meta_templates', title: 'Message templates' },
  { key: 'max_flows', title: 'Journeys / flows' },
  { key: 'max_broadcasts_per_month', title: 'Broadcasts / month' },
];

const RATE_ROWS: { key: 'marketing' | 'utility' | 'authentication' | 'service'; title: string; hint: string }[] = [
  { key: 'marketing', title: 'Marketing message', hint: 'Offers, promotions and announcements sent with an approved template.' },
  { key: 'utility', title: 'Utility message', hint: 'Order updates, alerts and reminders sent with an approved template.' },
  { key: 'authentication', title: 'Authentication message', hint: 'One-time passwords and login codes.' },
  { key: 'service', title: 'Service message', hint: 'Your replies within 24 hours of the customer’s message: inbox, chatbot and journey replies.' },
];

const yes = <Check className="mx-auto h-4 w-4 text-emerald-600" strokeWidth={3} aria-label="Included" />;
const no = <Minus className="mx-auto h-4 w-4 text-slate-300" aria-label="Not included" />;
const rupees = (n: number) => `₹${n.toLocaleString('en-IN', { maximumFractionDigits: 3 })}`;
const strong = (text: string) => <span className="font-semibold text-slate-900">{text}</span>;

/** A plan with WhatsApp only to send from the CRM (no general sending). */
const crmOnly = (plan: PlanCardPlan) => plan.engine_type !== 'none' && plan.sends_messages === false;

function messagesCell(plan: PlanCardPlan): ReactNode {
  if (plan.engine_type === 'none') return no;
  if (crmOnly(plan)) return 'CRM documents only';
  if (plan.billing_model === 'wallet') return 'Pay per message';
  if (plan.billing_model === 'unlimited' || plan.total_allocated_messages === null) return 'Unlimited';
  return plan.total_allocated_messages.toLocaleString('en-IN');
}

function engineCell(plan: PlanCardPlan): ReactNode {
  if (plan.engine_type === 'meta') return 'Official Meta API';
  if (plan.engine_type === 'qr') return 'QR scan';
  return no;
}

function rateCell(plan: PlanCardPlan, key: (typeof RATE_ROWS)[number]['key']): ReactNode {
  if (plan.billing_model === 'wallet' && plan.message_rates) return strong(rupees(plan.message_rates[key]));
  if (plan.engine_type === 'none' || (crmOnly(plan) && key !== 'service')) return no;
  return 'Included';
}

function freeServiceCell(plan: PlanCardPlan): ReactNode {
  if (plan.billing_model === 'wallet') return strong((plan.free_service_per_month ?? 0).toLocaleString('en-IN'));
  return plan.engine_type === 'none' ? no : 'Unlimited';
}

function limitCell(plan: PlanCardPlan, key: keyof PlanLimits): ReactNode {
  // A limit means nothing without its feature: no journeys on Starter, so no "Unlimited" flows.
  if (key === 'max_flows' && !(plan.features ?? []).includes('Journey Automation')) return no;
  const value = plan.limits?.[key];
  if (value === undefined || value === null) return 'Unlimited';
  if (value === 0) return no;
  return value.toLocaleString('en-IN');
}

function groupsCell(plan: PlanCardPlan): ReactNode {
  if ((plan.features ?? []).includes('WhatsApp Groups')) return yes;
  // Native groups are a paid add-on on a QR plan; the official Meta API has no groups at all.
  return plan.engine_type === 'qr' ? 'Add-on' : no;
}

function Hint({ text }: { text?: string }) {
  if (!text) return null;
  return (
    // Decorative: the explanation shows on hover and stays out of the row's accessible name.
    <span title={text} aria-hidden="true" className="ml-1.5 inline-flex cursor-help align-middle">
      <Info className="h-3.5 w-3.5 text-slate-400" />
    </span>
  );
}

type Row = { title: string; hint?: string; cell: (p: PlanCardPlan) => ReactNode };

export default function PlanCompareTable({ plans, highlightKey, showCustom = false }: { plans: PlanCardPlan[]; highlightKey?: string | null; showCustom?: boolean }) {
  if (plans.length < 2) return null;

  const wallet = plans.some((p) => p.billing_model === 'wallet' && p.message_rates);
  const extraFeatures = Array.from(new Set(plans.flatMap((p) => p.features ?? []).filter((f) => !KNOWN.has(f))));

  const sections: { title: string; rows: Row[] }[] = [
    {
      title: 'Plan',
      rows: [
        { title: 'Price', cell: (p) => <span className="font-semibold text-slate-900">{formatRupees(p.total_amount)}<span className="font-normal text-slate-500"> / {periodLabel(p.duration_days)}</span></span> },
        { title: 'WhatsApp connection', hint: 'QR scan links your own WhatsApp number; the official Meta API is WhatsApp Business Platform.', cell: engineCell },
        { title: 'Messages', cell: messagesCell },
      ],
    },
    ...(wallet
      ? [{
          title: 'WhatsApp message rates (India, from 1 Oct 2026)',
          rows: [
            ...RATE_ROWS.map((r) => ({ title: r.title, hint: r.hint, cell: (p: PlanCardPlan) => rateCell(p, r.key) })),
            { title: 'Free service messages / month', hint: 'Service messages up to this number each month cost nothing.', cell: freeServiceCell },
          ],
        }]
      : []),
    {
      title: 'Numbers, team & limits',
      rows: [
        { title: 'WhatsApp numbers', hint: 'One number is included; add more numbers any time as a paid add-on.', cell: (p) => (p.engine_type === 'none' ? no : '1 included, more as add-on') },
        ...LIMIT_ROWS.map((r) => ({ title: r.title, cell: (p: PlanCardPlan) => limitCell(p, r.key) })),
      ],
    },
    {
      title: 'Features',
      rows: [
        ...FEATURE_ROWS.map((r) => ({
          title: r.title,
          hint: r.hint,
          // Sending is a flag on the plan (sends_messages); the rest are its feature labels.
          cell: (p: PlanCardPlan) => (r.label === 'WhatsApp Messaging' ? (p.sends_messages ?? (p.features ?? []).includes(r.label)) : (p.features ?? []).includes(r.label)) ? yes : no,
        })),
        { title: 'Contact groups', hint: 'Your own contact lists for bulk sends: each member gets their own message. Free with sending.', cell: (p) => (p.sends_messages === false || p.engine_type === 'none' ? no : yes) },
        { title: 'Native WhatsApp groups', hint: 'Send to real WhatsApp group chats from a QR number: a paid add-on (Add-ons page).', cell: groupsCell },
        ...extraFeatures.map((f) => ({ title: f, cell: (p: PlanCardPlan) => ((p.features ?? []).includes(f) ? yes : no) })),
      ],
    },
    {
      title: 'Support',
      rows: [
        // Owner request 2026-10-18: every plan.
        { title: 'Customer support 24×7', hint: 'Raise a complaint any time from the website assistant or Help & Support, and follow our replies.', cell: () => yes },
      ],
    },
  ];

  const col = (key: string) => (key === highlightKey ? 'bg-emerald-50/70' : '');
  const columns = plans.length + (showCustom ? 1 : 0);

  return (
    <div className="overflow-x-auto rounded-2xl border border-slate-200 bg-white shadow-sm" data-testid="plan-compare">
      <table className="w-full min-w-[720px] border-collapse text-sm">
        <thead>
          <tr className="border-b border-slate-200">
            <th scope="col" className="sticky left-0 z-10 w-1/4 bg-white px-4 py-4 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
              Compare plans
            </th>
            {plans.map((p) => (
              <th key={p.key} scope="col" className={`px-4 py-4 text-center font-display text-base font-bold text-slate-900 ${col(p.key)}`}>
                {p.label}
              </th>
            ))}
            {showCustom && (
              <th scope="col" className="px-4 py-4 text-center font-display text-base font-bold text-slate-900">
                Custom
              </th>
            )}
          </tr>
        </thead>
        <tbody>
          {sections.map((section) => (
            <Fragment key={section.title}>
              <tr className="bg-slate-50">
                <th colSpan={columns + 1} scope="colgroup" className="px-4 py-2.5 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                  {section.title}
                </th>
              </tr>
              {section.rows.map((row) => (
                <tr key={row.title} className="border-t border-slate-100">
                  <th scope="row" className="sticky left-0 z-10 bg-white px-4 py-3 text-left font-normal text-slate-700">
                    {row.title}
                    <Hint text={row.hint} />
                  </th>
                  {plans.map((p) => (
                    <td key={p.key} className={`px-4 py-3 text-center text-slate-700 ${col(p.key)}`}>
                      {row.cell(p)}
                    </td>
                  ))}
                  {showCustom && <td className="px-4 py-3 text-center font-semibold text-slate-900">Custom</td>}
                </tr>
              ))}
            </Fragment>
          ))}
        </tbody>
      </table>
    </div>
  );
}
