import { useCallback, useEffect, useMemo, useState } from 'react';
import { CheckCircle2, Clock, FileText, Loader2, Plus, Search, XCircle } from 'lucide-react';
import RequestTemplateModal from '../../components/templates/RequestTemplateModal';
import templateService from '../../services/templateService';
import type { MyTemplateSummary } from '../../types/templates';
import { extractErrorMessage } from '../../utils/apiError';

/**
 * Meta Templates (owner request 2026-10-18, like Connexxa) — Meta plans: every template of this
 * client with its review state and Meta's own status, a WhatsApp-style preview, and "Create
 * template" (with AI writing) that sends it for review; once approved it is submitted to Meta.
 * Templates are unlimited on the Meta plans; each message is charged when it is sent.
 */

type Filter = 'all' | 'approved' | 'pending' | 'rejected';

function state(t: MyTemplateSummary): { key: Filter; label: string; tone: string } {
  const meta = (t.meta_template_status ?? '').toUpperCase();
  if (t.status === 'rejected' || meta === 'REJECTED') return { key: 'rejected', label: meta === 'REJECTED' ? 'Rejected by Meta' : 'Rejected', tone: 'bg-red-100 text-red-700' };
  if (meta === 'APPROVED' || (t.status === 'approved' && !meta)) return { key: 'approved', label: meta === 'APPROVED' ? 'Approved by Meta' : 'Approved', tone: 'bg-emerald-100 text-emerald-800' };
  if (meta === 'PAUSED' || meta === 'DISABLED') return { key: 'rejected', label: meta === 'PAUSED' ? 'Paused by Meta' : 'Disabled by Meta', tone: 'bg-slate-200 text-slate-700' };
  if (t.status === 'approved' && meta === 'PENDING') return { key: 'pending', label: 'In Meta review', tone: 'bg-amber-100 text-amber-800' };
  return { key: 'pending', label: 'Waiting for review', tone: 'bg-amber-100 text-amber-800' };
}

const CATEGORY: Record<string, string> = { MARKETING: 'Marketing', UTILITY: 'Utility', AUTHENTICATION: 'Authentication' };

export default function MetaTemplatesPage() {
  const [templates, setTemplates] = useState<MyTemplateSummary[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [filter, setFilter] = useState<Filter>('all');
  const [query, setQuery] = useState('');
  const [selected, setSelected] = useState<MyTemplateSummary | null>(null);
  const [creating, setCreating] = useState(false);

  const load = useCallback(
    () =>
      templateService
        .mine()
        .then((list) => {
          const own = list.filter((t) => !t.is_global);
          setTemplates(own);
          setSelected((s) => (s ? own.find((t) => t.id === s.id) ?? null : own[0] ?? null));
        })
        .catch((e: unknown) => setError(extractErrorMessage(e, 'Could not load your templates.'))),
    [],
  );

  useEffect(() => {
    void load();
  }, [load]);

  const counts = useMemo(() => {
    const c: Record<Filter, number> = { all: 0, approved: 0, pending: 0, rejected: 0 };
    (templates ?? []).forEach((t) => {
      c.all++;
      c[state(t).key]++;
    });
    return c;
  }, [templates]);

  const shown = (templates ?? []).filter((t) => (filter === 'all' || state(t).key === filter) && (query === '' || t.title.toLowerCase().includes(query.toLowerCase())));

  return (
    <div className="p-6">
      <div className="w-full space-y-6">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h1 className="text-xl font-semibold text-slate-900">Meta Templates</h1>
            <p className="mt-1 text-sm text-slate-500">Your WhatsApp message templates on the official Meta API. Create as many as you like — each message is charged when it is sent.</p>
          </div>
          <button type="button" onClick={() => setCreating(true)} className="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700">
            <Plus className="h-4 w-4" /> Create template
          </button>
        </div>

        {notice && <p className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{notice}</p>}
        {error && <p className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{error}</p>}

        <div className="flex flex-wrap items-center justify-between gap-3">
          <div className="flex flex-wrap gap-1.5" role="tablist" aria-label="Status">
            {(['all', 'approved', 'pending', 'rejected'] as Filter[]).map((f) => (
              <button key={f} type="button" role="tab" aria-selected={filter === f} onClick={() => setFilter(f)} className={`rounded-full border px-3 py-1.5 text-xs font-semibold capitalize ${filter === f ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-emerald-300'}`}>
                {f === 'pending' ? 'In review' : f} <span className="ml-1 opacity-80">{counts[f]}</span>
              </button>
            ))}
          </div>
          <div className="relative w-full sm:w-64">
            <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
            <input value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Search templates" aria-label="Search templates" className="w-full rounded-lg border border-slate-300 bg-white py-2 pl-9 pr-3 text-sm outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100" />
          </div>
        </div>

        <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,360px)]">
          <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-label="Templates">
            {templates === null ? (
              <p className="flex items-center gap-2 px-4 py-6 text-sm text-slate-500"><Loader2 className="h-4 w-4 animate-spin" /> Loading…</p>
            ) : shown.length === 0 ? (
              <div className="px-4 py-12 text-center">
                <FileText className="mx-auto h-9 w-9 text-slate-300" />
                <p className="mt-2 text-sm text-slate-500">{templates.length === 0 ? 'No templates yet. Create one — the AI can write it for you.' : 'No templates match.'}</p>
              </div>
            ) : (
              <table className="w-full text-sm">
                <thead className="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <tr>
                    <th className="px-4 py-3">Template</th>
                    <th className="px-4 py-3">Category</th>
                    <th className="px-4 py-3">Language</th>
                    <th className="px-4 py-3">Status</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {shown.map((t) => {
                    const s = state(t);
                    return (
                      <tr key={t.id} onClick={() => setSelected(t)} className={`cursor-pointer hover:bg-slate-50 ${selected?.id === t.id ? 'bg-emerald-50/60' : ''}`}>
                        <td className="px-4 py-3">
                          <p className="font-medium text-slate-900">{t.title}</p>
                          {t.meta_template_name && <p className="font-mono text-[11px] text-slate-500">{t.meta_template_name}</p>}
                        </td>
                        <td className="px-4 py-3 text-slate-600">{CATEGORY[(t.category ?? '').toUpperCase()] ?? '—'}</td>
                        <td className="px-4 py-3 text-slate-600">{t.language ?? '—'}</td>
                        <td className="px-4 py-3"><span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${s.tone}`}>{s.label}</span></td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            )}
          </section>

          <aside className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm" aria-label="Preview">
            {selected ? (
              <div className="space-y-3">
                <div className="flex items-start justify-between gap-2">
                  <p className="font-semibold text-slate-900">{selected.title}</p>
                  <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${state(selected).tone}`}>{state(selected).label}</span>
                </div>
                <div className="rounded-2xl bg-[#e5ddd5] p-4">
                  <div className="max-w-[260px] rounded-lg rounded-tl-none bg-white p-3 text-sm text-slate-800 shadow">
                    <p className="whitespace-pre-wrap break-words">{selected.template_body || '—'}</p>
                    <p className="mt-1 text-right text-[10px] text-slate-400">12:00</p>
                  </div>
                </div>
                {selected.rejection_reason && (
                  <p className="flex gap-2 rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700"><XCircle className="mt-0.5 h-3.5 w-3.5 flex-shrink-0" /> {selected.rejection_reason}</p>
                )}
                <p className="flex items-center gap-1.5 text-xs text-slate-500">
                  {state(selected).key === 'approved' ? <CheckCircle2 className="h-3.5 w-3.5 text-emerald-600" /> : <Clock className="h-3.5 w-3.5" />}
                  {state(selected).key === 'approved' ? 'Ready to use in Broadcast, Send Notification and journeys.' : state(selected).key === 'pending' ? 'Reviewed first by our team, then by Meta (usually minutes to a few hours).' : 'Fix it and create a new template.'}
                </p>
                {selected.template_code && <p className="text-[11px] text-slate-400">API code: <span className="font-mono">{selected.template_code}</span></p>}
              </div>
            ) : (
              <p className="py-10 text-center text-sm text-slate-500">Select a template to preview it.</p>
            )}
          </aside>
        </div>
      </div>

      {creating && (
        <RequestTemplateModal
          onClose={() => setCreating(false)}
          onSubmitted={(message) => {
            setCreating(false);
            setNotice(message);
            void load();
          }}
        />
      )}
    </div>
  );
}
