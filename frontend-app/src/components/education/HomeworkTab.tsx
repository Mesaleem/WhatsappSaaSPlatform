import { useState, type FormEvent } from 'react';
import { BookOpen, Loader2, Paperclip } from 'lucide-react';
import educationService from '../../services/educationService';
import { Card, inputClass, TableCard } from '../common/Card';
import { TableSkeletonRows } from '../common/Skeleton';
import { EmptyState, ErrorBanner, READ_ONLY_TITLE } from '../crm/CrmUi';
import { useCrmQuery } from '../crm/crmHooks';
import { describeApiError } from '../../utils/apiError';
import { AUDIENCE_LABELS } from './AnnouncementsTab';
import type { InstitutionWords } from './institutionWords';
import { ANNOUNCEMENT_AUDIENCES, type AnnouncementAudience, type EducationGroup } from '../../types/education';

const btn = 'flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60';
const STARTER = 'Dear {name}, ';
const tomorrow = () => {
  const d = new Date();
  d.setDate(d.getDate() + 1);
  return d.toISOString().slice(0, 10);
};

/**
 * Homework (2026-12-02): today's homework for a class / batch — subject, due date, details and an optional
 * PDF / photo — on WhatsApp to its parents (and / or students). Sent through the announcement pipeline
 * (kind homework); the message starts "📚 Homework — <subject>, Due: <date>".
 */
export default function HomeworkTab({
  accountKey,
  groups,
  words,
  canManage,
  readOnly,
  onToast,
}: {
  accountKey: number | null;
  groups: EducationGroup[];
  words: InstitutionWords;
  canManage: boolean;
  readOnly: boolean;
  onToast: (message: string) => void;
}) {
  const list = useCrmQuery(`homework:${accountKey ?? 'own'}`, () => educationService.listAnnouncements('homework'), 'Failed to load homework.');
  const active = groups.filter((g) => g.status === 'active');
  const groupName = (id: number) => groups.find((g) => g.id === id)?.name ?? `#${id}`;

  const [selected, setSelected] = useState<number[]>([]);
  const [subject, setSubject] = useState('');
  const [due, setDue] = useState(tomorrow());
  const [message, setMessage] = useState(STARTER);
  const [audience, setAudience] = useState<AnnouncementAudience>('parents');
  const [file, setFile] = useState<File | null>(null);
  const [sending, setSending] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (sending) return;
    if (selected.length === 0) {
      setError(`Choose the ${words.groupLower} this homework is for.`);
      return;
    }
    setSending(true);
    setError(null);
    educationService
      .createAnnouncement({ kind: 'homework', audience, group_ids: selected, message: message.trim(), file, contact_group_id: null, subject: subject.trim(), due_date: due || null })
      .then((res) => {
        onToast(res.message);
        setSubject('');
        setMessage(STARTER);
        setFile(null);
        list.reload();
        window.setTimeout(list.reload, 4000);
      })
      .catch((err: unknown) => setError(describeApiError(err, 'Could not send the homework.').message))
      .finally(() => setSending(false));
  };

  const items = list.data ?? [];

  return (
    <div className="space-y-6" data-testid="homework-tab">
      {canManage && (
        <Card>
          <form onSubmit={submit} className="space-y-4">
            <div className="flex items-center gap-2">
              <BookOpen className="h-5 w-5 text-emerald-600" />
              <h2 className="text-base font-semibold text-slate-900">Give homework</h2>
            </div>

            <fieldset>
              <legend className="text-xs font-medium text-slate-600">{words.groups} <span className="text-red-500">*</span></legend>
              <div className="mt-1 flex flex-wrap gap-x-4 gap-y-1">
                {active.map((g) => (
                  <label key={g.id} className="flex items-center gap-2 text-sm text-slate-700">
                    <input
                      type="checkbox"
                      className="h-4 w-4 accent-emerald-600"
                      checked={selected.includes(g.id)}
                      onChange={(e) => setSelected((s) => (e.target.checked ? [...s, g.id] : s.filter((x) => x !== g.id)))}
                    />
                    {g.name}
                  </label>
                ))}
                {active.length === 0 && <span className="text-sm text-slate-500">Create a {words.groupLower} first.</span>}
              </div>
            </fieldset>

            <div className="grid gap-4 md:grid-cols-3">
              <label className="block text-xs font-medium text-slate-600">
                Subject <span className="text-red-500">*</span>
                <input className={inputClass} value={subject} onChange={(e) => setSubject(e.target.value)} maxLength={120} required placeholder="e.g. Maths" aria-label="Subject" />
              </label>
              <label className="block text-xs font-medium text-slate-600">
                Due date
                <input className={inputClass} type="date" value={due} onChange={(e) => setDue(e.target.value)} aria-label="Due date" />
              </label>
              <label className="block text-xs font-medium text-slate-600">
                Send to <span className="text-red-500">*</span>
                <select className={inputClass} value={audience} onChange={(e) => setAudience(e.target.value as AnnouncementAudience)} aria-label="Send to">
                  {ANNOUNCEMENT_AUDIENCES.map((a) => (
                    <option key={a} value={a}>{AUDIENCE_LABELS[a]}</option>
                  ))}
                </select>
              </label>
            </div>

            <label className="block text-xs font-medium text-slate-600">
              Homework <span className="text-red-500">*</span>
              <textarea className={`${inputClass} min-h-[96px]`} value={message} onChange={(e) => setMessage(e.target.value)} maxLength={2000} required placeholder="Dear {name}, exercise 4.2, questions 1–10." aria-label="Homework details" />
              <span className="mt-1 block font-normal text-slate-500">{'{name}'} becomes the parent’s / student’s name. The message starts with the subject and due date.</span>
            </label>

            <div className="flex flex-wrap items-center gap-3">
              <label className="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-700 hover:bg-slate-50">
                <Paperclip className="h-4 w-4" />
                {file ? file.name : 'Attach worksheet / photo (optional)'}
                <input type="file" className="hidden" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx" aria-label="Attachment" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
              </label>
              {file && (
                <button type="button" onClick={() => setFile(null)} className="text-xs text-slate-500 hover:text-red-600">Remove</button>
              )}
              <button type="submit" disabled={sending || readOnly || message.trim().length < 3 || subject.trim() === ''} title={readOnly ? READ_ONLY_TITLE : undefined} className={`ml-auto ${btn}`}>
                {sending && <Loader2 className="h-4 w-4 animate-spin" />}
                Send homework
              </button>
            </div>
            {error && <p className="text-sm text-red-600" role="alert">{error}</p>}
          </form>
        </Card>
      )}

      {list.error && <ErrorBanner message={list.error} />}

      <TableCard>
        <table className="min-w-full divide-y divide-slate-200 text-sm" data-testid="homework-table">
          <thead className="bg-slate-50">
            <tr>
              {['Subject', words.group, 'Homework', 'Due', 'Sent', 'Failed', 'When'].map((h) => (
                <th key={h} className="px-4 py-3 text-left font-medium text-slate-600">{h}</th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {list.isLoading ? (
              <TableSkeletonRows columns={7} />
            ) : items.length === 0 ? (
              <tr>
                <td colSpan={7}>
                  <EmptyState title="No homework sent yet." hint="Parents get it on WhatsApp with the subject and due date." />
                </td>
              </tr>
            ) : (
              items.map((h) => (
                <tr key={h.id}>
                  <td className="px-4 py-3 font-medium text-slate-900">{h.subject ?? '—'}</td>
                  <td className="px-4 py-3 text-slate-700">{(h.group_ids ?? []).map(groupName).join(', ')}</td>
                  <td className="max-w-md px-4 py-3 text-slate-700">
                    <span className="line-clamp-2">{h.message}</span>
                    {h.media_url && (
                      <a href={h.media_url} target="_blank" rel="noreferrer" className="text-xs font-medium text-emerald-700 hover:underline">
                        {h.media_name || 'Attachment'}
                      </a>
                    )}
                  </td>
                  <td className="whitespace-nowrap px-4 py-3 text-slate-700">{h.due_date ? new Date(`${h.due_date}T00:00:00`).toLocaleDateString() : '—'}</td>
                  <td className="px-4 py-3 text-slate-700">{h.status === 'queued' ? '…' : h.sent_count}</td>
                  <td className={`px-4 py-3 ${h.failed_count ? 'text-red-600' : 'text-slate-700'}`}>{h.status === 'queued' ? '…' : h.failed_count}</td>
                  <td className="whitespace-nowrap px-4 py-3 text-slate-500">{new Date(h.sent_at ?? h.created_at).toLocaleString()}</td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </TableCard>
    </div>
  );
}
