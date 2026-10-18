import { useState, type FormEvent, type ReactNode } from 'react';
import { Headset, Loader2, Send, User } from 'lucide-react';
import { describeApiError } from '../../utils/apiError';
import { STATUS_LABELS, type SupportReply, type SupportStatus } from '../../types/support';

const STATUS_STYLES: Record<SupportStatus, string> = {
  open: 'bg-amber-100 text-amber-800 ring-amber-200',
  in_progress: 'bg-sky-100 text-sky-800 ring-sky-200',
  resolved: 'bg-emerald-100 text-emerald-800 ring-emerald-200',
  closed: 'bg-slate-100 text-slate-600 ring-slate-200',
};

export function StatusBadge({ status }: { status: SupportStatus }) {
  return (
    <span className={`inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset ${STATUS_STYLES[status]}`}>
      {STATUS_LABELS[status]}
    </span>
  );
}

export const formatWhen = (iso: string) =>
  new Date(iso).toLocaleString('en-IN', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });

/**
 * A complaint's conversation (2026-10-18): the original message, every reply (customer on the
 * right, support on the left -- or the other way round for the Super Admin, `viewer`), and a reply
 * box while the complaint is not closed.
 */
export default function TicketThread({
  description,
  createdAt,
  customerName,
  replies,
  status,
  viewer = 'customer',
  compact = false,
  onReply,
  replyExtra,
}: {
  description: string;
  createdAt: string;
  customerName: string;
  replies: SupportReply[];
  status: SupportStatus;
  viewer?: 'customer' | 'support';
  compact?: boolean;
  onReply?: (body: string) => Promise<unknown>;
  /** Extra controls next to the Send button (the Super Admin's status choice). */
  replyExtra?: ReactNode;
}) {
  const [body, setBody] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const messages: SupportReply[] = [{ id: 0, author_type: 'customer', author_name: customerName, body: description, created_at: createdAt }, ...replies];

  const send = (e: FormEvent) => {
    e.preventDefault();
    if (!onReply || body.trim().length < 2) return;
    setBusy(true);
    setError(null);
    onReply(body.trim())
      .then(() => setBody(''))
      .catch((err: unknown) => setError(describeApiError(err, 'Could not send your reply.').message))
      .finally(() => setBusy(false));
  };

  return (
    <div className="space-y-3">
      <ol className="space-y-3" aria-label="Conversation">
        {messages.map((m) => {
          const mine = m.author_type === viewer;
          const isSupport = m.author_type === 'support';
          return (
            <li key={`${m.author_type}-${m.id}`} className={`flex gap-2 ${mine ? 'flex-row-reverse' : ''}`}>
              <span
                className={`flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-full ${isSupport ? 'bg-emerald-600 text-white' : 'bg-slate-200 text-slate-600'}`}
                aria-hidden="true"
              >
                {isSupport ? <Headset className="h-3.5 w-3.5" /> : <User className="h-3.5 w-3.5" />}
              </span>
              <div className={`max-w-[85%] rounded-2xl px-3.5 py-2.5 text-sm ${mine ? 'rounded-tr-sm bg-emerald-600 text-white' : 'rounded-tl-sm border border-slate-200 bg-white text-slate-800'}`}>
                <p className={`mb-0.5 text-[11px] font-semibold ${mine ? 'text-emerald-50' : 'text-slate-500'}`}>
                  {isSupport ? 'Support team' : m.author_name} · {formatWhen(m.created_at)}
                </p>
                <p className="whitespace-pre-wrap break-words">{m.body}</p>
              </div>
            </li>
          );
        })}
      </ol>

      {onReply && status !== 'closed' && (
        <form onSubmit={send} className="space-y-2" aria-label="Reply">
          <textarea
            value={body}
            onChange={(e) => setBody(e.target.value)}
            rows={compact ? 2 : 3}
            maxLength={5000}
            placeholder={viewer === 'support' ? 'Write a reply to the customer…' : 'Add a reply or more details…'}
            aria-label="Your reply"
            className="w-full resize-none rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 outline-none placeholder:text-slate-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100"
          />
          {error && <p className="text-xs text-red-600" role="alert">{error}</p>}
          <div className="flex flex-wrap items-center gap-2">
            <button
              type="submit"
              disabled={busy || body.trim().length < 2}
              className="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-3.5 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
            >
              {busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <Send className="h-4 w-4" />}
              Send reply
            </button>
            {replyExtra}
          </div>
        </form>
      )}
      {status === 'closed' && <p className="rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-500">This complaint is closed. Raise a new one if you need more help.</p>}
    </div>
  );
}
