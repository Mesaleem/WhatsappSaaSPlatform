import { useEffect, useState } from 'react';
import { Loader2 } from 'lucide-react';
import educationService from '../../services/educationService';
import { inputClass } from '../common/Card';
import { describeApiError } from '../../utils/apiError';
import type { EducationGroup, GroupStudentRow } from '../../types/education';

const GRADUATE = 'graduate';

/**
 * Year-end promotion (2026-12-02): move a class / batch's active students to the next one, or mark them
 * passed out. Untick a student to hold them back. Optionally archive the old class.
 */
export default function PromoteModal({
  group,
  groups,
  onClose,
  onDone,
}: {
  group: EducationGroup;
  groups: EducationGroup[];
  onClose: () => void;
  onDone: (message: string) => void;
}) {
  const [students, setStudents] = useState<GroupStudentRow[] | null>(null);
  const [kept, setKept] = useState<Set<number>>(new Set());
  const [target, setTarget] = useState('');
  const [archive, setArchive] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const targets = groups.filter((g) => g.status === 'active' && g.id !== group.id);

  useEffect(() => {
    let live = true;
    educationService
      .groupStudents(group.id)
      .then((rows) => live && setStudents(rows.filter((s) => s.status === 'active')))
      .catch((e: unknown) => live && setError(describeApiError(e, 'Failed to load the students.').message));
    return () => {
      live = false;
    };
  }, [group.id]);

  const moving = (students ?? []).filter((s) => !kept.has(s.id));
  const toggle = (id: number) =>
    setKept((k) => {
      const next = new Set(k);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });

  const submit = () => {
    if (!target || !students) return;
    setSaving(true);
    setError(null);
    educationService
      .promoteGroup(group.id, {
        to_group_id: target === GRADUATE ? null : Number(target),
        // Send the list only when someone is held back; otherwise "every active student".
        ...(kept.size > 0 ? { student_ids: moving.map((s) => s.id) } : {}),
        archive,
      })
      .then((res) => onDone(res.message))
      .catch((e: unknown) => setError(describeApiError(e, 'Could not promote the students.').message))
      .finally(() => setSaving(false));
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true" aria-label={`Promote ${group.name}`}>
      <div className="flex max-h-[90vh] w-full max-w-lg flex-col rounded-xl bg-white shadow-xl">
        <div className="flex items-center justify-between border-b border-slate-200 px-6 py-4">
          <h2 className="text-base font-semibold text-slate-900">Promote {group.name}</h2>
          <button type="button" onClick={onClose} className="text-sm text-slate-500 hover:text-slate-700">Cancel</button>
        </div>
        <div className="flex-1 space-y-4 overflow-auto px-6 py-4">
          <label className="block text-xs font-medium text-slate-600">
            Move the students to <span className="text-red-500">*</span>
            <select className={inputClass} value={target} onChange={(e) => setTarget(e.target.value)} aria-label="Move the students to">
              <option value="">Choose…</option>
              {targets.map((g) => (
                <option key={g.id} value={g.id}>{g.name}{g.academic_year ? ` (${g.academic_year})` : ''}</option>
              ))}
              <option value={GRADUATE}>Passed out — finished studies</option>
            </select>
            {targets.length === 0 && <span className="mt-1 block font-normal text-slate-500">Create next year’s class / batch first, or mark them passed out.</span>}
          </label>

          <div>
            <p className="text-xs font-medium text-slate-600">Students — untick anyone held back</p>
            {students === null ? (
              <p className="mt-1 text-sm text-slate-500">Loading…</p>
            ) : students.length === 0 ? (
              <p className="mt-1 text-sm text-slate-500">No active students in this class.</p>
            ) : (
              <ul className="mt-1 max-h-60 space-y-1 overflow-auto rounded-lg border border-slate-200 p-2">
                {students.map((s) => (
                  <li key={s.id}>
                    <label className="flex items-center gap-2 text-sm text-slate-700">
                      <input type="checkbox" className="h-4 w-4 accent-emerald-600" checked={!kept.has(s.id)} onChange={() => toggle(s.id)} />
                      {s.name ?? `#${s.id}`}
                      {s.admission_number && <span className="text-xs text-slate-400">{s.admission_number}</span>}
                    </label>
                  </li>
                ))}
              </ul>
            )}
          </div>

          <label className="flex items-center gap-2 text-sm text-slate-700">
            <input type="checkbox" className="h-4 w-4 accent-emerald-600" checked={archive} onChange={(e) => setArchive(e.target.checked)} />
            Archive {group.name} afterwards
          </label>
          {target === GRADUATE && moving.length > 0 && (
            <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
              Passed-out students stop getting fee, attendance and test messages. Their records stay.
            </p>
          )}
          {error && <p className="text-sm text-red-600" role="alert">{error}</p>}
        </div>
        <div className="flex justify-end border-t border-slate-200 px-6 py-4">
          <button
            type="button"
            onClick={submit}
            disabled={saving || !target || !students || moving.length === 0}
            className="flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
          >
            {saving && <Loader2 className="h-4 w-4 animate-spin" />}
            {target === GRADUATE ? `Mark ${moving.length} passed out` : `Promote ${moving.length} student(s)`}
          </button>
        </div>
      </div>
    </div>
  );
}
