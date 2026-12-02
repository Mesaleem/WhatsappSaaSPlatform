import { useEffect, useState, type FormEvent } from 'react';
import { ArrowLeft, Loader2, Plus, Send, Trash2 } from 'lucide-react';
import educationService from '../../services/educationService';
import { inputClass, TableCard } from '../common/Card';
import { ExportMenu } from '../common/ImportExport';
import { TableSkeletonRows } from '../common/Skeleton';
import { EmptyState, ErrorBanner, READ_ONLY_TITLE } from '../crm/CrmUi';
import { useCrmQuery } from '../crm/crmHooks';
import { describeApiError } from '../../utils/apiError';
import type { EducationExam, EducationGroup, ExamResultRow } from '../../types/education';

const today = () => new Date().toISOString().slice(0, 10);
const btn = 'flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60';

/**
 * Tests & results (2026-10-19): a test of one class / batch → the marks sheet (marks or absent, a remark)
 * → "Send results to parents" (a WhatsApp to each parent, once per student; see the Alerts tab).
 */
export default function ExamsTab({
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
  const [groupId, setGroupId] = useState<number | null>(null);
  const [creating, setCreating] = useState(false);
  const [open, setOpen] = useState<EducationExam | null>(null);
  const query = useCrmQuery(`exams:${accountKey ?? 'own'}:${groupId ?? 'all'}`, () => educationService.listExams(groupId), 'Failed to load tests.');
  const exams = query.data ?? [];

  if (open) {
    return <MarksSheet exam={open} canManage={canManage} readOnly={readOnly} onToast={onToast} onBack={() => { setOpen(null); query.reload(); }} />;
  }

  const remove = (exam: EducationExam) => {
    if (!window.confirm(`Delete the test "${exam.name}" and its marks?`)) return;
    educationService
      .deleteExam(exam.id)
      .then((res) => { onToast(res.message); query.reload(); })
      .catch((err: unknown) => onToast(describeApiError(err, 'Could not delete the test.').message));
  };

  return (
    <div className="space-y-4" data-testid="exams-tab">
      <div className="flex flex-wrap items-center gap-3">
        <select
          aria-label="Filter tests by class or batch"
          value={groupId ?? ''}
          onChange={(e) => setGroupId(e.target.value === '' ? null : Number(e.target.value))}
          className="rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-700"
        >
          <option value="">All classes / batches</option>
          {groups.map((g) => (
            <option key={g.id} value={g.id}>{g.name}</option>
          ))}
        </select>
        {canManage && (
          <button type="button" onClick={() => setCreating(true)} disabled={readOnly} title={readOnly ? READ_ONLY_TITLE : undefined} className={`ml-auto ${btn}`}>
            <Plus className="h-4 w-4" /> New test
          </button>
        )}
      </div>

      {query.error && <ErrorBanner message={query.error} />}

      <TableCard>
        <table className="min-w-full divide-y divide-slate-200 text-sm" data-testid="exams-table">
          <thead className="bg-slate-50">
            <tr>
              {['Test', 'Class / batch', 'Date', 'Max marks', 'Marked', 'Results', ''].map((h) => (
                <th key={h || 'actions'} className="px-4 py-3 text-left font-medium text-slate-600">{h}</th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {query.isLoading ? (
              <TableSkeletonRows columns={7} />
            ) : exams.length === 0 ? (
              <tr>
                <td colSpan={7}>
                  <EmptyState title="No tests yet." hint="Create a test for a class or batch, enter the marks and send the results to parents on WhatsApp." />
                </td>
              </tr>
            ) : (
              exams.map((e) => (
                <tr key={e.id} data-testid={`exam-row-${e.id}`}>
                  <td className="px-4 py-3 font-medium text-slate-900">
                    {e.name}
                    {e.subject && <span className="ml-1 text-xs font-normal text-slate-500">({e.subject})</span>}
                  </td>
                  <td className="px-4 py-3 text-slate-700">{e.group_name ?? '—'}</td>
                  <td className="whitespace-nowrap px-4 py-3 text-slate-700">{e.exam_date}</td>
                  <td className="px-4 py-3 text-slate-700">{e.max_marks}</td>
                  <td className="px-4 py-3 text-slate-700">{e.marked_count ?? 0}</td>
                  <td className="px-4 py-3">
                    {e.results_sent_at ? (
                      <span className="rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700">Sent</span>
                    ) : (
                      <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-600">Not sent</span>
                    )}
                  </td>
                  <td className="whitespace-nowrap px-4 py-3 text-right">
                    <button type="button" onClick={() => setOpen(e)} className="text-xs font-semibold text-emerald-700 hover:text-emerald-900">
                      {canManage ? 'Enter marks' : 'View marks'}
                    </button>
                    {canManage && (
                      <button type="button" onClick={() => remove(e)} disabled={readOnly} aria-label={`Delete ${e.name}`} className="ml-3 align-middle text-slate-400 hover:text-red-600 disabled:opacity-50">
                        <Trash2 className="inline h-4 w-4" />
                      </button>
                    )}
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </TableCard>

      {creating && (
        <ExamFormModal
          groups={groups.filter((g) => g.status === 'active')}
          defaultGroupId={groupId}
          onCancel={() => setCreating(false)}
          onSaved={(exam, message) => {
            setCreating(false);
            onToast(message);
            setOpen(exam);
          }}
        />
      )}
    </div>
  );
}

function ExamFormModal({
  groups,
  defaultGroupId,
  onSaved,
  onCancel,
}: {
  groups: EducationGroup[];
  defaultGroupId: number | null;
  onSaved: (exam: EducationExam, message: string) => void;
  onCancel: () => void;
}) {
  const [groupId, setGroupId] = useState<number | ''>(defaultGroupId ?? groups[0]?.id ?? '');
  const [name, setName] = useState('');
  const [subject, setSubject] = useState('');
  const [date, setDate] = useState(today());
  const [maxMarks, setMaxMarks] = useState('100');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (saving || groupId === '') return;
    setSaving(true);
    setError(null);
    educationService
      .createExam({ group_id: groupId, name: name.trim(), subject: subject.trim() || null, exam_date: date, max_marks: Number(maxMarks) })
      .then((res) => onSaved(res.data, res.message))
      .catch((err: unknown) => setError(describeApiError(err, 'Failed to create the test.').message))
      .finally(() => setSaving(false));
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
      <form onSubmit={submit} className="w-full max-w-md rounded-xl bg-white p-6 shadow-xl" data-testid="exam-form">
        <h3 className="text-base font-semibold text-slate-900">New test</h3>
        <div className="mt-4 space-y-3">
          <label className="block text-xs font-medium text-slate-600">
            Class / batch <span className="text-red-500">*</span>
            <select className={inputClass} value={groupId} onChange={(e) => setGroupId(e.target.value === '' ? '' : Number(e.target.value))} required>
              {groups.length === 0 && <option value="">Create a class / batch first</option>}
              {groups.map((g) => (
                <option key={g.id} value={g.id}>{g.name}</option>
              ))}
            </select>
          </label>
          <label className="block text-xs font-medium text-slate-600">
            Test name <span className="text-red-500">*</span>
            <input className={inputClass} value={name} onChange={(e) => setName(e.target.value)} required maxLength={120} placeholder="Unit Test 1" />
          </label>
          <label className="block text-xs font-medium text-slate-600">
            Subject
            <input className={inputClass} value={subject} onChange={(e) => setSubject(e.target.value)} maxLength={80} placeholder="Maths" />
          </label>
          <div className="grid grid-cols-2 gap-3">
            <label className="block text-xs font-medium text-slate-600">
              Date <span className="text-red-500">*</span>
              <input type="date" className={inputClass} value={date} onChange={(e) => setDate(e.target.value)} required />
            </label>
            <label className="block text-xs font-medium text-slate-600">
              Max marks <span className="text-red-500">*</span>
              <input type="number" min={1} step="any" className={inputClass} value={maxMarks} onChange={(e) => setMaxMarks(e.target.value)} required />
            </label>
          </div>
        </div>
        {error && <p className="mt-3 text-sm text-red-600" role="alert">{error}</p>}
        <div className="mt-5 flex justify-end gap-2">
          <button type="button" onClick={onCancel} disabled={saving} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60">
            Cancel
          </button>
          <button type="submit" disabled={saving || groupId === '' || name.trim() === ''} className={btn}>
            {saving && <Loader2 className="h-4 w-4 animate-spin" />}
            Create & enter marks
          </button>
        </div>
      </form>
    </div>
  );
}

function MarksSheet({
  exam,
  canManage,
  readOnly,
  onToast,
  onBack,
}: {
  exam: EducationExam;
  canManage: boolean;
  readOnly: boolean;
  onToast: (message: string) => void;
  onBack: () => void;
}) {
  const [rows, setRows] = useState<ExamResultRow[] | null>(null);
  const [info, setInfo] = useState<EducationExam>(exam);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [sending, setSending] = useState(false);
  const [dirty, setDirty] = useState(false);

  useEffect(() => {
    educationService
      .examResults(exam.id)
      .then((sheet) => { setRows(sheet.students); setInfo(sheet.exam); })
      .catch((err: unknown) => setError(describeApiError(err, 'Failed to load the marks.').message));
  }, [exam.id]);

  const edit = (i: number, patch: Partial<ExamResultRow>) => {
    setRows((r) => (r ? r.map((row, j) => (j === i ? { ...row, ...patch } : row)) : r));
    setDirty(true);
  };

  const save = () => {
    if (!rows || saving) return Promise.resolve(false);
    setSaving(true);
    setError(null);
    return educationService
      .saveExamResults(exam.id, rows.map((r) => ({ student_id: r.student_id, marks: r.absent ? null : r.marks, absent: r.absent, remarks: r.remarks?.trim() || null })))
      .then((res) => { setRows(res.data.students); setDirty(false); onToast(res.message); return true; })
      .catch((err: unknown) => { setError(describeApiError(err, 'Failed to save the marks.').message); return false; })
      .finally(() => setSaving(false));
  };

  const send = async () => {
    if (dirty && !(await save())) return;
    setSending(true);
    setError(null);
    educationService
      .sendExamResults(exam.id)
      .then((res) => { onToast(res.message); setInfo((i) => ({ ...i, results_sent_at: new Date().toISOString() })); })
      .catch((err: unknown) => setError(describeApiError(err, 'Could not send the results.').message))
      .finally(() => setSending(false));
  };

  const disabled = !canManage || readOnly;

  return (
    <div className="space-y-4" data-testid="marks-sheet">
      <div className="flex flex-wrap items-center gap-3">
        <button type="button" onClick={onBack} className="flex items-center gap-1 text-sm font-medium text-slate-600 hover:text-slate-900">
          <ArrowLeft className="h-4 w-4" /> All tests
        </button>
        <div>
          <p className="text-sm font-semibold text-slate-900">
            {info.name}{info.subject ? ` · ${info.subject}` : ''} — {info.group_name}
          </p>
          <p className="text-xs text-slate-500">
            {info.exam_date} · out of {info.max_marks}
            {info.results_sent_at ? ' · results sent to parents' : ''}
          </p>
        </div>
        {/* 2026-12-02 — this test's SAVED marks as CSV / Excel. */}
        <div className="ml-auto">
          <ExportMenu path={`/industry/education/exams/${exam.id}/results/export`} label="Export marks" />
        </div>
        {canManage && (
          <div className="flex gap-2">
            <button type="button" onClick={() => void save()} disabled={disabled || saving || !dirty} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60">
              {saving ? 'Saving…' : 'Save marks'}
            </button>
            <button type="button" onClick={() => void send()} disabled={disabled || sending || !rows?.length} className={btn}>
              {sending ? <Loader2 className="h-4 w-4 animate-spin" /> : <Send className="h-4 w-4" />}
              Send results to parents
            </button>
          </div>
        )}
      </div>

      {error && <ErrorBanner message={error} />}

      <TableCard>
        <table className="min-w-full divide-y divide-slate-200 text-sm">
          <thead className="bg-slate-50">
            <tr>
              {['Student', 'Admission no.', `Marks (/${info.max_marks})`, 'Absent', 'Remarks'].map((h) => (
                <th key={h} className="px-4 py-3 text-left font-medium text-slate-600">{h}</th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {rows === null ? (
              <TableSkeletonRows columns={5} />
            ) : rows.length === 0 ? (
              <tr>
                <td colSpan={5}>
                  <EmptyState title="No students in this class / batch." hint="Add students to the class / batch, then enter their marks here." />
                </td>
              </tr>
            ) : (
              rows.map((r, i) => (
                <tr key={r.student_id}>
                  <td className="px-4 py-2 font-medium text-slate-900">{r.name || 'Unnamed'}</td>
                  <td className="px-4 py-2 text-slate-700">{r.admission_number ?? '—'}</td>
                  <td className="px-4 py-2">
                    <input
                      type="number"
                      min={0}
                      max={info.max_marks}
                      step="any"
                      aria-label={`Marks for ${r.name}`}
                      value={r.marks ?? ''}
                      disabled={disabled || r.absent}
                      onChange={(e) => edit(i, { marks: e.target.value === '' ? null : Number(e.target.value) })}
                      className="w-24 rounded-lg border border-slate-300 px-2 py-1 text-sm disabled:bg-slate-50"
                    />
                  </td>
                  <td className="px-4 py-2">
                    <input type="checkbox" aria-label={`${r.name} was absent`} checked={r.absent} disabled={disabled} onChange={(e) => edit(i, { absent: e.target.checked })} className="h-4 w-4 accent-emerald-600" />
                  </td>
                  <td className="px-4 py-2">
                    <input
                      aria-label={`Remarks for ${r.name}`}
                      value={r.remarks ?? ''}
                      disabled={disabled}
                      maxLength={255}
                      placeholder="Good work"
                      onChange={(e) => edit(i, { remarks: e.target.value })}
                      className="w-full min-w-[12rem] rounded-lg border border-slate-300 px-2 py-1 text-sm disabled:bg-slate-50"
                    />
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </TableCard>
    </div>
  );
}
