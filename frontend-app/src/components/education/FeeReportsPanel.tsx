import { useEffect, useState } from 'react';
import { inputClass } from '../common/Card';
import { ExportMenu } from '../common/ImportExport';
import { METHOD_LABELS } from './feeUtils';
import { PAYMENT_METHODS, type PaymentMethod } from '../../types/education';
import educationService from '../../services/educationService';

/** The "fees due" export's statuses (an unpaid charge that is not yet due is "pending" there). */
const DUE_STATUSES = [
  ['pending', 'Pending (not yet due)'],
  ['partially_paid', 'Partially paid'],
  ['overdue', 'Overdue'],
  ['paid', 'Paid'],
] as const;

const select = 'rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-700';

/**
 * 2026-12-02 — fee downloads for the whole school, next to the fee lists:
 *   Fees due  — one row per active charge: student, fee, due date, amount, paid, outstanding, status.
 *   Payments  — every payment recorded, with the date range and method chosen here.
 * Reading only (view-education); the numbers are the server's, exactly as on each student's fee screen.
 */
export default function FeeReportsPanel() {
  const [status, setStatus] = useState('');
  const [groupId, setGroupId] = useState('');
  const [classes, setClasses] = useState<Array<{ id: number; name: string }>>([]);
  useEffect(() => {
    let live = true;
    // The class picker is a convenience: without it the export still covers the whole school.
    educationService.listGroups({}, 1, 100)
      .then((res) => { if (live) setClasses(res.data.filter((g) => g.status !== 'archived').map((g) => ({ id: g.id, name: g.name }))); })
      .catch(() => undefined);
    return () => { live = false; };
  }, []);
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [method, setMethod] = useState<PaymentMethod | ''>('');
  const badRange = from !== '' && to !== '' && to < from;

  return (
    <section className="rounded-xl border border-slate-200 bg-white p-4" data-testid="fee-reports">
      <h3 className="text-sm font-semibold text-slate-900">Fee reports</h3>
      <p className="text-xs text-slate-500">Download for the whole school as CSV or Excel.</p>

      <div className="mt-3 flex flex-wrap items-end gap-3 border-b border-slate-100 pb-3">
        <p className="w-full text-xs font-medium text-slate-700 sm:w-40 sm:self-center">Fees due</p>
        <label className="text-xs font-medium text-slate-600">
          Status
          <select aria-label="Fees due status" value={status} onChange={(e) => setStatus(e.target.value)} className={`${select} mt-1 block`}>
            <option value="">All (not cancelled)</option>
            {DUE_STATUSES.map(([value, label]) => (
              <option key={value} value={value}>{label}</option>
            ))}
          </select>
        </label>
        <label className="text-xs font-medium text-slate-600">
          Class
          <select aria-label="Fees due class" value={groupId} onChange={(e) => setGroupId(e.target.value)} className={`${select} mt-1 block`}>
            <option value="">All classes</option>
            {classes.map((c) => (
              <option key={c.id} value={c.id}>{c.name}</option>
            ))}
          </select>
        </label>
        <ExportMenu path="/industry/education/fee-dues/export" params={{ status, group_id: groupId }} label="Export fees due" />
      </div>

      <div className="mt-3 flex flex-wrap items-end gap-3">
        <p className="w-full text-xs font-medium text-slate-700 sm:w-40 sm:self-center">Payments received</p>
        <label className="text-xs font-medium text-slate-600">
          From
          <input type="date" className={inputClass} value={from} onChange={(e) => setFrom(e.target.value)} aria-label="Payments from" />
        </label>
        <label className="text-xs font-medium text-slate-600">
          To
          <input type="date" className={inputClass} value={to} onChange={(e) => setTo(e.target.value)} aria-label="Payments to" />
        </label>
        <label className="text-xs font-medium text-slate-600">
          Method
          <select aria-label="Payment method" value={method} onChange={(e) => setMethod(e.target.value as PaymentMethod | '')} className={`${select} mt-1 block`}>
            <option value="">All methods</option>
            {PAYMENT_METHODS.map((m) => (
              <option key={m} value={m}>{METHOD_LABELS[m]}</option>
            ))}
          </select>
        </label>
        <ExportMenu path="/industry/education/fee-payments/export" params={{ from, to, payment_method: method }} label="Export payments" disabled={badRange} />
        {badRange && <p className="w-full text-xs text-red-600" role="alert">The “to” date must be on or after the “from” date.</p>}
      </div>
    </section>
  );
}
