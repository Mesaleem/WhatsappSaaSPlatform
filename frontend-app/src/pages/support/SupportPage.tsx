import { useCallback, useEffect, useState } from 'react';
import { ChevronRight, Inbox, Loader2, MessageSquarePlus, X } from 'lucide-react';
import ComplaintForm from '../../components/support/ComplaintForm';
import TicketThread, { StatusBadge, formatWhen } from '../../components/support/TicketThread';
import supportService from '../../services/supportService';
import type { SupportTicket, SupportTicketListItem } from '../../types/support';
import { describeApiError } from '../../utils/apiError';

/**
 * Help & Support (owner request 2026-10-18): a signed-in user raises a complaint, sees every
 * complaint of their account with its status, reads the support team's replies and answers back.
 * The same complaints can be tracked on the website by complaint ID + email.
 */
export default function SupportPage() {
  const [tickets, setTickets] = useState<SupportTicketListItem[] | null>(null);
  const [selected, setSelected] = useState<SupportTicket | null>(null);
  const [raising, setRaising] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [loadingCode, setLoadingCode] = useState<string | null>(null);

  const load = useCallback(
    () =>
      supportService
        .mine()
        .then(setTickets)
        .catch((e: unknown) => setError(describeApiError(e, 'Could not load your complaints.').message)),
    [],
  );

  useEffect(() => {
    void load();
  }, [load]);

  const open = (code: string) => {
    setRaising(false);
    setLoadingCode(code);
    supportService
      .show(code)
      .then(setSelected)
      .catch((e: unknown) => setError(describeApiError(e, 'Could not open the complaint.').message))
      .finally(() => setLoadingCode(null));
  };

  return (
    <div className="p-6">
      <div className="w-full space-y-6">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h1 className="text-xl font-semibold text-slate-900">Help &amp; Support</h1>
            <p className="mt-1 text-sm text-slate-500">Raise a complaint and follow our replies. We also email you every update.</p>
          </div>
          <button
            type="button"
            onClick={() => {
              setRaising(true);
              setSelected(null);
              setNotice(null);
            }}
            className="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700"
          >
            <MessageSquarePlus className="h-4 w-4" /> Raise a complaint
          </button>
        </div>

        {error && <p className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{error}</p>}
        {notice && <p className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{notice}</p>}

        <div className="grid gap-6 lg:grid-cols-[minmax(0,380px)_minmax(0,1fr)]">
          <section className="rounded-2xl border border-slate-200 bg-white shadow-sm" aria-label="Your complaints">
            <h2 className="border-b border-slate-100 px-4 py-3 text-sm font-semibold text-slate-900">Your complaints</h2>
            {tickets === null ? (
              <p className="flex items-center gap-2 px-4 py-6 text-sm text-slate-500">
                <Loader2 className="h-4 w-4 animate-spin" /> Loading…
              </p>
            ) : tickets.length === 0 ? (
              <div className="px-4 py-10 text-center">
                <Inbox className="mx-auto h-8 w-8 text-slate-300" />
                <p className="mt-2 text-sm text-slate-500">No complaints yet. If something is not working, tell us.</p>
              </div>
            ) : (
              <ul className="divide-y divide-slate-100">
                {tickets.map((t) => (
                  <li key={t.code}>
                    <button
                      type="button"
                      onClick={() => open(t.code)}
                      className={`flex w-full items-center gap-3 px-4 py-3 text-left transition hover:bg-slate-50 ${selected?.code === t.code ? 'bg-emerald-50/60' : ''}`}
                    >
                      <div className="min-w-0 flex-1">
                        <p className="truncate text-sm font-medium text-slate-900">{t.subject}</p>
                        <p className="mt-0.5 text-xs text-slate-500">
                          <span className="font-mono">{t.code}</span> · {formatWhen(t.updated_at)}
                        </p>
                      </div>
                      <StatusBadge status={t.status} />
                      {loadingCode === t.code ? <Loader2 className="h-4 w-4 animate-spin text-slate-400" /> : <ChevronRight className="h-4 w-4 text-slate-300" />}
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </section>

          <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            {raising ? (
              <>
                <div className="mb-4 flex items-center justify-between">
                  <h2 className="text-base font-semibold text-slate-900">Raise a complaint</h2>
                  <button type="button" onClick={() => setRaising(false)} aria-label="Close" className="rounded-lg p-1 text-slate-400 hover:bg-slate-100">
                    <X className="h-4 w-4" />
                  </button>
                </div>
                <ComplaintForm
                  askContact={false}
                  onCancel={() => setRaising(false)}
                  onSubmit={(payload) =>
                    supportService.raise(payload).then((res) => {
                      setNotice(res.message);
                      setRaising(false);
                      setSelected(res.data);
                      void load();
                    })
                  }
                />
              </>
            ) : selected ? (
              <div className="space-y-4">
                <div className="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 pb-4">
                  <div className="min-w-0">
                    <p className="font-mono text-xs font-semibold text-slate-500">
                      {selected.code} · {selected.category_label}
                    </p>
                    <h2 className="mt-1 text-lg font-semibold text-slate-900">{selected.subject}</h2>
                  </div>
                  <StatusBadge status={selected.status} />
                </div>
                <TicketThread
                  description={selected.description}
                  createdAt={selected.created_at}
                  customerName={selected.name}
                  replies={selected.replies}
                  status={selected.status}
                  onReply={(body) =>
                    supportService.reply(selected.code, body).then((t) => {
                      setSelected(t);
                      void load();
                    })
                  }
                />
              </div>
            ) : (
              <div className="py-16 text-center">
                <MessageSquarePlus className="mx-auto h-9 w-9 text-slate-300" />
                <p className="mt-3 text-sm text-slate-500">Open a complaint to see the conversation, or raise a new one.</p>
              </div>
            )}
          </section>
        </div>
      </div>
    </div>
  );
}
