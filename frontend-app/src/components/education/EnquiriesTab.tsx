import { useState, type FormEvent } from 'react';
import { GraduationCap, Loader2, Plus } from 'lucide-react';
import educationService from '../../services/educationService';
import { inputClass, TableCard } from '../common/Card';
import { ExportMenu } from '../common/ImportExport';
import { Pagination } from '../common/DataTableControls';
import { TableSkeletonRows } from '../common/Skeleton';
import { EmptyState, ErrorBanner, READ_ONLY_TITLE } from '../crm/CrmUi';
import { useCrmQuery } from '../crm/crmHooks';
import { describeApiError } from '../../utils/apiError';
import type { EducationEnquiry, EducationGroup, EnquiryStatus } from '../../types/education';
import type { InstitutionWords } from './institutionWords';

const STATUS: Record<EnquiryStatus, { label: string; cls: string }> = {
  new: { label: 'New', cls: 'bg-sky-50 text-sky-700' },
  contacted: { label: 'Contacted', cls: 'bg-amber-50 text-amber-700' },
  converted: { label: 'Admitted', cls: 'bg-emerald-50 text-emerald-700' },
  not_converted: { label: 'Closed', cls: 'bg-slate-100 text-slate-600' },
};

const btn = 'flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60';
const small = 'rounded-md border border-slate-200 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50';
const today = () => new Date().toISOString().slice(0, 10);

/**
 * Education → Enquiries (2026-12-02): admission enquiries from the public form (shared link) and ones
 * typed in by staff, with follow-up status and "Admit" (enquiry → student, the parent as guardian).
 */
export default function EnquiriesTab({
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
  const [status, setStatus] = useState<EnquiryStatus | ''>('');
  const [page, setPage] = useState(1);
  const [adding, setAdding] = useState(false);
  const [admitting, setAdmitting] = useState<EducationEnquiry | null>(null);
  const [busy, setBusy] = useState<number | null>(null);
  const [error, setError] = useState<string | null>(null);
  const query = useCrmQuery(JSON.stringify({ e: accountKey, status, page }), () => educationService.listEnquiries(status, page, 20), 'Failed to load the enquiries.');
  const rows = query.data?.data ?? [];
  const disabled = !canManage || readOnly;
  const activeGroups = groups.filter((g) => g.status === 'active');

  const setRowStatus = (row: EducationEnquiry, next: 'contacted' | 'not_converted') => {
    const reason = next === 'not_converted' ? window.prompt('Why is this enquiry closed? (optional)') ?? undefined : undefined;
    setBusy(row.id);
    setError(null);
    educationService
      .setEnquiryStatus(row.id, next, reason || undefined)
      .then((res) => { onToast(res.message); query.reload(); })
      .catch((e: unknown) => setError(describeApiError(e, 'Could not update the enquiry.').message))
      .finally(() => setBusy(null));
  };

  return (
    <div className="space-y-3" data-testid="enquiries-tab">
      <div className="flex flex-wrap items-center gap-3">
        <div className="mr-auto">
          <h3 className="text-sm font-semibold text-slate-900">Admission enquiries</h3>
          <p className="text-xs text-slate-500">From your enquiry form link (Settings) and walk-ins. Admit turns an enquiry into a student.</p>
        </div>
        <select aria-label="Filter by status" value={status} onChange={(e) => { setStatus(e.target.value as EnquiryStatus | ''); setPage(1); }} className="rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-700">
          <option value="">All</option>
          {(Object.keys(STATUS) as EnquiryStatus[]).map((s) => (
            <option key={s} value={s}>{STATUS[s].label}</option>
          ))}
        </select>
        <ExportMenu path="/industry/education/enquiries/export" params={{ status }} />
        {canManage && (
          <button type="button" className={btn} disabled={disabled} title={readOnly ? READ_ONLY_TITLE : undefined} onClick={() => setAdding(true)}>
            <Plus className="h-4 w-4" /> Add enquiry
          </button>
        )}
      </div>
      {(query.error || error) && <ErrorBanner message={(error ?? query.error) as string} />}

      <TableCard>
        <table className="min-w-full divide-y divide-slate-200 text-sm">
          <thead className="bg-slate-50">
            <tr>
              {['When', 'Student', 'Parent', words.group, 'Message', 'Status', ''].map((h, i) => (
                <th key={`${h}-${i}`} className="px-4 py-3 text-left font-medium text-slate-600">{h}</th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {query.isLoading ? (
              <TableSkeletonRows columns={7} />
            ) : rows.length === 0 ? (
              <tr>
                <td colSpan={7}>
                  <EmptyState title="No enquiries yet." hint="Share your enquiry form link from Settings, or add a walk-in enquiry." />
                </td>
              </tr>
            ) : (
              rows.map((r) => (
                <tr key={r.id}>
                  <td className="whitespace-nowrap px-4 py-3 text-slate-500">{r.created_at ? new Date(r.created_at).toLocaleDateString() : '—'}</td>
                  <td className="px-4 py-3 font-medium text-slate-900">{r.student_name ?? '—'}</td>
                  <td className="whitespace-nowrap px-4 py-3 text-slate-700">
                    {r.parent_name ?? '—'}
                    <span className="block text-xs text-slate-500">{r.phone_number}</span>
                  </td>
                  <td className="px-4 py-3 text-slate-700">{r.group_name ?? '—'}</td>
                  <td className="max-w-xs px-4 py-3 text-slate-700"><span className="line-clamp-2">{r.message ?? ''}</span></td>
                  <td className="px-4 py-3">
                    <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${STATUS[r.status].cls}`}>{STATUS[r.status].label}</span>
                    {r.status === 'not_converted' && r.not_converted_reason && <span className="mt-0.5 block text-xs text-slate-500">{r.not_converted_reason}</span>}
                  </td>
                  <td className="whitespace-nowrap px-4 py-3 text-right">
                    {canManage && r.status !== 'converted' && (
                      <div className="flex justify-end gap-2">
                        {r.status === 'new' && (
                          <button type="button" className={small} disabled={disabled || busy === r.id} onClick={() => setRowStatus(r, 'contacted')}>Contacted</button>
                        )}
                        {r.status !== 'not_converted' && (
                          <button type="button" className={small} disabled={disabled || busy === r.id} onClick={() => setRowStatus(r, 'not_converted')}>Close</button>
                        )}
                        <button type="button" className={`${small} border-emerald-300 text-emerald-700`} disabled={disabled} onClick={() => setAdmitting(r)}>Admit</button>
                      </div>
                    )}
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
        <Pagination page={page} lastPage={query.data?.last_page ?? 1} total={query.data?.total ?? 0} perPage={20} onPageChange={setPage} />
      </TableCard>

      {adding && (
        <AddEnquiryModal groups={activeGroups} words={words} onClose={() => setAdding(false)} onSaved={(m) => { setAdding(false); onToast(m); query.reload(); }} />
      )}
      {admitting && (
        <AdmitModal enquiry={admitting} groups={activeGroups} words={words} onClose={() => setAdmitting(null)} onSaved={(m) => { setAdmitting(null); onToast(m); query.reload(); }} />
      )}
    </div>
  );
}

function Modal({ title, children, onClose }: { title: string; children: React.ReactNode; onClose: () => void }) {
  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true" aria-label={title}>
      <div className="w-full max-w-lg rounded-xl bg-white p-6 shadow-xl">
        <div className="mb-4 flex items-center justify-between">
          <h2 className="text-base font-semibold text-slate-900">{title}</h2>
          <button type="button" onClick={onClose} className="text-sm text-slate-500 hover:text-slate-700">Cancel</button>
        </div>
        {children}
      </div>
    </div>
  );
}

function AddEnquiryModal({ groups, words, onClose, onSaved }: { groups: EducationGroup[]; words: InstitutionWords; onClose: () => void; onSaved: (m: string) => void }) {
  const [f, setF] = useState({ student_name: '', parent_name: '', phone_number: '', group_id: '', message: '' });
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const submit = (e: FormEvent) => {
    e.preventDefault();
    setSaving(true);
    setError(null);
    educationService
      .createEnquiry({ student_name: f.student_name.trim(), parent_name: f.parent_name.trim(), phone_number: f.phone_number.trim(), group_id: f.group_id ? Number(f.group_id) : null, message: f.message.trim() || null })
      .then((res) => onSaved(res.message))
      .catch((err: unknown) => setError(describeApiError(err, 'Could not add the enquiry.').message))
      .finally(() => setSaving(false));
  };

  return (
    <Modal title="Add enquiry" onClose={onClose}>
      <form onSubmit={submit} className="space-y-3">
        <EnquiryFields f={f} setF={setF} groups={groups} words={words} />
        {error && <p className="text-sm text-red-600" role="alert">{error}</p>}
        <div className="flex justify-end">
          <button type="submit" className={btn} disabled={saving}>{saving && <Loader2 className="h-4 w-4 animate-spin" />} Add enquiry</button>
        </div>
      </form>
    </Modal>
  );
}

/** The enquiry fields, shared by staff's "Add enquiry" and the public form. */
export function EnquiryFields({
  f,
  setF,
  groups,
  words,
}: {
  f: { student_name: string; parent_name: string; phone_number: string; group_id: string; message: string };
  setF: (next: { student_name: string; parent_name: string; phone_number: string; group_id: string; message: string }) => void;
  groups: Array<{ id: number; name: string }>;
  words: InstitutionWords;
}) {
  return (
    <>
      <label className="block text-xs font-medium text-slate-600">
        Student’s name <span className="text-red-500">*</span>
        <input className={inputClass} required maxLength={120} value={f.student_name} onChange={(e) => setF({ ...f, student_name: e.target.value })} aria-label="Student’s name" />
      </label>
      <div className="grid gap-3 sm:grid-cols-2">
        <label className="block text-xs font-medium text-slate-600">
          Parent’s name <span className="text-red-500">*</span>
          <input className={inputClass} required maxLength={120} value={f.parent_name} onChange={(e) => setF({ ...f, parent_name: e.target.value })} aria-label="Parent’s name" />
        </label>
        <label className="block text-xs font-medium text-slate-600">
          Parent’s WhatsApp number <span className="text-red-500">*</span>
          <input className={inputClass} required type="tel" maxLength={30} value={f.phone_number} onChange={(e) => setF({ ...f, phone_number: e.target.value })} aria-label="Parent’s WhatsApp number" />
        </label>
      </div>
      {groups.length > 0 && (
        <label className="block text-xs font-medium text-slate-600">
          {words.group} wanted
          <select className={inputClass} value={f.group_id} onChange={(e) => setF({ ...f, group_id: e.target.value })} aria-label={`${words.group} wanted`}>
            <option value="">Not sure yet</option>
            {groups.map((g) => (
              <option key={g.id} value={g.id}>{g.name}</option>
            ))}
          </select>
        </label>
      )}
      <label className="block text-xs font-medium text-slate-600">
        Message
        <textarea className={inputClass} rows={2} maxLength={1000} value={f.message} onChange={(e) => setF({ ...f, message: e.target.value })} aria-label="Message" />
      </label>
    </>
  );
}

function AdmitModal({ enquiry, groups, words, onClose, onSaved }: { enquiry: EducationEnquiry; groups: EducationGroup[]; words: InstitutionWords; onClose: () => void; onSaved: (m: string) => void }) {
  const [phone, setPhone] = useState('');
  const [admissionNumber, setAdmissionNumber] = useState('');
  const [date, setDate] = useState(today());
  const [groupId, setGroupId] = useState(enquiry.group_id ? String(enquiry.group_id) : '');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const submit = (e: FormEvent) => {
    e.preventDefault();
    setSaving(true);
    setError(null);
    educationService
      .admitEnquiry(enquiry.id, { student_phone: phone.trim(), admission_number: admissionNumber.trim() || null, admission_date: date || null, group_ids: groupId ? [Number(groupId)] : [] })
      .then((res) => onSaved(res.message))
      .catch((err: unknown) => setError(describeApiError(err, 'Could not admit the student.').message))
      .finally(() => setSaving(false));
  };

  return (
    <Modal title={`Admit ${enquiry.student_name ?? 'student'}`} onClose={onClose}>
      <form onSubmit={submit} className="space-y-3">
        <p className="text-sm text-slate-600">
          {enquiry.parent_name} ({enquiry.phone_number}) becomes the student’s parent, and gets fee, attendance and test messages.
        </p>
        <label className="block text-xs font-medium text-slate-600">
          Student’s mobile number <span className="text-red-500">*</span>
          <input className={inputClass} required type="tel" maxLength={30} value={phone} onChange={(e) => setPhone(e.target.value)} aria-label="Student’s mobile number" />
          <span className="mt-1 block text-[11px] font-normal text-slate-400">The student’s own number, or the other parent’s — not the enquiring parent’s.</span>
        </label>
        <div className="grid gap-3 sm:grid-cols-2">
          <label className="block text-xs font-medium text-slate-600">
            Admission number
            <input className={inputClass} maxLength={50} value={admissionNumber} onChange={(e) => setAdmissionNumber(e.target.value)} aria-label="Admission number" />
          </label>
          <label className="block text-xs font-medium text-slate-600">
            Admission date
            <input className={inputClass} type="date" value={date} onChange={(e) => setDate(e.target.value)} aria-label="Admission date" />
          </label>
        </div>
        <label className="block text-xs font-medium text-slate-600">
          {words.group}
          <select className={inputClass} value={groupId} onChange={(e) => setGroupId(e.target.value)} aria-label={words.group}>
            <option value="">None for now</option>
            {groups.map((g) => (
              <option key={g.id} value={g.id}>{g.name}</option>
            ))}
          </select>
        </label>
        {error && <p className="text-sm text-red-600" role="alert">{error}</p>}
        <div className="flex justify-end">
          <button type="submit" className={btn} disabled={saving}>
            {saving ? <Loader2 className="h-4 w-4 animate-spin" /> : <GraduationCap className="h-4 w-4" />} Admit student
          </button>
        </div>
      </form>
    </Modal>
  );
}
