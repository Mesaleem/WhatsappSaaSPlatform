import { useEffect, useState, type FormEvent } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { CheckCircle2, Clock, Loader2, MessageSquarePlus, Search } from 'lucide-react';
import ComplaintForm from '../../components/support/ComplaintForm';
import TicketThread, { StatusBadge, formatWhen } from '../../components/support/TicketThread';
import { useAuth } from '../../core/context/AuthContext';
import supportService from '../../services/supportService';
import type { SupportTicket } from '../../types/support';
import { describeApiError } from '../../utils/apiError';
import { Container, PageHero } from '../ui';

/**
 * Support & complaints on the website (owner request 2026-10-18): check a complaint by its ID and
 * the email it was raised with -- status, the support team's replies, reply back -- or raise a
 * new one. A signed-in customer also has Help & Support in the dashboard.
 */
export default function SupportTrackPage() {
  const [params] = useSearchParams();
  const { isAuthenticated, user } = useAuth();
  const [tab, setTab] = useState<'track' | 'raise'>(params.get('new') ? 'raise' : 'track');
  const [code, setCode] = useState(params.get('code') ?? '');
  const [email, setEmail] = useState(user?.email ?? '');
  const [ticket, setTicket] = useState<SupportTicket | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [raised, setRaised] = useState<{ code: string; email: string } | null>(null);

  useEffect(() => {
    if (user?.email && !email) setEmail(user.email);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [user?.email]);

  const find = (e?: FormEvent) => {
    e?.preventDefault();
    setBusy(true);
    setError(null);
    supportService
      .track(code, email)
      .then(setTicket)
      .catch((err: unknown) => {
        setTicket(null);
        setError(describeApiError(err, 'Could not find that complaint.').message);
      })
      .finally(() => setBusy(false));
  };

  const input = 'w-full rounded-xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm outline-none placeholder:text-slate-400 focus:border-emerald-500 focus:ring-4 focus:ring-emerald-100';
  const tabClass = (on: boolean) =>
    `inline-flex flex-1 items-center justify-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold transition ${on ? 'bg-white text-emerald-700 shadow-sm' : 'text-slate-600 hover:text-slate-900'}`;

  return (
    <>
      <PageHero title="Support & complaints" subtitle="Check the status of a complaint and our replies, or tell us about a new problem." />
      <section className="pb-20">
        <Container className="max-w-3xl">
          <div className="mx-auto mb-6 flex max-w-md rounded-xl bg-slate-100 p-1" role="tablist">
            <button type="button" role="tab" aria-selected={tab === 'track'} onClick={() => setTab('track')} className={tabClass(tab === 'track')}>
              <Search className="h-4 w-4" /> Track a complaint
            </button>
            <button type="button" role="tab" aria-selected={tab === 'raise'} onClick={() => setTab('raise')} className={tabClass(tab === 'raise')}>
              <MessageSquarePlus className="h-4 w-4" /> Raise a complaint
            </button>
          </div>

          <div className="rounded-3xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
            {tab === 'track' ? (
              <>
                <form onSubmit={find} className="grid gap-3 sm:grid-cols-[1fr_1fr_auto]" aria-label="Track a complaint">
                  <input className={`${input} font-mono uppercase`} value={code} onChange={(e) => setCode(e.target.value)} placeholder="Complaint ID, e.g. WH-7K3M9Q" aria-label="Complaint ID" required />
                  <input className={input} type="email" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="Email you used" aria-label="Email" required />
                  <button type="submit" disabled={busy || !code.trim() || !email.trim()} className="inline-flex items-center justify-center gap-2 rounded-xl bg-emerald-600 px-5 py-3 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700 disabled:opacity-50">
                    {busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <Search className="h-4 w-4" />} Check
                  </button>
                </form>
                {error && <p className="mt-4 rounded-xl bg-red-50 px-4 py-3 text-sm text-red-700" role="alert">{error}</p>}

                {ticket ? (
                  <div className="mt-8 space-y-5">
                    <div className="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 pb-4">
                      <div className="min-w-0">
                        <p className="font-mono text-xs font-semibold text-slate-500">{ticket.code} · {ticket.category_label}</p>
                        <h2 className="mt-1 font-display text-xl font-bold text-slate-900">{ticket.subject}</h2>
                        <p className="mt-1 flex items-center gap-1.5 text-xs text-slate-500">
                          <Clock className="h-3.5 w-3.5" /> Raised {formatWhen(ticket.created_at)} · last update {formatWhen(ticket.updated_at)}
                        </p>
                      </div>
                      <StatusBadge status={ticket.status} />
                    </div>
                    <TicketThread
                      description={ticket.description}
                      createdAt={ticket.created_at}
                      customerName={ticket.name}
                      replies={ticket.replies}
                      status={ticket.status}
                      onReply={(body) => supportService.replyPublic(ticket.code, email, body).then(setTicket)}
                    />
                  </div>
                ) : (
                  !error && (
                    <p className="mt-6 text-center text-sm text-slate-500">
                      Your complaint ID was emailed to you when you raised it.
                      {isAuthenticated && (
                        <>
                          {' '}Signed in? See all your complaints on{' '}
                          <Link to="/support" className="font-semibold text-emerald-700 hover:underline">Help &amp; Support</Link>.
                        </>
                      )}
                    </p>
                  )
                )}
              </>
            ) : raised ? (
              <div className="py-6 text-center">
                <CheckCircle2 className="mx-auto h-12 w-12 text-emerald-600" />
                <h2 className="mt-3 font-display text-xl font-bold text-slate-900">Complaint registered</h2>
                <p className="mt-2 text-sm text-slate-600">Your complaint ID is</p>
                <p className="mt-1 font-mono text-2xl font-bold tracking-wider text-slate-900">{raised.code}</p>
                <p className="mt-2 text-sm text-slate-600">We emailed it to {raised.email}. Our support team will reply soon.</p>
                <button
                  type="button"
                  onClick={() => {
                    setCode(raised.code);
                    setEmail(raised.email);
                    setTab('track');
                    supportService.track(raised.code, raised.email).then(setTicket).catch(() => undefined);
                  }}
                  className="mt-5 inline-flex items-center gap-2 rounded-xl bg-emerald-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700"
                >
                  <Search className="h-4 w-4" /> Track it
                </button>
              </div>
            ) : (
              <ComplaintForm
                askContact
                defaults={isAuthenticated ? { name: user?.name, email: user?.email } : undefined}
                onSubmit={(payload) => supportService.raisePublic(payload).then((res) => setRaised({ code: res.data.code, email: payload.email ?? '' }))}
              />
            )}
          </div>
        </Container>
      </section>
    </>
  );
}
