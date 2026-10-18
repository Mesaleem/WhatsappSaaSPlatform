import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { Building2, Globe, Inbox, Loader2, Mail, Phone, Search, X } from 'lucide-react';
import TicketThread, { StatusBadge, formatWhen } from '../../components/support/TicketThread';
import supportService from '../../services/supportService';
import { STATUS_LABELS, type AdminSupportTicket, type SupportCounts, type SupportStatus } from '../../types/support';
import { describeApiError } from '../../utils/apiError';

type Filter = SupportStatus | 'pending' | 'all';

const FILTERS: { key: Filter; label: string }[] = [
  { key: 'pending', label: 'Needs attention' },
  { key: 'open', label: 'Waiting for support' },
  { key: 'in_progress', label: 'In progress' },
  { key: 'resolved', label: 'Resolved' },
  { key: 'closed', label: 'Closed' },
  { key: 'all', label: 'All' },
];

/**
 * Super Admin — Support Tickets (owner request 2026-10-18): every complaint from the website
 * chatbot and Help & Support. Waiting ones first; open one to read it, reply (the customer is
 * emailed) and set its status.
 */
export default function SupportTicketsPage() {
  const [filter, setFilter] = useState<Filter>('pending');
  const [query, setQuery] = useState('');
  const [search, setSearch] = useState('');
  const [rows, setRows] = useState<AdminSupportTicket[] | null>(null);
  const [counts, setCounts] = useState<SupportCounts | null>(null);
  const [selected, setSelected] = useState<AdminSupportTicket | null>(null);
  const [replyStatus, setReplyStatus] = useState<SupportStatus | ''>('');
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const load = useCallback(
    () =>
      supportService
        .adminList(filter, search)
        .then((res) => {
          setRows(res.data);
          setCounts(res.counts);
        })
        .catch((e: unknown) => setError(describeApiError(e, 'Could not load support tickets.').message)),
    [filter, search],
  );

  useEffect(() => {
    setRows(null);
    void load();
  }, [load]);

  const open = (id: number) => {
    setNotice(null);
    setReplyStatus('');
    supportService
      .adminShow(id)
      .then(setSelected)
      .catch((e: unknown) => setError(describeApiError(e, 'Could not open the ticket.').message));
  };

  const setStatus = (status: SupportStatus) => {
    if (!selected) return;
    setBusy(true);
    supportService
      .adminSetStatus(selected.id, status)
      .then((res) => {
        setSelected(res.data);
        setNotice(`Marked as ${STATUS_LABELS[status].toLowerCase()}.${status === 'resolved' || status === 'closed' ? ' The customer has been emailed.' : ''}`);
        void load();
      })
      .catch((e: unknown) => setError(describeApiError(e, 'Could not change the status.').message))
      .finally(() => setBusy(false));
  };

  const submitSearch = (e: FormEvent) => {
    e.preventDefault();
    setSearch(query.trim());
  };

  return (
    <div className="p-6">
      <div className="w-full space-y-6">
        <div>
          <h1 className="text-xl font-semibold text-slate-900">Support Tickets</h1>
          <p className="mt-1 text-sm text-slate-500">Complaints from the website assistant and from clients' Help &amp; Support. Every reply is emailed to the customer.</p>
        </div>

        <div className="flex flex-wrap items-center justify-between gap-3">
          <div className="flex flex-wrap gap-1.5" role="tablist" aria-label="Status">
            {FILTERS.map((f) => {
              const n = counts ? (f.key === 'all' ? Object.entries(counts).filter(([k]) => k !== 'pending').reduce((s, [, v]) => s + v, 0) : counts[f.key]) : null;
              const on = filter === f.key;
              return (
                <button
                  key={f.key}
                  type="button"
                  role="tab"
                  aria-selected={on}
                  onClick={() => {
                    setFilter(f.key);
                    setSelected(null);
                  }}
                  className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-semibold transition ${on ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-emerald-300'}`}
                >
                  {f.label}
                  {n !== null && (
                    <span className={`rounded-full px-1.5 text-[11px] ${on ? 'bg-white/20' : f.key === 'pending' && n > 0 ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-600'}`}>{n}</span>
                  )}
                </button>
              );
            })}
          </div>
          <form onSubmit={submitSearch} className="relative w-full sm:w-72">
            <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
            <input
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              placeholder="Search ID, name, email, subject"
              aria-label="Search tickets"
              className="w-full rounded-lg border border-slate-300 bg-white py-2 pl-9 pr-3 text-sm outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100"
            />
          </form>
        </div>

        {error && <p className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{error}</p>}

        <div className="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
          <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-label="Tickets">
            {rows === null ? (
              <p className="flex items-center gap-2 px-4 py-6 text-sm text-slate-500">
                <Loader2 className="h-4 w-4 animate-spin" /> Loading…
              </p>
            ) : rows.length === 0 ? (
              <div className="px-4 py-12 text-center">
                <Inbox className="mx-auto h-8 w-8 text-slate-300" />
                <p className="mt-2 text-sm text-slate-500">{filter === 'pending' ? 'Nothing is waiting. 🎉' : 'No tickets here.'}</p>
              </div>
            ) : (
              <ul className="divide-y divide-slate-100">
                {rows.map((t) => (
                  <li key={t.id}>
                    <button
                      type="button"
                      onClick={() => open(t.id)}
                      className={`flex w-full items-start gap-3 px-4 py-3 text-left transition hover:bg-slate-50 ${selected?.id === t.id ? 'bg-emerald-50/60' : ''}`}
                    >
                      {t.status === 'open' && <span className="mt-1.5 h-2 w-2 flex-shrink-0 rounded-full bg-amber-500" aria-label="Waiting for support" />}
                      <div className="min-w-0 flex-1">
                        <p className="truncate text-sm font-medium text-slate-900">{t.subject}</p>
                        <p className="mt-0.5 truncate text-xs text-slate-500">
                          <span className="font-mono">{t.code}</span> · {t.name} · {t.account?.company_name ?? 'Website visitor'} · {formatWhen(t.updated_at)}
                        </p>
                      </div>
                      <StatusBadge status={t.status} />
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </section>

          <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            {selected ? (
              <div className="space-y-4">
                <div className="flex items-start justify-between gap-3">
                  <div className="min-w-0">
                    <p className="font-mono text-xs font-semibold text-slate-500">
                      {selected.code} · {selected.category_label} · {selected.source === 'website_chat' ? 'Website' : 'Dashboard'}
                    </p>
                    <h2 className="mt-1 text-lg font-semibold text-slate-900">{selected.subject}</h2>
                  </div>
                  <button type="button" onClick={() => setSelected(null)} aria-label="Close" className="rounded-lg p-1 text-slate-400 hover:bg-slate-100">
                    <X className="h-4 w-4" />
                  </button>
                </div>

                <div className="grid gap-2 rounded-xl bg-slate-50 p-3 text-sm text-slate-700 sm:grid-cols-2">
                  <p className="flex items-center gap-2 truncate"><Mail className="h-4 w-4 flex-shrink-0 text-slate-400" /> <a href={`mailto:${selected.email}`} className="truncate text-emerald-700 hover:underline">{selected.email}</a></p>
                  <p className="flex items-center gap-2"><Phone className="h-4 w-4 text-slate-400" /> {selected.phone ?? '—'}</p>
                  <p className="flex items-center gap-2 truncate">
                    {selected.account ? <Building2 className="h-4 w-4 text-slate-400" /> : <Globe className="h-4 w-4 text-slate-400" />}
                    {selected.account?.company_name ?? 'Website visitor (no account)'}
                  </p>
                  <p className="flex items-center gap-2"><StatusBadge status={selected.status} /></p>
                </div>

                {notice && <p className="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{notice}</p>}

                <TicketThread
                  viewer="support"
                  description={selected.description ?? ''}
                  createdAt={selected.created_at}
                  customerName={selected.name}
                  replies={selected.replies ?? []}
                  status={selected.status === 'closed' ? 'in_progress' : selected.status}
                  onReply={(body) =>
                    supportService.adminReply(selected.id, body, replyStatus || undefined).then((res) => {
                      setSelected(res.data);
                      setNotice(res.message);
                      setReplyStatus('');
                      void load();
                    })
                  }
                  replyExtra={
                    <label className="flex items-center gap-2 text-xs text-slate-600">
                      and mark as
                      <select
                        value={replyStatus}
                        onChange={(e) => setReplyStatus(e.target.value as SupportStatus | '')}
                        className="rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-xs outline-none focus:border-emerald-500"
                      >
                        <option value="">{selected.status === 'open' ? 'In progress' : 'No change'}</option>
                        <option value="in_progress">In progress</option>
                        <option value="resolved">Resolved</option>
                        <option value="closed">Closed</option>
                      </select>
                    </label>
                  }
                />

                <div className="flex flex-wrap gap-2 border-t border-slate-100 pt-4">
                  {(['in_progress', 'resolved', 'closed', 'open'] as SupportStatus[])
                    .filter((s) => s !== selected.status)
                    .map((s) => (
                      <button
                        key={s}
                        type="button"
                        disabled={busy}
                        onClick={() => setStatus(s)}
                        className="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50"
                      >
                        {s === 'open' ? 'Reopen' : `Mark ${STATUS_LABELS[s].toLowerCase()}`}
                      </button>
                    ))}
                </div>
              </div>
            ) : (
              <div className="py-16 text-center">
                <Inbox className="mx-auto h-9 w-9 text-slate-300" />
                <p className="mt-3 text-sm text-slate-500">Open a ticket to read it and reply.</p>
              </div>
            )}
          </section>
        </div>
      </div>
    </div>
  );
}
