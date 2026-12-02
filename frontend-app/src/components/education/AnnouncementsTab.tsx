import { useState, type FormEvent } from 'react';
import { Loader2, Megaphone, Paperclip } from 'lucide-react';
import educationService from '../../services/educationService';
import { Card, inputClass, TableCard } from '../common/Card';
import { TableSkeletonRows } from '../common/Skeleton';
import { EmptyState, ErrorBanner, READ_ONLY_TITLE } from '../crm/CrmUi';
import { useCrmQuery } from '../crm/crmHooks';
import { describeApiError } from '../../utils/apiError';
import {
  ANNOUNCEMENT_AUDIENCES,
  ANNOUNCEMENT_KINDS,
  type AnnouncementAudience,
  type AnnouncementKind,
  type EducationGroup,
} from '../../types/education';

export const KIND_LABELS: Record<AnnouncementKind, string> = {
  holiday: 'Holiday',
  timing: 'Timing change',
  notes: 'Notes / study material',
  general: 'General notice',
  homework: 'Homework',
  timetable: 'Timetable',
};

export const AUDIENCE_LABELS: Record<AnnouncementAudience, string> = {
  parents: 'Parents',
  students: 'Students',
  both: 'Parents and students',
};

/** A ready line per kind, so the common notices take one click; the school edits it freely. */
const STARTERS: Record<AnnouncementKind, string> = {
  holiday: 'Dear {name}, {institute} will remain closed on <date> for <reason>. Classes resume on <date>.',
  timing: 'Dear {name}, from <date> the class timing changes to <time>. — {institute}',
  notes: 'Dear {name}, today’s notes are attached. Please revise before the next class. — {institute}',
  general: 'Dear {name}, ',
  homework: 'Dear {name}, ',
  timetable: '',
};

const btn = 'flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60';

/**
 * Announcements (2026-10-19): a holiday, a timing change, notes (PDF / image) or any notice — to the parents
 * and / or students of the chosen classes / batches (all when none is ticked), and optionally into one of the
 * institute's WhatsApp groups. Each number gets it once, even a parent of two students.
 */
export default function AnnouncementsTab({
  accountKey,
  groups,
  canManage,
  readOnly,
  onToast,
}: {
  accountKey: number | null;
  groups: EducationGroup[];
  canManage: boolean;
  readOnly: boolean;
  onToast: (message: string) => void;
}) {
  const list = useCrmQuery(`announcements:${accountKey ?? 'own'}`, () => educationService.listAnnouncements(), 'Failed to load announcements.');
  const waGroups = useCrmQuery(canManage ? `announcement-groups:${accountKey ?? 'own'}` : null, () => educationService.announcementGroups(), 'Failed to load your WhatsApp groups.');
  const groupName = (id: number) => groups.find((g) => g.id === id)?.name ?? `#${id}`;

  const [kind, setKind] = useState<AnnouncementKind>('holiday');
  const [audience, setAudience] = useState<AnnouncementAudience>('both');
  const [selected, setSelected] = useState<number[]>([]);
  const [message, setMessage] = useState(STARTERS.holiday);
  const [file, setFile] = useState<File | null>(null);
  const [waGroup, setWaGroup] = useState<number | null>(null);
  const [sending, setSending] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const pickKind = (k: AnnouncementKind) => {
    // Replace the text only while it is still an untouched starter.
    if (Object.values(STARTERS).includes(message) || message.trim() === '') setMessage(STARTERS[k]);
    setKind(k);
  };

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (sending) return;
    setSending(true);
    setError(null);
    educationService
      .createAnnouncement({ kind, audience, group_ids: selected, message: message.trim(), file, contact_group_id: waGroup })
      .then((res) => {
        onToast(res.message);
        setMessage(STARTERS[kind]);
        setFile(null);
        list.reload();
        // The send runs in the background: refresh once more for the counts.
        window.setTimeout(list.reload, 4000);
      })
      .catch((err: unknown) => setError(describeApiError(err, 'Could not send the announcement.').message))
      .finally(() => setSending(false));
  };

  const items = list.data ?? [];

  return (
    <div className="space-y-6" data-testid="announcements-tab">
      {canManage && (
        <Card>
          <form onSubmit={submit} className="space-y-4" data-testid="announcement-form">
            <div className="flex items-center gap-2">
              <Megaphone className="h-5 w-5 text-emerald-600" />
              <h2 className="text-base font-semibold text-slate-900">New announcement</h2>
            </div>
            <div className="flex flex-wrap gap-2" role="radiogroup" aria-label="Announcement type">
              {ANNOUNCEMENT_KINDS.map((k) => (
                <button
                  key={k}
                  type="button"
                  role="radio"
                  aria-checked={kind === k}
                  onClick={() => pickKind(k)}
                  className={`rounded-full border px-3 py-1 text-sm ${kind === k ? 'border-emerald-600 bg-emerald-50 font-medium text-emerald-800' : 'border-slate-300 text-slate-600 hover:bg-slate-50'}`}
                >
                  {KIND_LABELS[k]}
                </button>
              ))}
            </div>

            <div className="grid gap-4 md:grid-cols-2">
              <label className="block text-xs font-medium text-slate-600">
                Send to <span className="text-red-500">*</span>
                <select className={inputClass} value={audience} onChange={(e) => setAudience(e.target.value as AnnouncementAudience)}>
                  {ANNOUNCEMENT_AUDIENCES.map((a) => (
                    <option key={a} value={a}>{AUDIENCE_LABELS[a]}</option>
                  ))}
                </select>
              </label>
              <label className="block text-xs font-medium text-slate-600">
                Also post in a WhatsApp group (optional)
                <select className={inputClass} value={waGroup ?? ''} onChange={(e) => setWaGroup(e.target.value === '' ? null : Number(e.target.value))}>
                  <option value="">Don’t post in a group</option>
                  {(waGroups.data ?? []).map((g) => (
                    <option key={g.id} value={g.id}>{g.name}</option>
                  ))}
                </select>
              </label>
            </div>

            <fieldset>
              <legend className="text-xs font-medium text-slate-600">Classes / batches — none ticked means all</legend>
              <div className="mt-1 flex flex-wrap gap-x-4 gap-y-1">
                {groups.filter((g) => g.status === 'active').map((g) => (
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
                {groups.length === 0 && <span className="text-sm text-slate-500">No classes / batches yet — it goes to every active student.</span>}
              </div>
            </fieldset>

            <label className="block text-xs font-medium text-slate-600">
              Message <span className="text-red-500">*</span>
              <textarea className={`${inputClass} min-h-[96px]`} value={message} onChange={(e) => setMessage(e.target.value)} maxLength={2000} required aria-label="Announcement message" />
              <span className="mt-1 block font-normal text-slate-500">{'{name}'} becomes the parent’s / student’s name and {'{institute}'} your institute’s name. Replace the &lt;…&gt; parts.</span>
            </label>

            <div className="flex flex-wrap items-center gap-3">
              <label className="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-700 hover:bg-slate-50">
                <Paperclip className="h-4 w-4" />
                {file ? file.name : 'Attach PDF / image (optional)'}
                <input type="file" className="hidden" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx" aria-label="Attachment" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
              </label>
              {file && (
                <button type="button" onClick={() => setFile(null)} className="text-xs text-slate-500 hover:text-red-600">Remove</button>
              )}
              <button type="submit" disabled={sending || readOnly || message.trim().length < 3} title={readOnly ? READ_ONLY_TITLE : undefined} className={`ml-auto ${btn}`}>
                {sending && <Loader2 className="h-4 w-4 animate-spin" />}
                Send on WhatsApp
              </button>
            </div>
            {error && <p className="text-sm text-red-600" role="alert">{error}</p>}
          </form>
        </Card>
      )}

      {list.error && <ErrorBanner message={list.error} />}

      <TableCard>
        <table className="min-w-full divide-y divide-slate-200 text-sm" data-testid="announcements-table">
          <thead className="bg-slate-50">
            <tr>
              {['Type', 'Message', 'To', 'Sent', 'Failed', 'Group post', 'When'].map((h) => (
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
                  <EmptyState title="No announcements yet." hint="Tell parents about a holiday, a timing change or share notes — it goes on WhatsApp." />
                </td>
              </tr>
            ) : (
              items.map((a) => (
                <tr key={a.id}>
                  <td className="whitespace-nowrap px-4 py-3 text-slate-700">{KIND_LABELS[a.kind] ?? a.kind}</td>
                  <td className="max-w-md px-4 py-3 text-slate-700">
                    <span className="line-clamp-2">{a.message}</span>
                    {a.media_url && (
                      <a href={a.media_url} target="_blank" rel="noreferrer" className="text-xs font-medium text-emerald-700 hover:underline">
                        {a.media_name || 'Attachment'}
                      </a>
                    )}
                  </td>
                  <td className="px-4 py-3 text-slate-700">
                    {AUDIENCE_LABELS[a.audience]}
                    <span className="block text-xs text-slate-500">{a.group_ids?.length ? a.group_ids.map(groupName).join(', ') : 'All classes'}</span>
                  </td>
                  <td className="px-4 py-3 text-slate-700">{a.status === 'queued' ? '…' : a.sent_count}</td>
                  <td className={`px-4 py-3 ${a.failed_count ? 'text-red-600' : 'text-slate-700'}`}>{a.status === 'queued' ? '…' : a.failed_count}</td>
                  <td className="px-4 py-3 text-slate-700">{a.contact_group_id ? (a.group_post_status ?? '…') : '—'}</td>
                  <td className="whitespace-nowrap px-4 py-3 text-slate-500">{new Date(a.sent_at ?? a.created_at).toLocaleString()}</td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </TableCard>
    </div>
  );
}
