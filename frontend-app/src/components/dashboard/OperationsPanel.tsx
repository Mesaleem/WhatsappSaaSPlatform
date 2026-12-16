import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import api from '../../core/api/axiosInstance';

type Checks = Record<string, boolean>;
const control = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs disabled:opacity-50';
const card = 'rounded-xl border border-slate-200 bg-white p-4 text-sm';

export function SetupChecklist({ whatsapp, social, ads }: { whatsapp: boolean; social: boolean; ads: boolean }) {
  const [checks, setChecks] = useState<Checks>({});
  useEffect(() => {
    if (!whatsapp && !social) return;
    let active = true;
    async function load() {
      const result = await api.get<{ checks: Checks }>('/dashboard/setup');
      if (active) setChecks(result.data.checks ?? {});
    }
    void load().catch(() => setChecks({}));
    return () => { active = false; };
  }, [whatsapp, social]);
  const items = Object.keys(checks).filter(k => k === 'WhatsApp' ? whatsapp : social && (k !== 'Ad account' || ads));
  const done = items.filter(key => checks[key]).length;
  if (done === items.length) return null;
  return <section className={card}>
    <strong>Set up your business</strong> <span className="text-xs text-slate-500">{done} of {items.length} connected</span>
    <div className="mt-2 flex flex-wrap gap-3">{items.map(k => checks[k]
      ? <span key={k} className="text-emerald-700">✓ {k}</span>
      : <Link key={k} className="font-medium text-blue-700 underline" to={k === 'WhatsApp' ? '/settings/whatsapp' : '/social/accounts'}>Connect {k}</Link>)}</div>
  </section>;
}

interface Client {
  id: number; company: string; pending: string[]; paid: number; commission: number;
  cost: number | null; margin: number | null; failures: Record<string, number>;
}
interface Report {
  clients: { data: Client[]; current_page: number; last_page: number };
  month: string; errors: Record<string, number>; heartbeat: number | null;
  backup: { state: string; modified?: string };
  pending: { id: number; agent: string; customer: string; amount: string; currency: string; invoice: number }[];
}
const money = (n: number) => Number(n).toLocaleString('en-IN', { style: 'currency', currency: 'INR' });
const label = (name: string) => name.replaceAll('_', ' ');

export default function OperationsPanel() {
  const [open, setOpen] = useState(false);
  const [report, setReport] = useState<Report>();
  const [error, setError] = useState('');
  const [query, setQuery] = useState({ page: 1, month: '', search: '' });
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    if (!open) return;
    let active = true;
    setReport(undefined);
    setError('');
    const timer = setTimeout(() => {
      api.get<Report>('/admin/operations', { params: { ...query, month: query.month || undefined } })
        .then(res => { if (active) setReport(res.data); })
        .catch(() => { if (active) setError('Could not load operations. Please refresh.'); });
    }, 250);
    return () => { active = false; clearTimeout(timer); };
  }, [open, query]);
  async function save(action: () => Promise<unknown>) {
    if (busy) return;
    setBusy(true);
    try { await action(); setQuery(q => ({ ...q })); }
    catch { setError('Change not saved. Check the entry and refresh the report.'); }
    finally { setBusy(false); }
  }
  function cost(c: Client) {
    const value = window.prompt('Operating cost in INR for ' + c.company + ' in ' + report?.month + ', excluding commission', String(c.cost ?? ''));
    if (value === null) return;
    if (!/^\d{1,12}(\.\d{1,2})?$/.test(value.trim())) return setError('Enter an amount with up to two decimal places.');
    void save(() => api.put('/admin/operations/costs/' + c.id, { month: report?.month, amount: value.trim() }));
  }
  function review(id: number, decision: 'confirmed' | 'rejected') {
    const note = window.prompt('Mark commission #' + id + ' as ' + decision + '? Enter the verification reason. This decision is final.');
    if (!note?.trim()) return;
    void save(() => api.post('/admin/operations/commissions/' + id, { decision, note }));
  }
  return <details className={card} onToggle={e => setOpen(e.currentTarget.open)}>
    <summary className="cursor-pointer font-semibold">Operations · System health, client margins and commission review</summary>
    {open && <div className="mt-4 space-y-4">
      <div className="flex flex-wrap gap-2">
        <input className={control} aria-label="Report month" type="month" value={query.month || report?.month || ''} onChange={e => setQuery({ ...query, page: 1, month: e.target.value })} />
        <input className={control} placeholder="Find a business" aria-label="Find a business" value={query.search} maxLength={100} onChange={e => setQuery({ ...query, page: 1, search: e.target.value })} />
        <button className={control} onClick={() => setQuery({ ...query })}>Refresh report</button>
      </div>
      {error && <p role="alert" className="text-red-700">{error}</p>}
      {!report && !error && <p>Loading operations…</p>}
      {report && <>
        <div className="flex flex-wrap gap-4 rounded-lg bg-slate-50 p-3">
          <span className={report.heartbeat === null || report.heartbeat > 180 ? 'text-red-700' : 'text-emerald-700'}>Scheduler · {report.heartbeat === null ? 'No heartbeat' : report.heartbeat + 's ago'}</span>
          <span>Backup file · {report.backup.state} {report.backup.modified && new Date(report.backup.modified).toLocaleString()}</span>
        </div>
        <div className="flex flex-wrap gap-3 text-xs"><strong>Platform failures · 24h</strong>
          {Object.entries(report.errors).map(([key, n]) => <span key={key} className={n ? 'text-red-700' : ''}>{label(key)} {n}{key === 'queued_failures' ? ' (all retained)' : ''}</span>)}
        </div>
        <div className="overflow-x-auto"><table className="w-full whitespace-nowrap text-left text-xs [&_td]:p-2 [&_th]:p-2">
          <thead><tr>{['Business', 'Setup pending', 'Failures · 24h', 'Paid', 'Commission', 'Costs', 'Est. margin'].map(k => <th key={k}>{k}</th>)}</tr></thead>
          <tbody>{report.clients.data.map(c => <tr key={c.id} className="border-t border-slate-100">
            <td>{c.company}</td><td>{c.pending.join(', ') || '—'}</td>
            <td>{Object.entries(c.failures).filter(([, n]) => Number(n)).map(([k,n]) => label(k) + ' ' + n).join(', ') || '—'}</td>
            <td>{money(c.paid)}</td><td>{money(c.commission)}</td>
            <td><button disabled={busy} className="text-blue-700 underline" onClick={() => cost(c)}>{c.cost === null ? 'Add cost' : money(c.cost)}</button></td>
            <td>{c.margin === null ? '—' : money(c.margin)}</td>
          </tr>)}</tbody>
        </table></div>
        {!report.clients.data.length && <p>No matching clients.</p>}
        <p className="text-xs text-slate-500">Monthly estimate uses paid INR invoices (IST), less confirmed commission and entered costs. Enter zero if there are no costs.</p>
        <div className="flex items-center gap-3">
          <button className={control} disabled={query.page <= 1} onClick={() => setQuery({ ...query, page: query.page - 1 })}>Previous</button>
          {query.page} / {report.clients.last_page}
          <button className={control} disabled={query.page >= report.clients.last_page} onClick={() => setQuery({ ...query, page: query.page + 1 })}>Next</button>
        </div>
        <strong>Pending commission review · Oldest 20 across all months</strong>
        {!report.pending.length && <p>All caught up.</p>}
        {report.pending.map(row => <div key={row.id} className="flex flex-wrap items-center gap-2">
          <span className="flex-1">{row.agent} · {row.customer} · Invoice #{row.invoice} · {row.currency} {row.amount}</span>
          <button className={control} disabled={busy} onClick={() => review(row.id, 'confirmed')}>Approve</button>
          <button className={control} disabled={busy} onClick={() => review(row.id, 'rejected')}>Reject</button>
        </div>)}
      </>}
    </div>}
  </details>;
}
