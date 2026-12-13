import { useEffect, useRef, useState } from 'react';
import { Loader2, TrendingUp, Users } from 'lucide-react';
import adsService from '../../services/adsService';
import { formatAdMoney, type AdConversionEvent, type AdObjective, type AdPlacement, type AdReachEstimate, type TargetingSpecs } from '../../types/ads';

const people = new Intl.NumberFormat('en-IN', { notation: 'compact', maximumFractionDigits: 1 });
const whole = new Intl.NumberFormat('en-IN');

/** A range around Meta's point estimate, the way Facebook shows it (results vary day to day). */
function range(value: number): string {
  if (value <= 0) return '0';
  const low = Math.max(0, Math.floor(value * 0.75));
  const high = Math.max(low, Math.ceil(value * 1.25));
  return low === high ? whole.format(low) : `${whole.format(low)} – ${whole.format(high)}`;
}

/**
 * Phase A (2026-10-15) — Meta's estimated audience size for the targeting in the
 * launch form (POST /social/ads/reach-estimate), refreshed 800 ms after the last
 * change. Informational only: no estimate never blocks a launch.
 *
 * 2026-12-02 (owner: "per day money spent — how many leads will come, like Facebook"): with the objective and a
 * daily budget it also shows Meta's estimated daily reach and results (leads, website visits, chats, sales…).
 */
export default function AdAudienceEstimate({
  targeting,
  placements,
  objective,
  dailyBudget,
  currency,
  pixelId,
  conversionEvent,
  campaignDays = null,
  adAccountId = null,
  pageId = null,
}: {
  targeting: TargetingSpecs | null;
  placements: AdPlacement[];
  objective?: AdObjective;
  /** Daily budget in the ad account's currency; omitted / 0 = audience only. */
  dailyBudget?: number | null;
  currency?: string | null;
  pixelId?: string | null;
  conversionEvent?: AdConversionEvent | null;
  /** 2026-12-05 — a total budget spread over this many days (dailyBudget is its per-day share). */
  campaignDays?: number | null;
  /** 2026-12-13 — the chosen ad account / Page (null = the first connected). */
  adAccountId?: number | null;
  pageId?: number | null;
}) {
  const [estimate, setEstimate] = useState<AdReachEstimate | null>(null);
  const [state, setState] = useState<'idle' | 'loading' | 'ready' | 'none'>('idle');
  const seq = useRef(0);
  const budget = dailyBudget && dailyBudget > 0 ? dailyBudget : undefined;
  const key = targeting ? JSON.stringify([targeting, placements, objective, budget, pixelId, conversionEvent, adAccountId, pageId]) : '';

  useEffect(() => {
    const mine = ++seq.current;
    if (!targeting) return undefined;
    const timer = setTimeout(() => {
      setState('loading');
      Promise.resolve()
        .then(() =>
          adsService.reachEstimate(targeting, placements, {
            objective: budget ? objective : undefined,
            daily_budget: budget,
            pixel_id: pixelId ?? undefined,
            conversion_event: conversionEvent ?? undefined,
            ad_account_id: adAccountId ?? undefined,
            facebook_page_id: pageId ?? undefined,
          }),
        )
        .then((result) => {
          if (mine !== seq.current) return;
          setEstimate(result);
          setState(result ? 'ready' : 'none');
        })
        .catch(() => {
          if (mine === seq.current) setState('none');
        });
    }, 800);
    return () => clearTimeout(timer);
    // `key` captures every input change; the objects themselves are rebuilt each render.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key]);

  if (!targeting) return null;

  const audienceKnown = state === 'ready' && estimate && estimate.users_lower_bound != null && estimate.users_upper_bound != null;
  const daily = state === 'ready' ? estimate?.daily ?? null : null;

  return (
    <div className="space-y-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm" data-testid="ad-audience-estimate" aria-live="polite">
      <div className="flex items-center gap-2">
        <Users className="h-4 w-4 flex-shrink-0 text-emerald-700" />
        {audienceKnown ? (
          <span className="text-slate-700">
            Estimated audience:{' '}
            <strong className="text-slate-900">
              {people.format(estimate!.users_lower_bound!)} – {people.format(estimate!.users_upper_bound!)} people
            </strong>
          </span>
        ) : state === 'ready' || state === 'none' ? (
          <span className="text-slate-500">Meta has no audience estimate for this targeting right now.</span>
        ) : (
          <span className="inline-flex items-center gap-1 text-slate-500">
            <Loader2 className="h-3.5 w-3.5 animate-spin" /> Estimating audience…
          </span>
        )}
      </div>
      {budget && state !== 'loading' && state !== 'idle' && (
        <div className="flex items-start gap-2 border-t border-slate-200 pt-2" data-testid="ad-daily-estimate">
          <TrendingUp className="mt-0.5 h-4 w-4 flex-shrink-0 text-emerald-700" />
          {daily ? (
            <div className="text-slate-700">
              <p>
                Estimated daily results for <strong>{formatAdMoney(daily.daily_budget, currency)}/day</strong>
                {campaignDays ? <> (your total budget over {campaignDays} {campaignDays === 1 ? 'day' : 'days'})</> : null}:
              </p>
              <p className="mt-0.5">
                Reach <strong className="text-slate-900">{range(daily.daily_reach)}</strong> people ·{' '}
                <strong className="text-slate-900">{range(daily.daily_results)}</strong> {daily.result_label}
              </p>
              {campaignDays && campaignDays > 1 && (
                <p className="mt-0.5" data-testid="ad-campaign-estimate">
                  Whole campaign: about <strong className="text-slate-900">{range(daily.daily_results * campaignDays)}</strong> {daily.result_label}
                </p>
              )}
              <p className="mt-0.5 text-xs text-slate-500">
                Meta&apos;s estimate from past ads like this. Real results depend on your ad, offer and competition.
              </p>
            </div>
          ) : (
            <p className="text-slate-500">Meta did not give a daily estimate for this budget and objective. It appears once Meta can estimate this audience.</p>
          )}
        </div>
      )}
    </div>
  );
}
