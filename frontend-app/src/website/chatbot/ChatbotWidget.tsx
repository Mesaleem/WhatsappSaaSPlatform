import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight, Bot, CheckCircle2, Copy, Loader2, RotateCcw, Search, Send, Sparkles, X } from 'lucide-react';
import ComplaintForm from '../../components/support/ComplaintForm';
import TicketThread, { StatusBadge } from '../../components/support/TicketThread';
import { useAuth } from '../../core/context/AuthContext';
import supportService from '../../services/supportService';
import publicSiteService from '../../services/publicSiteService';
import type { PublicPlan } from '../../types/site';
import type { SupportTicket } from '../../types/support';
import { describeApiError } from '../../utils/apiError';
import { useSiteContent } from '../SiteContentContext';
import { cachedPlans, loadPlans } from '../siteData';
import { formatRupees, periodLabel } from '../../components/plans/PlanCard';
import { createBrain, planHighlights, NEED_LABELS, suggestionAnswer, type BotAnswer, type BotFlow, type Need } from './assistantBrain';

/**
 * The website assistant (owner request 2026-10-18): a chat bubble on every website page that
 * answers questions about the product, its features and plans (from the live site content, see
 * assistantBrain), suggests a plan from what the visitor needs, links to buy, and raises and
 * tracks complaints (Super Admin is emailed; the visitor gets a complaint ID).
 */

type NewMessage = { from: 'user'; text: string } | { from: 'bot'; answer: BotAnswer } | { from: 'bot'; flow: BotFlow };
type Message = NewMessage & { id: number };

const SEEN_KEY = 'waphub_assistant_seen';

function readSeen(): boolean {
  try {
    return sessionStorage.getItem(SEEN_KEY) === '1';
  } catch {
    return false;
  }
}

function markSeen() {
  try {
    sessionStorage.setItem(SEEN_KEY, '1');
  } catch {
    // Storage blocked: the teaser may show again, nothing else changes.
  }
}

export default function ChatbotWidget() {
  const { content } = useSiteContent();
  const { isAuthenticated } = useAuth();
  const [plans, setPlans] = useState<PublicPlan[]>(() => cachedPlans()?.data ?? []);
  const [open, setOpen] = useState(false);
  const [teaser, setTeaser] = useState(false);
  const [messages, setMessages] = useState<Message[]>([]);
  const [typing, setTyping] = useState(false);
  const [input, setInput] = useState('');
  const nextId = useRef(1);
  const scrollRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLInputElement>(null);

  const brandName = content?.brand?.name || 'WapHub';
  const brain = useMemo(() => createBrain(content ?? null, plans, { signedIn: isAuthenticated }), [content, plans, isAuthenticated]);

  useEffect(() => {
    // Inside a promise, so even a loader that throws at once never breaks the page under the widget.
    Promise.resolve()
      .then(() => loadPlans())
      .then((p) => setPlans(p.data))
      .catch(() => undefined);
  }, []);

  // A gentle "Questions? Ask me" teaser once per visit.
  useEffect(() => {
    if (readSeen()) return;
    const t = window.setTimeout(() => setTeaser(true), 5000);
    return () => window.clearTimeout(t);
  }, []);

  useEffect(() => {
    if (open && messages.length === 0) push({ from: 'bot', answer: brain.greeting() });
    if (open) {
      setTeaser(false);
      markSeen();
      window.setTimeout(() => inputRef.current?.focus(), 50);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open]);

  useEffect(() => {
    scrollRef.current?.scrollTo?.({ top: scrollRef.current.scrollHeight, behavior: 'smooth' });
  }, [messages, typing]);

  useEffect(() => {
    if (!open) return;
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && setOpen(false);
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [open]);

  function push(m: NewMessage) {
    setMessages((list) => [...list, { ...m, id: nextId.current++ }]);
  }

  /** The bot "types" for a moment, then answers -- reads more naturally than an instant wall of text. */
  function reply(answer: BotAnswer) {
    setTyping(true);
    window.setTimeout(() => {
      setTyping(false);
      push({ from: 'bot', answer });
      if (answer.flow) push({ from: 'bot', flow: answer.flow });
    }, 450);
  }

  function ask(text: string) {
    const t = text.trim();
    if (!t) return;
    const answer = route(t);
    const history = recentTurns();
    push({ from: 'user', text: t });
    if (answer.unknown) askAi(t, history, answer);
    else reply(answer);
  }

  /** The last few turns as text, so the AI understands a follow-up ("and for 5 users?"). */
  function recentTurns(): { role: 'user' | 'assistant'; text: string }[] {
    return messages
      .flatMap((m): { role: 'user' | 'assistant'; text: string }[] =>
        m.from === 'user' ? [{ role: 'user', text: m.text }] : 'answer' in m ? [{ role: 'assistant', text: m.answer.text }] : [],
      )
      .slice(-6)
      .map((turn) => ({ ...turn, text: turn.text.slice(0, 800) }));
  }

  /** Something the built-in knowledge cannot answer: the AI answers from the website's facts, else the menu. */
  function askAi(question: string, history: { role: 'user' | 'assistant'; text: string }[], fallback: BotAnswer) {
    setTyping(true);
    publicSiteService
      .assistant(question, history)
      .then((ai) => {
        if (!ai) return fallback;
        const plan = ai.plan_key ? plans.find((p) => p.key === ai.plan_key) : undefined;
        const flow: BotFlow | undefined = ai.action === 'none' ? undefined : ai.action;
        const answer: BotAnswer = {
          text: ai.answer,
          plan,
          flow,
          links: plan ? [brain.buyLink(plan), { label: 'Compare plans', to: '/pricing' }] : undefined,
          chips: flow ? undefined : ['Plans & pricing', 'Suggest a plan for me', 'Raise a complaint'],
        };
        return answer;
      })
      .catch(() => fallback)
      .then((answer) => {
        setTyping(false);
        push({ from: 'bot', answer });
        if (answer.flow) push({ from: 'bot', flow: answer.flow });
      });
  }

  function route(text: string): BotAnswer {
    switch (text) {
      case 'What is WapHub?':
        return brain.about();
      case 'Features':
        return brain.features();
      case 'Plans & pricing':
        return brain.pricing();
      case 'Suggest a plan for me':
        return { text: 'Happy to help you choose. Pick everything you need and how many people will log in:', flow: 'suggest' };
      case 'How do I buy?':
        return brain.howToBuy();
      case 'Raise a complaint':
        return { text: 'Tell me what happened. Our support team gets it right away and you will get a complaint ID to track it.', flow: 'raise' };
      case 'Track my complaint':
        return { text: 'Enter your complaint ID (it looks like WH-7K3M9Q) and the email you used:', flow: 'track' };
      case 'Talk to sales':
        return brain.contact();
      case 'What can it not do?':
        return brain.limits();
      default:
        return brain.answer(text);
    }
  }

  const submit = (e: FormEvent) => {
    e.preventDefault();
    ask(input);
    setInput('');
  };

  const restart = () => {
    setMessages([]);
    push({ from: 'bot', answer: brain.greeting() });
  };

  const lastBotAnswerId = [...messages].reverse().find((m) => m.from === 'bot' && 'answer' in m)?.id;

  return (
    <>
      {/* Teaser bubble */}
      {teaser && !open && (
        <div className="fixed bottom-24 right-4 z-50 max-w-[260px] rounded-2xl rounded-br-sm border border-slate-200 bg-white p-3.5 pr-8 text-sm text-slate-700 shadow-xl sm:right-6">
          <button type="button" aria-label="Dismiss" onClick={() => { setTeaser(false); markSeen(); }} className="absolute right-2 top-2 rounded p-0.5 text-slate-400 hover:text-slate-600">
            <X className="h-3.5 w-3.5" />
          </button>
          <button type="button" onClick={() => setOpen(true)} className="text-left">
            <span className="font-semibold text-slate-900">Hi 👋 Questions about {brandName}?</span>
            <span className="mt-0.5 block text-slate-500">Ask me about features, plans or support.</span>
          </button>
        </div>
      )}

      {/* Launcher */}
      <button
        type="button"
        onClick={() => setOpen((o) => !o)}
        aria-label={open ? 'Close the assistant' : `Chat with the ${brandName} assistant`}
        aria-expanded={open}
        className="group fixed bottom-4 right-4 z-50 flex h-14 w-14 items-center justify-center rounded-full bg-gradient-to-br from-emerald-500 to-teal-600 text-white shadow-lg shadow-emerald-600/30 outline-none transition hover:scale-105 focus-visible:ring-4 focus-visible:ring-emerald-200 sm:bottom-6 sm:right-6"
      >
        {open ? <X className="h-6 w-6" /> : <Bot className="h-7 w-7" />}
        {!open && <span className="absolute right-0.5 top-0.5 h-3.5 w-3.5 rounded-full border-2 border-white bg-amber-400" aria-hidden="true" />}
      </button>

      {/* Panel */}
      {open && (
        <section
          role="dialog"
          aria-label={`${brandName} assistant`}
          className="fixed inset-x-2 bottom-20 top-16 z-50 flex flex-col overflow-hidden rounded-2xl border border-slate-200 bg-slate-50 shadow-2xl sm:inset-x-auto sm:bottom-24 sm:right-6 sm:top-auto sm:h-[min(640px,calc(100vh-8rem))] sm:w-[400px]"
        >
          <header className="flex items-center gap-3 bg-gradient-to-r from-emerald-600 to-teal-600 px-4 py-3.5 text-white">
            <span className="flex h-10 w-10 items-center justify-center rounded-full bg-white/95 text-emerald-600 shadow-sm">
              <Bot className="h-6 w-6" />
            </span>
            <div className="min-w-0 flex-1">
              <p className="truncate font-display text-base font-bold leading-tight">{brandName} Assistant</p>
              <p className="flex items-center gap-1.5 text-xs text-emerald-50">
                <span className="h-2 w-2 rounded-full bg-lime-300" aria-hidden="true" /> Online · replies instantly
              </p>
            </div>
            <button type="button" onClick={restart} aria-label="Start over" title="Start over" className="rounded-lg p-1.5 text-emerald-50 hover:bg-white/15">
              <RotateCcw className="h-4 w-4" />
            </button>
            <button type="button" onClick={() => setOpen(false)} aria-label="Close" className="rounded-lg p-1.5 text-emerald-50 hover:bg-white/15">
              <X className="h-5 w-5" />
            </button>
          </header>

          <div ref={scrollRef} className="flex-1 space-y-3 overflow-y-auto px-3.5 py-4" aria-live="polite">
            {messages.map((m) =>
              m.from === 'user' ? (
                <div key={m.id} className="flex justify-end">
                  <p className="max-w-[85%] whitespace-pre-wrap break-words rounded-2xl rounded-br-sm bg-emerald-600 px-3.5 py-2 text-sm text-white shadow-sm">{m.text}</p>
                </div>
              ) : 'answer' in m ? (
                <BotBubble key={m.id} answer={m.answer} showChips={m.id === lastBotAnswerId && !typing} onChip={ask} onLink={() => setOpen(false)} />
              ) : (
                <FlowCard
                  key={m.id}
                  flow={m.flow}
                  plans={plans}
                  brainBuyLink={brain.buyLink}
                  onAnswer={(a) => reply(a)}
                  onLink={() => setOpen(false)}
                />
              ),
            )}
            {typing && (
              <div className="flex items-center gap-2">
                <Avatar />
                <span className="flex gap-1 rounded-2xl rounded-tl-sm border border-slate-200 bg-white px-3.5 py-3" aria-label="Typing">
                  {[0, 1, 2].map((i) => (
                    <span key={i} className="h-1.5 w-1.5 animate-bounce rounded-full bg-slate-400" style={{ animationDelay: `${i * 0.15}s` }} />
                  ))}
                </span>
              </div>
            )}
          </div>

          <form onSubmit={submit} className="flex items-center gap-2 border-t border-slate-200 bg-white px-3 py-2.5">
            <input
              ref={inputRef}
              value={input}
              onChange={(e) => setInput(e.target.value)}
              placeholder="Ask anything… e.g. which plan has a CRM?"
              aria-label="Your question"
              maxLength={500}
              className="min-w-0 flex-1 rounded-full border border-slate-200 bg-slate-50 px-4 py-2.5 text-sm text-slate-900 outline-none placeholder:text-slate-400 focus:border-emerald-500 focus:bg-white focus:ring-2 focus:ring-emerald-100"
            />
            <button type="submit" disabled={!input.trim()} aria-label="Send" className="flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-full bg-emerald-600 text-white transition hover:bg-emerald-700 disabled:opacity-40">
              <Send className="h-4 w-4" />
            </button>
          </form>
          <p className="bg-white pb-2 text-center text-[11px] text-slate-400">
            Have a complaint ID?{' '}
            <Link to="/support/track" onClick={() => setOpen(false)} className="font-medium text-emerald-700 hover:underline">
              Track it here
            </Link>
          </p>
        </section>
      )}
    </>
  );
}

function Avatar() {
  return (
    <span className="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-emerald-500 to-teal-600 text-white shadow-sm" aria-hidden="true">
      <Bot className="h-4 w-4" />
    </span>
  );
}

function BotBubble({ answer, showChips, onChip, onLink }: { answer: BotAnswer; showChips: boolean; onChip: (t: string) => void; onLink: () => void }) {
  const wide = (answer.plans?.length ?? 0) > 0;
  return (
    <div className="space-y-2">
      <div className="flex items-start gap-2">
        <Avatar />
        <div className={`${wide ? 'w-full' : 'max-w-[88%]'} space-y-2 rounded-2xl rounded-tl-sm border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-800 shadow-sm`}>
          <p className="whitespace-pre-wrap">{answer.text}</p>
          {wide && (
            <div className="space-y-2" aria-label="Plans">
              {answer.plans!.map((p) => (
                <button
                  key={p.key}
                  type="button"
                  onClick={() => onChip(`Tell me about ${p.label}`)}
                  className="group block w-full rounded-xl border border-slate-200 bg-slate-50/60 px-3 py-2.5 text-left transition hover:border-emerald-300 hover:bg-emerald-50/60"
                >
                  <span className="flex items-baseline justify-between gap-2">
                    <span className="font-display text-sm font-bold text-slate-900">{p.label}</span>
                    <span className="flex-shrink-0 text-sm">
                      <span className="font-bold text-slate-900">{formatRupees(p.total_amount)}</span>
                      <span className="text-xs text-slate-500"> / {periodLabel(p.duration_days)}</span>
                    </span>
                  </span>
                  <span className="mt-1.5 flex flex-wrap gap-1">
                    {planHighlights(p).map((t) => (
                      <span key={t} className="rounded-full bg-white px-2 py-0.5 text-[11px] font-medium text-slate-600 ring-1 ring-slate-200">
                        {t}
                      </span>
                    ))}
                  </span>
                  <span className="mt-1.5 flex items-center gap-1 text-[11px] font-semibold text-emerald-700 opacity-80 group-hover:opacity-100">
                    View details <ArrowRight className="h-3 w-3" />
                  </span>
                </button>
              ))}
            </div>
          )}
          {answer.bullets && answer.bullets.length > 0 && (
            <ul className="space-y-1.5">
              {answer.bullets.map((b, i) => (
                <li key={i} className="flex gap-2 text-[13px] leading-snug text-slate-700">
                  {b.startsWith('✓ ') ? (
                    <>
                      <CheckCircle2 className="mt-0.5 h-3.5 w-3.5 flex-shrink-0 text-emerald-600" aria-hidden="true" />
                      <span>{b.slice(2)}</span>
                    </>
                  ) : (
                    <>
                      <span className="mt-1.5 h-1.5 w-1.5 flex-shrink-0 rounded-full bg-emerald-500" aria-hidden="true" />
                      <span>{b}</span>
                    </>
                  )}
                </li>
              ))}
            </ul>
          )}
          {answer.plan && (
            <div className="rounded-xl border border-emerald-200 bg-emerald-50/70 px-3 py-2.5">
              <p className="text-xs font-semibold uppercase tracking-wide text-emerald-700">Recommended plan</p>
              <p className="font-display text-base font-bold text-slate-900">{answer.plan.label}</p>
              <p className="text-sm text-slate-600">
                <span className="font-semibold text-slate-900">{formatRupees(answer.plan.total_amount)}</span> / {periodLabel(answer.plan.duration_days)}
              </p>
            </div>
          )}
          {answer.links && answer.links.length > 0 && (
            <div className="flex flex-wrap gap-2 pt-0.5">
              {answer.links.map((l, i) => (
                <Link
                  key={l.to + l.label}
                  to={l.to}
                  onClick={onLink}
                  className={
                    i === 0
                      ? 'inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700'
                      : 'inline-flex items-center gap-1 rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50'
                  }
                >
                  {l.label}
                  <ArrowRight className="h-3 w-3" />
                </Link>
              ))}
            </div>
          )}
        </div>
      </div>
      {showChips && answer.chips && answer.chips.length > 0 && (
        <div className="flex flex-wrap gap-1.5 pl-9" aria-label="Suggestions">
          {answer.chips.map((c) => (
            <button
              key={c}
              type="button"
              onClick={() => onChip(c)}
              className="rounded-full border border-emerald-200 bg-white px-3 py-1.5 text-xs font-medium text-emerald-800 shadow-sm transition hover:border-emerald-400 hover:bg-emerald-50"
            >
              {c}
            </button>
          ))}
        </div>
      )}
    </div>
  );
}

/** The guided pieces inside the chat: plan wizard, complaint form, complaint tracking. */
function FlowCard({
  flow,
  plans,
  brainBuyLink,
  onAnswer,
  onLink,
}: {
  flow: BotFlow;
  plans: PublicPlan[];
  brainBuyLink: (p: PublicPlan) => { label: string; to: string };
  onAnswer: (a: BotAnswer) => void;
  onLink: () => void;
}) {
  const card = 'ml-9 rounded-2xl border border-slate-200 bg-white p-3.5 shadow-sm';

  if (flow === 'suggest') return <PlanWizard className={card} plans={plans} buyLink={brainBuyLink} onAnswer={onAnswer} />;
  if (flow === 'raise') return <RaiseCard className={card} onLink={onLink} />;
  return <TrackCard className={card} />;
}

const NEEDS: Need[] = ['bulk', 'chatbot', 'crm', 'groups', 'official', 'social', 'ads', 'ai', 'api'];
const TEAM = [
  { label: 'Just me', users: 1 },
  { label: '2–3', users: 3 },
  { label: '4–5', users: 5 },
  { label: 'More', users: 6 },
];

function PlanWizard({ className, plans, buyLink, onAnswer }: { className: string; plans: PublicPlan[]; buyLink: (p: PublicPlan) => { label: string; to: string }; onAnswer: (a: BotAnswer) => void }) {
  const [needs, setNeeds] = useState<Need[]>([]);
  const [users, setUsers] = useState(1);
  const [done, setDone] = useState(false);
  const toggle = (n: Need) => setNeeds((list) => (list.includes(n) ? list.filter((x) => x !== n) : [...list, n]));

  return (
    <div className={className}>
      <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">What do you need?</p>
      <div className="flex flex-wrap gap-1.5">
        {NEEDS.map((n) => {
          const on = needs.includes(n);
          return (
            <button
              key={n}
              type="button"
              disabled={done}
              aria-pressed={on}
              onClick={() => toggle(n)}
              className={`rounded-full border px-2.5 py-1 text-xs font-medium transition ${on ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-emerald-300'}`}
            >
              {NEED_LABELS[n]}
            </button>
          );
        })}
      </div>
      <p className="mb-2 mt-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Team logins</p>
      <div className="flex flex-wrap gap-1.5">
        {TEAM.map((t) => (
          <button
            key={t.label}
            type="button"
            disabled={done}
            aria-pressed={users === t.users}
            onClick={() => setUsers(t.users)}
            className={`rounded-full border px-3 py-1 text-xs font-medium ${users === t.users ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-emerald-300'}`}
          >
            {t.label}
          </button>
        ))}
      </div>
      <button
        type="button"
        disabled={done || needs.length === 0}
        onClick={() => {
          setDone(true);
          onAnswer(suggestionAnswer(plans, needs, users, buyLink));
        }}
        className="mt-3 inline-flex w-full items-center justify-center gap-2 rounded-lg bg-emerald-600 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
      >
        <Sparkles className="h-4 w-4" /> {done ? 'Plan suggested' : 'Suggest my plan'}
      </button>
    </div>
  );
}

/** Starts empty, even for a signed-in visitor: whoever is browsing is not necessarily who is complaining (2026-10-18). */
function RaiseCard({ className, onLink }: { className: string; onLink: () => void }) {
  const [result, setResult] = useState<{ code: string; email: string } | null>(null);
  const [copied, setCopied] = useState(false);

  if (result) {
    const copy = () => {
      navigator.clipboard?.writeText(result.code).then(() => setCopied(true), () => undefined);
    };
    return (
      <div className={`${className} border-emerald-200 bg-emerald-50/60`}>
        <p className="flex items-center gap-2 text-sm font-semibold text-emerald-800">
          <CheckCircle2 className="h-4 w-4" /> Complaint registered
        </p>
        <p className="mt-2 text-xs text-slate-600">Your complaint ID</p>
        <div className="mt-1 flex items-center gap-2">
          <code className="rounded-lg bg-white px-3 py-1.5 font-mono text-lg font-bold tracking-wider text-slate-900 ring-1 ring-emerald-200">{result.code}</code>
          <button type="button" onClick={copy} className="rounded-lg p-2 text-emerald-700 hover:bg-white" aria-label="Copy the complaint ID">
            {copied ? <CheckCircle2 className="h-4 w-4" /> : <Copy className="h-4 w-4" />}
          </button>
        </div>
        <p className="mt-2 text-xs text-slate-600">We emailed it to {result.email}. Our team will reply by email; you can check the status any time.</p>
        <Link
          to={`/support/track?code=${encodeURIComponent(result.code)}`}
          onClick={onLink}
          className="mt-3 inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700"
        >
          Track this complaint <ArrowRight className="h-3 w-3" />
        </Link>
      </div>
    );
  }

  return (
    <div className={className}>
      <ComplaintForm
        compact
        askContact
        onSubmit={(payload) => supportService.raisePublic(payload).then((res) => setResult({ code: res.data.code, email: payload.email ?? '' }))}
      />
    </div>
  );
}

function TrackCard({ className, defaultEmail }: { className: string; defaultEmail?: string }) {
  const [code, setCode] = useState('');
  const [email, setEmail] = useState(defaultEmail ?? '');
  const [ticket, setTicket] = useState<SupportTicket | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const find = (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    supportService
      .track(code, email)
      .then(setTicket)
      .catch((err: unknown) => setError(describeApiError(err, 'Could not find that complaint.').message))
      .finally(() => setBusy(false));
  };

  if (ticket) {
    return (
      <div className={className}>
        <div className="mb-3 flex items-start justify-between gap-2">
          <div className="min-w-0">
            <p className="font-mono text-xs font-semibold text-slate-500">{ticket.code}</p>
            <p className="truncate text-sm font-semibold text-slate-900">{ticket.subject}</p>
          </div>
          <StatusBadge status={ticket.status} />
        </div>
        <TicketThread
          compact
          description={ticket.description}
          createdAt={ticket.created_at}
          customerName={ticket.name}
          replies={ticket.replies}
          status={ticket.status}
          onReply={(body) => supportService.replyPublic(ticket.code, email, body).then(setTicket)}
        />
      </div>
    );
  }

  const input = 'w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100';
  return (
    <form onSubmit={find} className={`${className} space-y-2.5`} aria-label="Track a complaint">
      <input className={`${input} font-mono uppercase`} value={code} onChange={(e) => setCode(e.target.value)} placeholder="WH-7K3M9Q" aria-label="Complaint ID" required />
      <input className={input} type="email" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="Email you used" aria-label="Email" required />
      {error && <p className="text-xs text-red-600" role="alert">{error}</p>}
      <button type="submit" disabled={busy || !code.trim() || !email.trim()} className="inline-flex w-full items-center justify-center gap-2 rounded-lg bg-emerald-600 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50">
        {busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <Search className="h-4 w-4" />} Check status
      </button>
    </form>
  );
}

