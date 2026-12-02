import { useEffect, useState } from 'react';
import { BellRing, Loader2, Send } from 'lucide-react';
import educationService from '../../services/educationService';
import { Card, inputClass, TableCard } from '../common/Card';
import { Pagination } from '../common/DataTableControls';
import { TableSkeletonRows } from '../common/Skeleton';
import { EmptyState, ErrorBanner, READ_ONLY_TITLE } from '../crm/CrmUi';
import { useCrmQuery } from '../crm/crmHooks';
import { describeApiError } from '../../utils/apiError';
import type { AlertConfig, AlertSettings, AlertType } from '../../types/education';

const ALERTS: Array<{ type: AlertType; title: string; hint: string }> = [
  { type: 'absent', title: 'Absent alert', hint: 'When attendance is saved, each parent of a student marked absent gets a WhatsApp — once per day.' },
  { type: 'fee_reminder', title: 'Fee reminder', hint: 'Every morning: before the due date, on it, and after it while the fee is still unpaid.' },
  { type: 'fee_paid', title: 'Fee paid receipt', hint: 'When you record a payment: the amount, the fee and the balance left.' },
  { type: 'test_result', title: 'Test result', hint: 'When you press “Send results to parents” on a test.' },
  { type: 'exam_reminder', title: 'Test reminder', hint: 'Every morning: to the parents of a class or batch that has a test coming up.' },
  { type: 'attendance_report', title: 'Attendance report', hint: 'Automatic report to parents: attendance and tests of the week (Monday), month (1st) or quarter.' },
];

const TYPE_LABELS: Record<string, string> = {
  absent: 'Absent', late: 'Late', fee_reminder: 'Fee reminder', fee_paid: 'Fee paid', test_result: 'Test result',
  attendance_report: 'Report', announcement: 'Announcement', exam_reminder: 'Test reminder',
};

const daysAgo = (n: number) => new Date(Date.now() - n * 86_400_000).toISOString().slice(0, 10);
const btn = 'flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60';

/**
 * Parent alerts (2026-10-19): which WhatsApp messages go to parents automatically, their text, a manual
 * "send report now", and the log of every message sent from Education (alerts, results, announcements).
 */
export default function AlertsTab({
  accountKey,
  canManage,
  readOnly,
  onToast,
}: {
  accountKey: number | null;
  canManage: boolean;
  readOnly: boolean;
  onToast: (message: string) => void;
}) {
  const settingsQuery = useCrmQuery(`alert-settings:${accountKey ?? 'own'}`, () => educationService.alertSettings(), 'Failed to load the alert settings.');
  const [draft, setDraft] = useState<AlertSettings | null>(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (settingsQuery.data) setDraft(settingsQuery.data.data);
  }, [settingsQuery.data]);

  const set = (type: AlertType, patch: Partial<AlertConfig>) => setDraft((d) => (d ? { ...d, [type]: { ...d[type], ...patch } } : d));
  const disabled = !canManage || readOnly;

  const save = () => {
    if (!draft || saving) return;
    // The server refuses a blank message (string, min 5) for every alert type it receives.
    const blank = ALERTS.find(({ type }) => draft[type] && (draft[type].message ?? '').trim() === '');
    if (blank) {
      setError(`Enter the ${blank.title.toLowerCase()} message.`);
      return;
    }
    setSaving(true);
    setError(null);
    educationService
      .saveAlertSettings(draft)
      .then((res) => { setDraft(res.data); onToast(res.message); })
      .catch((err: unknown) => setError(describeApiError(err, 'Failed to save the alert settings.').message))
      .finally(() => setSaving(false));
  };

  const placeholders = settingsQuery.data?.placeholders;
  const isMeta = settingsQuery.data?.engine_type === 'meta';

  return (
    <div className="space-y-6" data-testid="alerts-tab">
      {settingsQuery.error && <ErrorBanner message={settingsQuery.error} />}
      {isMeta && (
        <p className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
          Your number is on the official Meta API: a plain message reaches only a parent who wrote to you in the last 24 hours. Connect a number by QR scan for alerts to every parent.
        </p>
      )}

      {draft === null ? (
        settingsQuery.isLoading ? <p className="text-sm text-slate-500">Loading…</p> : null
      ) : (
        <div className="grid gap-4 lg:grid-cols-2">
          {ALERTS.map(({ type, title, hint }) => {
            const cfg = draft[type];
            return (
              <Card key={type} className={cfg.enabled ? 'ring-1 ring-emerald-200' : ''}>
                <div className="flex items-start justify-between gap-3">
                  <div>
                    <h3 className="text-sm font-semibold text-slate-900">{title}</h3>
                    <p className="mt-0.5 text-xs text-slate-500">{hint}</p>
                  </div>
                  <label className="flex shrink-0 items-center gap-2 text-sm font-medium text-slate-700">
                    <input type="checkbox" role="switch" aria-label={`${title} on`} className="h-4 w-4 accent-emerald-600" checked={cfg.enabled} disabled={disabled} onChange={(e) => set(type, { enabled: e.target.checked })} />
                    {cfg.enabled ? 'On' : 'Off'}
                  </label>
                </div>

                {type === 'absent' && (
                  <label className="mt-3 flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" className="h-4 w-4 accent-emerald-600" checked={!!cfg.include_late} disabled={disabled} onChange={(e) => set(type, { include_late: e.target.checked })} />
                    Also when a student is marked late
                  </label>
                )}
                {type === 'fee_reminder' && (
                  <div className="mt-3 grid grid-cols-3 gap-3 text-xs font-medium text-slate-600">
                    <label>
                      Days before
                      <input type="number" min={0} max={30} className={inputClass} value={cfg.days_before ?? 0} disabled={disabled} onChange={(e) => set(type, { days_before: Number(e.target.value) })} />
                    </label>
                    <label className="flex items-end gap-2 pb-2 text-sm font-normal text-slate-700">
                      <input type="checkbox" className="h-4 w-4 accent-emerald-600" checked={!!cfg.on_due_date} disabled={disabled} onChange={(e) => set(type, { on_due_date: e.target.checked })} />
                      On due date
                    </label>
                    <label>
                      Days overdue
                      <input type="number" min={0} max={60} className={inputClass} value={cfg.overdue_after_days ?? 0} disabled={disabled} onChange={(e) => set(type, { overdue_after_days: Number(e.target.value) })} />
                    </label>
                  </div>
                )}
                {type === 'exam_reminder' && (
                  <label className="mt-3 block max-w-[10rem] text-xs font-medium text-slate-600">
                    Days before the test
                    <input type="number" min={0} max={7} className={inputClass} value={cfg.days_before ?? 1} disabled={disabled} aria-label="Days before the test" onChange={(e) => set(type, { days_before: Number(e.target.value) })} />
                  </label>
                )}
                {type === 'attendance_report' && (
                  <div className="mt-3 flex flex-wrap gap-4 text-sm text-slate-700">
                    {(['weekly', 'monthly', 'quarterly'] as const).map((p) => (
                      <label key={p} className="flex items-center gap-2">
                        <input type="checkbox" className="h-4 w-4 accent-emerald-600" checked={!!cfg[p]} disabled={disabled} onChange={(e) => set(type, { [p]: e.target.checked })} />
                        {p.charAt(0).toUpperCase() + p.slice(1)}
                      </label>
                    ))}
                  </div>
                )}

                <label className="mt-3 block text-xs font-medium text-slate-600">
                  Message <span className="text-red-500">*</span>
                  <textarea className={`${inputClass} min-h-[72px]`} value={cfg.message} maxLength={1000} disabled={disabled} aria-label={`${title} message`} onChange={(e) => set(type, { message: e.target.value })} />
                </label>
                {placeholders?.[type] && (
                  <p className="mt-1 text-xs text-slate-500">
                    You can use: {placeholders[type].map((p) => `{${p}}`).join(' ')}
                  </p>
                )}
              </Card>
            );
          })}
        </div>
      )}

      {canManage && draft && (
        <div className="flex items-center justify-end gap-3">
          {error && <p className="text-sm text-red-600" role="alert">{error}</p>}
          <button type="button" onClick={save} disabled={disabled || saving} title={readOnly ? READ_ONLY_TITLE : undefined} className={btn}>
            {saving && <Loader2 className="h-4 w-4 animate-spin" />}
            Save alert settings
          </button>
        </div>
      )}

      {canManage && <ReportNow readOnly={readOnly} onToast={onToast} />}

      <AlertLog accountKey={accountKey} />
    </div>
  );
}

function ReportNow({ readOnly, onToast }: { readOnly: boolean; onToast: (message: string) => void }) {
  const [from, setFrom] = useState(daysAgo(7));
  const [to, setTo] = useState(daysAgo(1));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const send = () => {
    if (busy) return;
    if (!from || !to) {
      setError('Choose the From and To dates.');
      return;
    }
    if (!window.confirm(`Send the attendance and test report for ${from} to ${to} to every parent on WhatsApp?`)) return;
    setBusy(true);
    setError(null);
    educationService
      .sendReportNow(from, to)
      .then((res) => onToast(res.message))
      .catch((err: unknown) => setError(describeApiError(err, 'Could not send the report.').message))
      .finally(() => setBusy(false));
  };

  return (
    <Card>
      <div className="flex flex-wrap items-end gap-3">
        <div className="mr-auto">
          <h3 className="flex items-center gap-2 text-sm font-semibold text-slate-900">
            <BellRing className="h-4 w-4 text-emerald-600" /> Send a report now
          </h3>
          <p className="mt-0.5 text-xs text-slate-500">Attendance and tests for any period, to every parent — e.g. before a parents’ meeting.</p>
        </div>
        <label className="text-xs font-medium text-slate-600">
          From <span className="text-red-500">*</span>
          <input type="date" className={inputClass} value={from} max={to} required onChange={(e) => setFrom(e.target.value)} />
        </label>
        <label className="text-xs font-medium text-slate-600">
          To <span className="text-red-500">*</span>
          <input type="date" className={inputClass} value={to} min={from} required max={daysAgo(0)} onChange={(e) => setTo(e.target.value)} />
        </label>
        <button type="button" onClick={send} disabled={busy || readOnly} className={btn}>
          {busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <Send className="h-4 w-4" />}
          Send report
        </button>
      </div>
      {error && <p className="mt-2 text-sm text-red-600" role="alert">{error}</p>}
    </Card>
  );
}

function AlertLog({ accountKey }: { accountKey: number | null }) {
  const [type, setType] = useState('');
  const [status, setStatus] = useState('');
  const [page, setPage] = useState(1);
  const query = useCrmQuery(JSON.stringify({ a: accountKey, type, status, page }), () => educationService.listAlerts({ type, status }, page, 20), 'Failed to load the alert log.');
  const rows = query.data?.data ?? [];

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center gap-3">
        <h3 className="mr-auto text-sm font-semibold text-slate-900">Messages sent to parents</h3>
        <select aria-label="Filter by alert type" value={type} onChange={(e) => { setType(e.target.value); setPage(1); }} className="rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-700">
          <option value="">All types</option>
          {Object.entries(TYPE_LABELS).map(([k, v]) => (
            <option key={k} value={k}>{v}</option>
          ))}
        </select>
        <select aria-label="Filter by status" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} className="rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-700">
          <option value="">All statuses</option>
          <option value="sent">Sent</option>
          <option value="failed">Failed</option>
        </select>
      </div>
      {query.error && <ErrorBanner message={query.error} />}
      <TableCard>
        <table className="min-w-full divide-y divide-slate-200 text-sm" data-testid="alert-log">
          <thead className="bg-slate-50">
            <tr>
              {['When', 'Type', 'Student', 'To', 'Message', 'Status'].map((h) => (
                <th key={h} className="px-4 py-3 text-left font-medium text-slate-600">{h}</th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {query.isLoading ? (
              <TableSkeletonRows columns={6} />
            ) : rows.length === 0 ? (
              <tr>
                <td colSpan={6}>
                  <EmptyState title="No messages yet." hint="Switch an alert on above — every message sent to a parent shows here." />
                </td>
              </tr>
            ) : (
              rows.map((r) => (
                <tr key={r.id}>
                  <td className="whitespace-nowrap px-4 py-3 text-slate-500">{new Date(r.created_at).toLocaleString()}</td>
                  <td className="whitespace-nowrap px-4 py-3 text-slate-700">{TYPE_LABELS[r.type] ?? r.type}</td>
                  <td className="px-4 py-3 text-slate-700">{r.student_name ?? '—'}</td>
                  <td className="whitespace-nowrap px-4 py-3 text-slate-700">
                    {r.guardian_name ?? ''}
                    <span className="block text-xs text-slate-500">{r.phone_number}</span>
                  </td>
                  <td className="max-w-md px-4 py-3 text-slate-700"><span className="line-clamp-2">{r.message_preview}</span></td>
                  <td className="px-4 py-3">
                    {r.status === 'sent' ? (
                      <span className="rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700">Sent</span>
                    ) : r.status === 'failed' ? (
                      <span className="rounded-full bg-red-50 px-2 py-0.5 text-xs font-medium text-red-700" title={r.error ?? undefined}>Failed</span>
                    ) : (
                      <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-600">Sending</span>
                    )}
                    {r.status === 'failed' && r.error && <span className="mt-0.5 block text-xs text-red-600">{r.error}</span>}
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
        <Pagination page={page} lastPage={query.data?.last_page ?? 1} total={query.data?.total ?? 0} perPage={20} onPageChange={setPage} />
      </TableCard>
    </div>
  );
}
