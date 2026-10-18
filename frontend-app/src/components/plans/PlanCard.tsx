import type { ReactNode } from 'react';
import { Check } from 'lucide-react';
import { describePlanLimit, type PlanLimits } from '../../types/account';
import PerMessageRates, { type MessageRates } from '../common/PerMessageRates';

/**
 * One plan card for the website (Pricing) and the app (Billing & Plans) -- 2026-10-17, so a plan
 * reads the same everywhere: name, description, price, button, per-message rates (wallet plans)
 * and the feature lines, always in that order. The description is held to three lines and the
 * price block to one height, so the buttons of a row of cards line up.
 */
export interface PlanCardPlan {
  key: string;
  label: string;
  description: string | null;
  engine_type: string;
  billing_model: string;
  total_allocated_messages: number | null;
  duration_days: number;
  price?: string;
  tax_amount?: string;
  total_amount: string;
  limits?: PlanLimits | null;
  features?: string[];
  /** General WhatsApp sending (whatsapp_send); false on the CRM plan, which sends only from the CRM. */
  sends_messages?: boolean;
  message_rates?: MessageRates | null;
  free_service_per_month?: number | null;
}

/** Feature lines a Super Admin set for a plan (Website Content → Pricing). */
export type ConfiguredPlanFeatures = { plan: string; features: string[] }[];

export const ENGINE_LABELS: Record<string, string> = {
  qr: 'WhatsApp via QR scan',
  meta: 'Official Meta Cloud API',
  none: 'CRM only (no WhatsApp sending)',
};

export function periodLabel(days: number): string {
  if (days === 30 || days === 31) return 'month';
  if (days === 90) return '3 months';
  if (days === 180) return '6 months';
  if (days === 365 || days === 366) return 'year';
  return `${days} days`;
}

export function formatRupees(amount: string): string {
  const n = Number(amount);
  if (!Number.isFinite(n)) return amount;
  return `₹${n.toLocaleString('en-IN', { maximumFractionDigits: n % 1 === 0 ? 0 : 2 })}`;
}

export function messagesLine(plan: PlanCardPlan): string | null {
  if (plan.engine_type === 'none') return null;
  if (plan.billing_model === 'wallet') return 'Pay per message from your prepaid wallet';
  if (plan.billing_model === 'unlimited' || plan.total_allocated_messages === null) return 'Unlimited messages';
  return `${plan.total_allocated_messages.toLocaleString('en-IN')} messages`;
}

const clean = (lines: unknown): string[] =>
  Array.isArray(lines) ? lines.map((l) => String(l ?? '').trim()).filter((l) => l.length > 0) : [];

/** Every plan includes it (owner request 2026-10-18) -- the last line of every plan card. */
export const SUPPORT_LINE = 'Customer support 24×7';

/**
 * The feature lines of a plan: the Super Admin's list when set, else derived from the plan itself,
 * and always ending with the 24×7 support line (unless the list already mentions support).
 */
export function planFeatureLines(plan: PlanCardPlan, configured: ConfiguredPlanFeatures = []): string[] {
  const lines = baseFeatureLines(plan, configured);
  return lines.some((l) => /support|24\s*[x×*]\s*7/i.test(l)) ? lines : [...lines, SUPPORT_LINE];
}

function baseFeatureLines(plan: PlanCardPlan, configured: ConfiguredPlanFeatures): string[] {
  const custom = configured.find((p) => p.plan === plan.key);
  if (custom && clean(custom.features).length > 0) return clean(custom.features);

  const limits = plan.limits
    ? (Object.keys(plan.limits) as (keyof PlanLimits)[])
        .map((k) => describePlanLimit(k, plan.limits![k]))
        .filter((t): t is string => t !== null && !t.startsWith('No '))
        .map((t) => t.charAt(0).toUpperCase() + t.slice(1))
    : [];
  const messages = messagesLine(plan);
  // Meta plans: templates are unlimited -- each template message is paid from the wallet (2026-10-18).
  const templates = plan.engine_type === 'meta' && plan.limits && plan.limits.max_meta_templates === null ? ['Unlimited Meta templates'] : [];

  return [
    ...(messages ? [messages] : []),
    ...templates,
    ENGINE_LABELS[plan.engine_type] ?? plan.engine_type,
    ...(plan.engine_type === 'none' ? [] : ['1 WhatsApp number included']),
    ...limits,
    ...clean(plan.features),
  ];
}

export default function PlanCard({
  plan,
  configured = [],
  action,
  badge,
  tag,
  highlight = false,
  taxRate = 0,
  testId,
}: {
  plan: PlanCardPlan;
  configured?: ConfiguredPlanFeatures;
  /** The button (and any note under it). */
  action: ReactNode;
  /** A pill on the top edge, e.g. "Recommended" or "Current plan". */
  badge?: string;
  /** A small tag next to the name, e.g. "Your custom plan". */
  tag?: string;
  highlight?: boolean;
  taxRate?: number;
  testId?: string;
}) {
  const showRates = plan.billing_model === 'wallet' && plan.message_rates;

  return (
    <article
      data-testid={testId ?? `plan-${plan.key}`}
      className={`relative flex h-full flex-col rounded-2xl border bg-white p-6 transition ${
        highlight ? 'border-emerald-500 shadow-lg shadow-emerald-600/10 ring-4 ring-emerald-100' : 'border-slate-200 shadow-sm hover:border-emerald-300 hover:shadow-md'
      }`}
    >
      {badge && (
        <span className="absolute -top-3 left-1/2 -translate-x-1/2 whitespace-nowrap rounded-full bg-emerald-600 px-3 py-1 text-xs font-semibold text-white shadow">
          {badge}
        </span>
      )}

      <div className="flex min-h-[1.75rem] flex-wrap items-center gap-2">
        <h3 className="font-display text-lg font-bold text-slate-900">{plan.label}</h3>
        {tag && <span className="rounded-full bg-teal-50 px-2 py-0.5 text-xs font-semibold text-teal-700 ring-1 ring-inset ring-teal-200">{tag}</span>}
      </div>
      <p className="mt-2 line-clamp-3 min-h-[3.75rem] text-sm leading-5 text-slate-600" title={plan.description ?? undefined}>
        {plan.description}
      </p>

      <div className="mt-5 min-h-[3.25rem]">
        <p className="flex items-baseline gap-1">
          <span className="font-display text-4xl font-extrabold tracking-tight text-slate-900">{formatRupees(plan.total_amount)}</span>
          <span className="text-sm text-slate-500">/ {periodLabel(plan.duration_days)}</span>
        </p>
        {taxRate > 0 && plan.price && plan.tax_amount && (
          <p className="mt-1 text-xs text-slate-400">
            incl. {Math.round(taxRate * 100)}% GST ({formatRupees(plan.price)} + {formatRupees(plan.tax_amount)} GST)
          </p>
        )}
      </div>

      <div className="mt-5">{action}</div>

      {showRates && (
        <PerMessageRates rates={plan.message_rates!} freeServicePerMonth={plan.free_service_per_month ?? 0} testId={`rates-${plan.key}`} className="mt-5" />
      )}

      <ul className="mt-5 flex-1 space-y-2.5 border-t border-slate-100 pt-5">
        {planFeatureLines(plan, configured).map((line, i) => (
          <li key={i} className="flex items-start gap-2.5 text-sm text-slate-600">
            <Check className="mt-0.5 h-4 w-4 shrink-0 text-emerald-600" strokeWidth={3} />
            {line}
          </li>
        ))}
      </ul>
    </article>
  );
}
