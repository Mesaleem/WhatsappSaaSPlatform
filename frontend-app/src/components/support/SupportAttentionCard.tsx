import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight, Headset } from 'lucide-react';
import supportService from '../../services/supportService';
import type { AdminSupportTicket, SupportCounts } from '../../types/support';
import { formatWhen } from './TicketThread';

/**
 * Super Admin dashboard (owner request 2026-10-18): complaints waiting for a reply, at the very
 * top and hard to miss. Shows nothing when no complaint is open.
 */
export default function SupportAttentionCard() {
  const [counts, setCounts] = useState<SupportCounts | null>(null);
  const [waiting, setWaiting] = useState<AdminSupportTicket[]>([]);

  useEffect(() => {
    supportService
      .adminSummary()
      .then((res) => {
        setCounts(res.counts);
        setWaiting(res.waiting);
      })
      .catch(() => undefined);
  }, []);

  if (!counts || counts.open === 0) return null;

  return (
    <section
      className="relative overflow-hidden rounded-2xl border border-amber-300 bg-gradient-to-r from-amber-50 via-white to-white p-5 shadow-sm ring-4 ring-amber-100"
      data-testid="support-attention"
      aria-label="Complaints waiting for a reply"
    >
      <div className="flex flex-wrap items-start justify-between gap-4">
        <div className="flex items-start gap-3">
          <span className="relative flex h-11 w-11 flex-shrink-0 items-center justify-center rounded-xl bg-amber-500 text-white shadow">
            <Headset className="h-5 w-5" />
            <span className="absolute -right-1 -top-1 flex h-3.5 w-3.5">
              <span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-red-400 opacity-75" />
              <span className="relative inline-flex h-3.5 w-3.5 rounded-full border-2 border-white bg-red-500" />
            </span>
          </span>
          <div>
            <h3 className="font-display text-base font-bold text-slate-900">
              {counts.open} complaint{counts.open === 1 ? '' : 's'} waiting for a reply
            </h3>
            <p className="text-sm text-slate-600">
              {counts.in_progress > 0 ? `${counts.in_progress} more in progress. ` : ''}Customers were told the support team will reply soon.
            </p>
          </div>
        </div>
        <Link to="/admin/support" className="inline-flex items-center gap-2 rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-amber-600">
          Open support tickets <ArrowRight className="h-4 w-4" />
        </Link>
      </div>
      {waiting.length > 0 && (
        <ul className="mt-4 divide-y divide-amber-100 rounded-xl border border-amber-100 bg-white">
          {waiting.slice(0, 3).map((t) => (
            <li key={t.id} className="flex items-center justify-between gap-3 px-3 py-2 text-sm">
              <span className="min-w-0 truncate">
                <span className="font-mono text-xs text-slate-500">{t.code}</span> <span className="font-medium text-slate-900">{t.subject}</span>{' '}
                <span className="text-slate-500">· {t.account?.company_name ?? t.name}</span>
              </span>
              <span className="flex-shrink-0 text-xs text-slate-500">{formatWhen(t.updated_at)}</span>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}
