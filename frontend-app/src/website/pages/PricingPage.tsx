import { useEffect, useState } from 'react';
import { BadgeCheck, Check, Columns3, Info, Loader2, ShieldCheck, Sparkles, SlidersHorizontal, Zap } from 'lucide-react';
import { useAuth } from '../../core/context/AuthContext';
import { cachedPlans, loadPlans } from '../siteData';
import type { PublicPlan } from '../../types/site';
import { useSiteContent } from '../SiteContentContext';
import PerMessageRates from '../../components/common/PerMessageRates';
import PlanCompareModal from '../../components/plans/PlanCompareModal';
import PlanCard, { ENGINE_LABELS, SUPPORT_LINE, formatRupees, messagesLine, periodLabel, planFeatureLines } from '../../components/plans/PlanCard';
import { ButtonLink, Container, FaqList, PageHero, SectionHeading, list } from '../ui';

export { periodLabel, formatRupees };

/** Meta plans (2026-10-17): the per-message rates in their own box, at the live rates. */
function RatesBox({ plan }: { plan: PublicPlan }) {
  if (plan.billing_model !== 'wallet' || !plan.message_rates) return null;
  return <PerMessageRates rates={plan.message_rates} freeServicePerMonth={plan.free_service_per_month ?? 0} testId={`rates-${plan.key}`} />;
}

/** Feature lines for a plan -- the same function the app's Billing page uses (PlanCard). */
function featuresFor(plan: PublicPlan, configured: { plan: string; features: string[] }[]): string[] {
  return planFeatureLines(plan, configured);
}

function PriceBlock({ plan, taxRate, large }: { plan: PublicPlan; taxRate: number; large?: boolean }) {
  return (
    <>
      {/* The headline is what the customer pays (no GST is added since 2026-10-14). */}
      <p className="flex items-baseline gap-1">
        <span className={`font-display font-extrabold tracking-tight text-slate-900 ${large ? 'text-6xl' : 'text-4xl'}`}>{formatRupees(plan.total_amount)}</span>
        <span className="text-sm text-slate-500">/ {periodLabel(plan.duration_days)}</span>
      </p>
      {taxRate > 0 && (
        <p className="mt-1 text-xs text-slate-400">
          incl. {Math.round(taxRate * 100)}% GST ({formatRupees(plan.price)} + {formatRupees(plan.tax_amount)} GST)
        </p>
      )}
    </>
  );
}

export default function PricingPage() {
  const { content } = useSiteContent();
  const { isAuthenticated } = useAuth();
  // Prefetched at start-up (website/siteData.ts); a returning visitor sees the saved copy at once.
  const [plans, setPlans] = useState<PublicPlan[] | null>(() => cachedPlans()?.data ?? null);
  const [taxRate, setTaxRate] = useState(() => cachedPlans()?.tax_rate ?? 0);
  const [error, setError] = useState(false);
  const [comparing, setComparing] = useState(false);

  useEffect(() => {
    loadPlans()
      .then((res) => {
        setPlans(res.data);
        setTaxRate(res.tax_rate);
      })
      .catch(() => setError(cachedPlans() === null));
  }, []);

  if (!content) return null;
  const { pricing, faq, brand } = content;
  const signupEnabled = brand.signup_enabled !== false;
  const trialDays = Number(brand.trial_days) || 0;
  const configured = list(pricing.plan_features);

  const ctaFor = (plan: PublicPlan) =>
    isAuthenticated ? '/billing' : signupEnabled ? `/signup?plan=${encodeURIComponent(plan.key)}` : '/contact';
  const ctaLabel = isAuthenticated ? 'Buy in Billing' : pricing.cta || 'Choose plan';

  return (
    <>
      <PageHero title={pricing.title} subtitle={pricing.subtitle}>
        {signupEnabled && trialDays > 0 && !isAuthenticated && (
          <p className="mx-auto mt-6 inline-flex items-center gap-2 rounded-full bg-emerald-100 px-4 py-1.5 text-sm font-semibold text-emerald-800">
            <Sparkles className="h-4 w-4" /> Start with a {trialDays}-day free trial — no card needed
          </p>
        )}
        {plans && plans.length > 1 && (
          <p className="mt-5">
            <button
              type="button"
              onClick={() => setComparing(true)}
              className="inline-flex items-center gap-2 rounded-full border border-emerald-600 bg-white px-5 py-2 text-sm font-semibold text-emerald-800 shadow-sm hover:bg-emerald-50"
            >
              <Columns3 className="h-4 w-4" /> Compare plans
            </button>
          </p>
        )}
      </PageHero>

      <section className="pb-16">
        <Container>
          {error ? (
            <p className="py-16 text-center text-slate-500">Plans could not be loaded right now. Please refresh, or contact us for pricing.</p>
          ) : plans === null ? (
            <div className="flex justify-center py-20" role="status" aria-label="Loading plans">
              <Loader2 className="h-7 w-7 animate-spin text-emerald-600" />
            </div>
          ) : plans.length === 0 ? (
            <div className="mx-auto max-w-lg rounded-2xl border border-slate-200 bg-slate-50 p-8 text-center">
              <p className="font-semibold text-slate-900">Plans are being updated</p>
              <p className="mt-2 text-sm text-slate-600">Contact us and we will share the right plan for your business.</p>
              <ButtonLink to="/contact" className="mt-5">Contact sales</ButtonLink>
            </div>
          ) : plans.length === 1 ? (
            <Spotlight plan={plans[0]} features={featuresFor(plans[0], configured)} taxRate={taxRate} cta={ctaFor(plans[0])} ctaLabel={ctaLabel} />
          ) : (
            <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
              {plans.map((plan) => {
                const featured = pricing.featured_plan === plan.key;
                return (
                  <PlanCard
                    key={plan.key}
                    plan={plan}
                    configured={configured}
                    highlight={featured}
                    badge={featured ? 'Recommended' : undefined}
                    taxRate={taxRate}
                    action={
                      <ButtonLink to={ctaFor(plan)} variant={featured ? 'primary' : 'secondary'} className="w-full">
                        {ctaLabel}
                      </ButtonLink>
                    }
                  />
                );
              })}
              <CustomPlanCard />
            </div>
          )}

          {/* Compare plans (2026-10-18): every plan side by side, in a modal. */}
          {comparing && plans && <PlanCompareModal plans={plans} highlightKey={pricing.featured_plan} onClose={() => setComparing(false)} />}

          {list(pricing.notes).length > 0 && (
            <div className="mx-auto mt-10 max-w-3xl space-y-2">
              {list(pricing.notes).map((note, i) => (
                <p key={i} className="flex items-start gap-2 text-sm text-slate-500">
                  <Info className="mt-0.5 h-4 w-4 shrink-0 text-slate-400" /> {note}
                </p>
              ))}
            </div>
          )}
        </Container>
      </section>

      {list(faq.items).length > 0 && (
        <section className="bg-slate-50 py-20">
          <Container>
            <SectionHeading eyebrow="FAQ" title={faq.title} />
            <div className="mt-12">
              <FaqList faq={faq} />
            </div>
          </Container>
        </section>
      )}
    </>
  );
}

/**
 * Plan restructure (2026-10-15) — "Custom": a plan built for one business by
 * the sales team, with only the features it needs (e.g. only CRM, only the
 * journey builder, CRM + ads) and its own users / templates / broadcasts
 * limits and price.
 */
function CustomPlanCard() {
  return (
    <div data-testid="plan-custom" className="relative flex flex-col rounded-3xl border border-dashed border-emerald-300 bg-emerald-50/40 p-7">
      <h3 className="flex items-center gap-2 font-display text-xl font-bold text-slate-900">
        <SlidersHorizontal className="h-5 w-5 text-emerald-700" /> Custom
      </h3>
      <p className="mt-2 text-sm text-slate-600">Need only some features, or more users, templates or broadcasts? We build a plan just for you.</p>
      <p className="mt-6 font-display text-3xl font-extrabold tracking-tight text-slate-900">Your price</p>
      <ButtonLink to="/contact" variant="secondary" className="mt-6 w-full">
        Contact sales
      </ButtonLink>
      <ul className="mt-7 space-y-2.5 border-t border-emerald-100 pt-6">
        {['Pick only the features you need — CRM, journeys, ads, broadcasts', 'Your own number of users, templates and journeys', 'Meta API or WhatsApp by QR', 'One simple price, no hidden charges', SUPPORT_LINE].map((f) => (
          <li key={f} className="flex items-start gap-2.5 text-sm text-slate-600">
            <Check className="mt-0.5 h-4 w-4 shrink-0 text-emerald-600" strokeWidth={3} /> {f}
          </li>
        ))}
      </ul>
    </div>
  );
}

/** One plan on its own: a large price card beside the full "What's included" grid. */
function Spotlight({ plan, features, taxRate, cta, ctaLabel }: { plan: PublicPlan; features: string[]; taxRate: number; cta: string; ctaLabel: string }) {
  return (
    <div data-testid={`plan-${plan.key}`} className="mx-auto grid max-w-6xl overflow-hidden rounded-[2rem] border border-slate-200 bg-white shadow-2xl shadow-slate-900/5 lg:grid-cols-[0.9fr_1.1fr]">
      <div className="relative overflow-hidden bg-gradient-to-br from-emerald-600 via-emerald-700 to-teal-800 p-8 text-white sm:p-10">
        <div aria-hidden="true" className="absolute -right-16 -top-16 h-56 w-56 rounded-full bg-white/10 blur-2xl" />
        <div aria-hidden="true" className="absolute -bottom-20 -left-10 h-56 w-56 rounded-full bg-teal-300/20 blur-2xl" />
        <div className="relative">
          <span className="inline-flex items-center gap-1.5 rounded-full bg-white/15 px-3 py-1 text-xs font-semibold ring-1 ring-white/25">
            <Zap className="h-3.5 w-3.5" /> {ENGINE_LABELS[plan.engine_type] ?? plan.engine_type}
          </span>
          <h3 className="mt-5 font-display text-3xl font-bold">{plan.label}</h3>
          {plan.description && <p className="mt-2 text-emerald-50">{plan.description}</p>}

          <div className="mt-8 rounded-2xl bg-white p-6 text-slate-900 shadow-xl">
            <PriceBlock plan={plan} taxRate={taxRate} large />
            <ButtonLink to={cta} className="mt-6 w-full py-3.5 text-base">{ctaLabel}</ButtonLink>
            <RatesBox plan={plan} />
            <p className="mt-3 flex items-center justify-center gap-1.5 text-xs text-slate-500">
              <ShieldCheck className="h-3.5 w-3.5 text-emerald-600" /> Secure online payment · valid for {plan.duration_days} days
            </p>
          </div>

          <div className="mt-8 grid grid-cols-2 gap-3 text-sm">
            {[
              [messagesLine(plan) ?? '—', 'per ' + periodLabel(plan.duration_days)],
              ['1 number', 'included'],
            ].map(([v, k]) => (
              <div key={k} className="rounded-xl bg-white/10 p-3 ring-1 ring-white/20">
                <p className="font-display text-lg font-bold">{v}</p>
                <p className="text-xs text-emerald-100">{k}</p>
              </div>
            ))}
          </div>
        </div>
      </div>

      <div className="p-8 sm:p-10">
        <p className="flex items-center gap-2 text-sm font-semibold uppercase tracking-wider text-emerald-600">
          <BadgeCheck className="h-4 w-4" /> What's included
        </p>
        <h4 className="mt-2 font-display text-2xl font-bold text-slate-900">Everything you need to start on WhatsApp</h4>
        <ul className="mt-8 grid gap-x-6 gap-y-4 sm:grid-cols-2">
          {features.map((f, i) => (
            <li key={i} className="flex items-start gap-3 text-sm text-slate-700">
              <span className="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-700">
                <Check className="h-3 w-3" strokeWidth={3} />
              </span>
              {f}
            </li>
          ))}
        </ul>
      </div>
    </div>
  );
}
