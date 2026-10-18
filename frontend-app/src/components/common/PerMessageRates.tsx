import { Info } from 'lucide-react';

export interface MessageRates {
  marketing: number;
  utility: number;
  authentication: number;
  service: number;
}

const ROWS: { key: keyof MessageRates; label: string; hint?: string }[] = [
  { key: 'marketing', label: 'Marketing' },
  { key: 'utility', label: 'Utility' },
  { key: 'authentication', label: 'Authentication' },
  { key: 'service', label: 'Service', hint: 'Replies to a customer within 24 hours of their message: inbox, chatbot and journey replies.' },
];

const rupees = (n: number) => `₹${n.toLocaleString('en-IN', { maximumFractionDigits: 3 })}`;

/**
 * The "Per message rates" box of a wallet (Meta) plan (2026-10-17) -- one look on the website
 * and in the app: a row per message category and the free service messages a month.
 */
export default function PerMessageRates({ rates, freeServicePerMonth, testId, className = 'mt-6' }: {
  rates: MessageRates;
  freeServicePerMonth: number;
  testId?: string;
  className?: string;
}) {
  return (
    <div className={`${className} rounded-2xl border border-emerald-100 bg-emerald-50/60 p-4`} data-testid={testId}>
      <p className="flex items-center gap-1.5 text-xs font-bold uppercase tracking-wide text-emerald-700">
        Per message rates
        <span title="Paid per sent message from your prepaid wallet. Incoming messages are free.">
          <Info className="h-3.5 w-3.5 text-slate-400" aria-label="About per message rates" />
        </span>
      </p>
      <dl className="mt-3 space-y-1.5 text-sm">
        {ROWS.map((row) => (
          <div key={row.key} className="flex items-center justify-between gap-3">
            <dt className="flex items-center gap-1.5 text-slate-600">
              {row.label}
              {row.hint && (
                <span title={row.hint}>
                  <Info className="h-3.5 w-3.5 text-slate-400" aria-label={`About ${row.label} messages`} />
                </span>
              )}
            </dt>
            <dd className="font-semibold text-slate-900">{rupees(rates[row.key])}</dd>
          </div>
        ))}
      </dl>
      {freeServicePerMonth > 0 && (
        <p className="mt-3 border-t border-dashed border-emerald-200 pt-3 text-sm font-semibold text-emerald-700">
          First {freeServicePerMonth.toLocaleString('en-IN')} Service messages every month are FREE
        </p>
      )}
    </div>
  );
}
