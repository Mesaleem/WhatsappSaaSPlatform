import { useEffect, useState } from 'react';
import { Loader2, Plus, Send, Trash2 } from 'lucide-react';
import educationService from '../../services/educationService';
import { describeApiError } from '../../utils/apiError';
import { AUDIENCE_LABELS } from './AnnouncementsTab';
import { ANNOUNCEMENT_AUDIENCES, type AnnouncementAudience, type EducationGroup, type TimetableSlot } from '../../types/education';

export const DAYS: Record<number, string> = { 1: 'Monday', 2: 'Tuesday', 3: 'Wednesday', 4: 'Thursday', 5: 'Friday', 6: 'Saturday', 7: 'Sunday' };
const cell = 'w-full rounded-md border border-slate-300 px-2 py-1.5 text-sm disabled:bg-slate-50';

type Row = { day_of_week: number; start_time: string; end_time: string; subject: string; teacher: string; room: string };
const toRow = (s: TimetableSlot): Row => ({ day_of_week: s.day_of_week, start_time: s.start_time, end_time: s.end_time, subject: s.subject, teacher: s.teacher ?? '', room: s.room ?? '' });

/**
 * A class / batch's weekly timetable (2026-12-02): one row per period, saved as a whole week. "Send to
 * parents" puts it on WhatsApp (when the Announcements module is on). The server refuses overlaps.
 */
export default function TimetableModal({
  group,
  canManage,
  readOnly,
  canSend,
  onClose,
  onToast,
}: {
  group: EducationGroup;
  canManage: boolean;
  readOnly: boolean;
  canSend: boolean;
  onClose: () => void;
  onToast: (message: string) => void;
}) {
  const [rows, setRows] = useState<Row[] | null>(null);
  const [savedCount, setSavedCount] = useState(0);
  const [dirty, setDirty] = useState(false);
  const [audience, setAudience] = useState<AnnouncementAudience>('parents');
  const [busy, setBusy] = useState<'save' | 'send' | null>(null);
  const [error, setError] = useState<string | null>(null);
  const disabled = !canManage || readOnly;

  useEffect(() => {
    let live = true;
    educationService
      .timetable(group.id)
      .then((t) => {
        if (!live) return;
        setRows(t.slots.map(toRow));
        setSavedCount(t.slots.length);
      })
      .catch((e: unknown) => live && setError(describeApiError(e, 'Failed to load the timetable.').message));
    return () => {
      live = false;
    };
  }, [group.id]);

  const change = (i: number, patch: Partial<Row>) => {
    setRows((r) => (r ? r.map((x, j) => (j === i ? { ...x, ...patch } : x)) : r));
    setDirty(true);
  };
  const add = () => {
    setRows((r) => {
      const last = r?.[r.length - 1];
      const next: Row = last
        ? { day_of_week: last.day_of_week, start_time: last.end_time, end_time: '', subject: '', teacher: '', room: '' }
        : { day_of_week: 1, start_time: '09:00', end_time: '10:00', subject: '', teacher: '', room: '' };
      return [...(r ?? []), next];
    });
    setDirty(true);
  };
  const remove = (i: number) => {
    setRows((r) => (r ? r.filter((_, j) => j !== i) : r));
    setDirty(true);
  };

  const save = () => {
    if (!rows) return;
    // The server requires a start time, an end time and a subject on every period.
    const incomplete = rows.findIndex((r) => r.start_time === '' || r.end_time === '' || r.subject.trim() === '');
    if (incomplete !== -1) {
      setError(`Period ${incomplete + 1} needs a start time, an end time and a subject.`);
      return;
    }
    setBusy('save');
    setError(null);
    educationService
      .saveTimetable(group.id, rows.map((r) => ({ ...r, subject: r.subject.trim(), teacher: r.teacher.trim() || null, room: r.room.trim() || null })))
      .then((res) => {
        setRows(res.data.slots.map(toRow));
        setSavedCount(res.data.slots.length);
        setDirty(false);
        onToast(res.message);
      })
      .catch((e: unknown) => setError(describeApiError(e, 'Could not save the timetable.').message))
      .finally(() => setBusy(null));
  };

  const send = () => {
    setBusy('send');
    setError(null);
    educationService
      .sendTimetable(group.id, audience)
      .then((res) => onToast(res.message))
      .catch((e: unknown) => setError(describeApiError(e, 'Could not send the timetable.').message))
      .finally(() => setBusy(null));
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true" aria-label={`Timetable — ${group.name}`}>
      <div className="flex max-h-[90vh] w-full max-w-4xl flex-col rounded-xl bg-white shadow-xl">
        <div className="flex items-center justify-between border-b border-slate-200 px-6 py-4">
          <h2 className="text-base font-semibold text-slate-900">Timetable — {group.name}</h2>
          <button type="button" onClick={onClose} className="text-sm text-slate-500 hover:text-slate-700">Close</button>
        </div>

        <div className="flex-1 overflow-auto px-6 py-4">
          {rows === null ? (
            error ? <p className="text-sm text-red-600" role="alert">{error}</p> : <p className="text-sm text-slate-500">Loading…</p>
          ) : (
            <>
              <table className="min-w-full text-sm">
                <thead>
                  <tr className="text-left text-xs font-medium text-slate-500">
                    <th className="pb-2 pr-2">Day <span className="text-red-500">*</span></th>
                    <th className="pb-2 pr-2">From <span className="text-red-500">*</span></th>
                    <th className="pb-2 pr-2">To <span className="text-red-500">*</span></th>
                    <th className="pb-2 pr-2">Subject <span className="text-red-500">*</span></th>
                    <th className="pb-2 pr-2">Teacher</th>
                    <th className="pb-2 pr-2">Room</th>
                    <th className="pb-2" />
                  </tr>
                </thead>
                <tbody>
                  {rows.map((r, i) => (
                    <tr key={i} data-testid="timetable-row">
                      <td className="py-1 pr-2">
                        <select className={cell} value={r.day_of_week} disabled={disabled} onChange={(e) => change(i, { day_of_week: Number(e.target.value) })} aria-label={`Day ${i + 1}`}>
                          {Object.entries(DAYS).map(([n, d]) => (
                            <option key={n} value={n}>{d}</option>
                          ))}
                        </select>
                      </td>
                      <td className="py-1 pr-2"><input type="time" className={cell} value={r.start_time} disabled={disabled} onChange={(e) => change(i, { start_time: e.target.value })} aria-label={`From ${i + 1}`} /></td>
                      <td className="py-1 pr-2"><input type="time" className={cell} value={r.end_time} disabled={disabled} onChange={(e) => change(i, { end_time: e.target.value })} aria-label={`To ${i + 1}`} /></td>
                      <td className="py-1 pr-2"><input className={cell} value={r.subject} disabled={disabled} maxLength={120} onChange={(e) => change(i, { subject: e.target.value })} aria-label={`Subject ${i + 1}`} /></td>
                      <td className="py-1 pr-2"><input className={cell} value={r.teacher} disabled={disabled} maxLength={120} onChange={(e) => change(i, { teacher: e.target.value })} aria-label={`Teacher ${i + 1}`} /></td>
                      <td className="py-1 pr-2"><input className={`${cell} w-20`} value={r.room} disabled={disabled} maxLength={60} onChange={(e) => change(i, { room: e.target.value })} aria-label={`Room ${i + 1}`} /></td>
                      <td className="py-1">
                        {!disabled && (
                          <button type="button" onClick={() => remove(i)} className="text-slate-400 hover:text-red-600" aria-label={`Remove period ${i + 1}`}>
                            <Trash2 className="h-4 w-4" />
                          </button>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              {rows.length === 0 && <p className="py-4 text-sm text-slate-500">No periods yet.</p>}
              {!disabled && (
                <button type="button" onClick={add} className="mt-2 flex items-center gap-1 text-sm font-medium text-emerald-700 hover:text-emerald-900">
                  <Plus className="h-4 w-4" /> Add period
                </button>
              )}
              {error && <p className="mt-3 text-sm text-red-600" role="alert">{error}</p>}
            </>
          )}
        </div>

        {canManage && rows !== null && (
          <div className="flex flex-wrap items-center gap-3 border-t border-slate-200 px-6 py-4">
            {canSend && (
              <>
                <select className="rounded-lg border border-slate-300 px-3 py-2 text-sm" value={audience} onChange={(e) => setAudience(e.target.value as AnnouncementAudience)} aria-label="Send timetable to">
                  {ANNOUNCEMENT_AUDIENCES.map((a) => (
                    <option key={a} value={a}>{AUDIENCE_LABELS[a]}</option>
                  ))}
                </select>
                <button
                  type="button"
                  onClick={send}
                  disabled={readOnly || busy !== null || dirty || savedCount === 0}
                  title={dirty ? 'Save the changes first' : undefined}
                  className="flex items-center gap-2 rounded-lg border border-emerald-600 px-4 py-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-50 disabled:cursor-not-allowed disabled:opacity-50"
                >
                  {busy === 'send' ? <Loader2 className="h-4 w-4 animate-spin" /> : <Send className="h-4 w-4" />} Send on WhatsApp
                </button>
              </>
            )}
            <button
              type="button"
              onClick={save}
              disabled={disabled || busy !== null || !dirty}
              className="ml-auto flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
            >
              {busy === 'save' && <Loader2 className="h-4 w-4 animate-spin" />} Save timetable
            </button>
          </div>
        )}
      </div>
    </div>
  );
}
