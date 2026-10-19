import { useCallback, useEffect, useMemo, useState } from 'react';
import { ArrowLeft, CheckCircle2, ClipboardList, Copy, ExternalLink, FileJson, Loader2, Plus, Rocket, Save, Send, Sparkles, Trash2, Wand2, XCircle } from 'lucide-react';
import FlowPreview from '../../components/metaFlows/FlowPreview';
import metaFlowService from '../../services/metaFlowService';
import { META_FLOW_CATEGORIES, type FlowJson, type MetaFlow } from '../../types/metaFlow';
import { describeApiError } from '../../utils/apiError';

/**
 * WhatsApp Flows (owner request 2026-10-18, like Connexxa): in-chat forms built from Meta Flow
 * JSON -- written by the AI assistant from a description, or edited by hand -- previewed here,
 * sent to the client's WhatsApp Business Account, published, and then used in a journey's
 * WhatsApp Flow node. Meta plans only.
 */

const STARTERS: { title: string; prompt: string; category: string }[] = [
  { title: 'Customer support ticket', category: 'CUSTOMER_SUPPORT', prompt: 'A customer support ticket: customer name, email, order ID (optional), issue category (dropdown: Billing, Delivery, Product quality, Return, Other) and a description of the problem.' },
  { title: 'Course enrollment', category: 'SIGN_UP', prompt: 'An online course enrollment form: student name, email, phone, course category (dropdown: Programming, Design, Marketing, Data Science, Business), preferred batch (Morning / Evening) and an opt-in for WhatsApp updates.' },
  { title: 'Purchase intent', category: 'LEAD_GENERATION', prompt: 'Collect purchase intent in two screens. Screen 1: name, email, phone. Screen 2: product interest (checkboxes: Shoes, Bags, Watches, Accessories), budget (dropdown: under 1000, 1000-5000, above 5000) and preferred contact time.' },
  { title: 'Appointment booking', category: 'APPOINTMENT_BOOKING', prompt: 'Book an appointment: full name, phone, service (dropdown: Consultation, Follow-up, Check-up), preferred date (date picker), time slot (radio: Morning, Afternoon, Evening) and notes.' },
  { title: 'Feedback survey', category: 'SURVEY', prompt: 'A short feedback survey: overall rating (radio: Excellent, Good, Average, Poor), what they liked (checkboxes), suggestions (text area) and whether we may contact them (opt-in).' },
  { title: 'Legal consultation', category: 'APPOINTMENT_BOOKING', prompt: 'A legal consultation request: full name, email, phone, case type (dropdown: Property dispute, Family law, Criminal, Corporate, Intellectual property), short case summary and preferred consultation date.' },
];

const STATUS: Record<string, string> = {
  draft: 'bg-amber-100 text-amber-800',
  published: 'bg-emerald-100 text-emerald-800',
  deprecated: 'bg-slate-100 text-slate-600',
};

const pretty = (json: unknown) => JSON.stringify(json, null, 2);

/** The server's own message (it explains Meta and AI problems), else the generic one. */
function errorText(e: unknown, fallback: string): string {
  const data = (e as { response?: { data?: { message?: string; error_code?: string } } })?.response?.data;
  if (data?.error_code === 'AI_PROVIDER_NOT_CONFIGURED') {
    return 'AI is not set up on this platform yet, so flows cannot be generated. You can still build one in the JSON editor — or ask your administrator to add an AI key (AI Gateway Settings).';
  }
  return data?.message || describeApiError(e, fallback).message;
}

export default function MetaFlowsPage() {
  const [flows, setFlows] = useState<MetaFlow[] | null>(null);
  const [blank, setBlank] = useState<FlowJson | null>(null);
  const [metaConnected, setMetaConnected] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [editing, setEditing] = useState<MetaFlow | 'new' | null>(null);

  const load = useCallback(
    () =>
      metaFlowService
        .list()
        .then((res) => {
          setFlows(res.data);
          setBlank(res.blank);
          setMetaConnected(res.meta_connected);
        })
        .catch((e: unknown) => setError(describeApiError(e, 'Could not load WhatsApp Flows.').message)),
    [],
  );

  useEffect(() => {
    void load();
  }, [load]);

  const open = (f: MetaFlow) =>
    metaFlowService
      .show(f.id)
      .then(setEditing)
      .catch((e: unknown) => setError(describeApiError(e, 'Could not open the flow.').message));

  if (editing) {
    return (
      <FlowBuilder
        flow={editing === 'new' ? null : editing}
        blank={blank}
        onClose={() => {
          setEditing(null);
          void load();
        }}
        onOpen={setEditing}
      />
    );
  }

  return (
    <div className="p-6">
      <div className="w-full space-y-6">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h1 className="text-xl font-semibold text-slate-900">WhatsApp Flows</h1>
            <p className="mt-1 text-sm text-slate-500">Forms that open inside WhatsApp — sign-ups, bookings, support tickets, surveys. Build them with AI, publish to Meta, then send them from a journey.</p>
          </div>
          <button type="button" onClick={() => setEditing('new')} className="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700">
            <Plus className="h-4 w-4" /> Create flow
          </button>
        </div>

        {!metaConnected && (
          <p className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
            Connect your WhatsApp number with the official Meta API (WhatsApp Setup) to send flows to Meta. You can already build and save drafts.
          </p>
        )}
        {error && <p className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{error}</p>}

        {flows === null ? (
          <p className="flex items-center gap-2 text-sm text-slate-500"><Loader2 className="h-4 w-4 animate-spin" /> Loading…</p>
        ) : flows.length === 0 ? (
          <div className="rounded-2xl border border-dashed border-slate-300 bg-white px-6 py-14 text-center">
            <ClipboardList className="mx-auto h-10 w-10 text-slate-300" />
            <p className="mt-3 text-sm font-medium text-slate-700">No flows yet</p>
            <p className="mt-1 text-sm text-slate-500">Describe the form you need and the AI builds it for you.</p>
            <button type="button" onClick={() => setEditing('new')} className="mt-4 inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700">
              <Sparkles className="h-4 w-4" /> Create your first flow
            </button>
          </div>
        ) : (
          <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                <tr>
                  <th className="px-4 py-3">Flow</th>
                  <th className="px-4 py-3">Category</th>
                  <th className="px-4 py-3">Screens</th>
                  <th className="px-4 py-3">Status</th>
                  <th className="px-4 py-3">Meta Flow ID</th>
                  <th className="px-4 py-3 text-right">Updated</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {flows.map((f) => (
                  <tr key={f.id} onClick={() => void open(f)} className="cursor-pointer hover:bg-slate-50">
                    <td className="px-4 py-3 font-medium text-slate-900">{f.name}</td>
                    <td className="px-4 py-3 text-slate-600">{f.categories.map((c) => META_FLOW_CATEGORIES.find((x) => x.value === c)?.label ?? c).join(', ')}</td>
                    <td className="px-4 py-3 text-slate-600">{f.screens.length}</td>
                    <td className="px-4 py-3"><span className={`rounded-full px-2 py-0.5 text-xs font-semibold capitalize ${STATUS[f.status]}`}>{f.status}</span></td>
                    <td className="px-4 py-3 font-mono text-xs text-slate-500">{f.meta_flow_id ?? '—'}</td>
                    <td className="px-4 py-3 text-right text-xs text-slate-500">{new Date(f.updated_at).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </div>
  );
}

function FlowBuilder({ flow, blank, onClose, onOpen }: { flow: MetaFlow | null; blank: FlowJson | null; onClose: () => void; onOpen: (f: MetaFlow) => void }) {
  const [current, setCurrent] = useState<MetaFlow | null>(flow);
  const [name, setName] = useState(flow?.name ?? '');
  const [categories, setCategories] = useState<string[]>(flow?.categories ?? ['LEAD_GENERATION']);
  const [jsonText, setJsonText] = useState(pretty(flow?.flow_json ?? blank ?? {}));
  const [left, setLeft] = useState<'assistant' | 'editor'>(flow ? 'editor' : 'assistant');
  const [right, setRight] = useState<'preview' | 'details' | 'validation'>('preview');
  const [prompt, setPrompt] = useState('');
  const [aiCategory, setAiCategory] = useState('');
  const [busy, setBusy] = useState<string | null>(null);
  const [notice, setNotice] = useState<{ ok: boolean; text: string } | null>(null);
  const [aiErrors, setAiErrors] = useState<string[] | null>(null);

  // A new flow opened before the list (and its blank starter) finished loading: fill it in when it arrives.
  useEffect(() => {
    if (!current && blank && jsonText.trim() === '{}') setJsonText(pretty(blank));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [blank]);

  const editable = !current || current.status === 'draft';
  const parsed = useMemo<{ json: FlowJson | null; error: string | null }>(() => {
    try {
      return { json: JSON.parse(jsonText) as FlowJson, error: null };
    } catch (e) {
      return { json: null, error: e instanceof Error ? e.message : 'Invalid JSON' };
    }
  }, [jsonText]);

  const run = async (key: string, fn: () => Promise<void>) => {
    setBusy(key);
    setNotice(null);
    try {
      await fn();
    } catch (e) {
      setNotice({ ok: false, text: errorText(e, 'That did not work.') });
    } finally {
      setBusy(null);
    }
  };

  const applyFlow = (f: MetaFlow, message?: string) => {
    setCurrent(f);
    setName(f.name);
    setCategories(f.categories);
    if (f.flow_json) setJsonText(pretty(f.flow_json));
    if (message) setNotice({ ok: true, text: message });
  };

  const save = () =>
    run('save', async () => {
      if (!parsed.json) throw new Error('Fix the JSON first: ' + parsed.error);
      const payload = { name: name.trim(), categories, flow_json: parsed.json };
      const res = current ? await metaFlowService.update(current.id, payload) : await metaFlowService.create(payload);
      applyFlow(res.data, res.message);
      setAiErrors(null);
    });

  const generate = (description: string, category: string) =>
    run('ai', async () => {
      const draft = await metaFlowService.generate(description, category || undefined, current && parsed.json ? parsed.json : undefined);
      setJsonText(pretty(draft.flow_json));
      if (!name.trim()) setName(draft.name);
      setCategories([draft.category]);
      setAiErrors(draft.errors);
      setRight(draft.errors.length > 0 ? 'validation' : 'preview');
      setNotice({ ok: true, text: draft.errors.length > 0 ? 'Flow drafted. Check the problems in Validation before sending it to Meta.' : 'Flow drafted. Review the preview, then save it.' });
    });

  const errors = [
    ...(parsed.error ? [`JSON: ${parsed.error}`] : []),
    ...(aiErrors ?? current?.local_errors ?? []),
  ];
  const metaErrors = current?.meta_validation_errors ?? null;

  const tab = (on: boolean) => `flex-1 rounded-lg px-3 py-1.5 text-xs font-semibold transition ${on ? 'bg-white text-emerald-700 shadow-sm' : 'text-slate-600 hover:text-slate-900'}`;
  const btn = 'inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50';

  return (
    <div className="p-6">
      <div className="w-full space-y-4">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div className="flex items-center gap-3">
            <button type="button" onClick={onClose} aria-label="Back to flows" className="rounded-lg p-1.5 text-slate-500 hover:bg-slate-100"><ArrowLeft className="h-5 w-5" /></button>
            <div>
              <h1 className="text-xl font-semibold text-slate-900">{current ? current.name : 'Create flow'}</h1>
              <p className="mt-0.5 text-xs text-slate-500">
                {current ? (
                  <>
                    <span className={`rounded-full px-2 py-0.5 font-semibold capitalize ${STATUS[current.status]}`}>{current.status}</span>
                    {current.meta_flow_id && <span className="ml-2 font-mono">Meta ID {current.meta_flow_id}</span>}
                  </>
                ) : 'Describe it, or edit the JSON. Save, send to Meta, then publish.'}
              </p>
            </div>
          </div>
          <div className="flex flex-wrap gap-2">
            {editable && (
              <button type="button" onClick={() => void save()} disabled={busy !== null || !name.trim() || !!parsed.error} className={btn}>
                {busy === 'save' ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Save className="h-3.5 w-3.5" />} Save draft
              </button>
            )}
            {current && editable && (
              <button type="button" disabled={busy !== null} onClick={() => void run('sync', async () => { const r = await metaFlowService.sync(current.id); applyFlow(r.data, r.message); setRight('validation'); })} className={btn}>
                {busy === 'sync' ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Send className="h-3.5 w-3.5" />} Send to Meta
              </button>
            )}
            {current && editable && current.meta_flow_id && (
              <button type="button" disabled={busy !== null || (metaErrors?.length ?? 1) > 0} onClick={() => { if (window.confirm('Publish this flow? A published flow cannot be edited (you can copy it).')) void run('publish', async () => { const r = await metaFlowService.publish(current.id); applyFlow(r.data, r.message); }); }} className="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-2 text-xs font-semibold text-white hover:bg-emerald-700 disabled:opacity-50">
                {busy === 'publish' ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Rocket className="h-3.5 w-3.5" />} Publish
              </button>
            )}
            {current?.meta_flow_id && (
              <button type="button" disabled={busy !== null} onClick={() => void run('preview', async () => { const p = await metaFlowService.preview(current.id); if (p.url) window.open(p.url, '_blank', 'noopener'); })} className={btn}>
                <ExternalLink className="h-3.5 w-3.5" /> Meta preview
              </button>
            )}
            {current && (
              <button type="button" disabled={busy !== null} onClick={() => void run('clone', async () => { const r = await metaFlowService.clone(current.id); onOpen(r.data); applyFlow(r.data, r.message); })} className={btn}>
                <Copy className="h-3.5 w-3.5" /> Copy
              </button>
            )}
            {current && (
              <button type="button" disabled={busy !== null} onClick={() => { if (window.confirm(current.status === 'published' ? 'Remove this flow? It will be deprecated on Meta and stop opening in WhatsApp.' : 'Delete this flow?')) void run('delete', async () => { await metaFlowService.remove(current.id); onClose(); }); }} className="inline-flex items-center gap-1.5 rounded-lg border border-red-200 bg-white px-3 py-2 text-xs font-semibold text-red-700 hover:bg-red-50 disabled:opacity-50">
                <Trash2 className="h-3.5 w-3.5" /> {current.status === 'published' ? 'Remove' : 'Delete'}
              </button>
            )}
          </div>
        </div>

        {notice && (
          <p className={`flex items-start gap-2 rounded-xl border px-4 py-3 text-sm ${notice.ok ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-red-200 bg-red-50 text-red-700'}`} role={notice.ok ? 'status' : 'alert'}>
            {notice.ok ? <CheckCircle2 className="mt-0.5 h-4 w-4 flex-shrink-0" /> : <XCircle className="mt-0.5 h-4 w-4 flex-shrink-0" />} {notice.text}
          </p>
        )}
        {!editable && (
          <p className="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600">
            This flow is published, so Meta does not allow changes. Use <strong>Copy</strong> to make an editable draft. To send it, add a <strong>WhatsApp Flow</strong> node in a journey with Flow ID <span className="font-mono">{current?.meta_flow_id}</span> and start screen <span className="font-mono">{current?.first_screen}</span>.
          </p>
        )}

        <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
          {/* Left: AI assistant / JSON editor */}
          <section className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            <div className="mb-3 flex rounded-xl bg-slate-100 p-1" role="tablist">
              <button type="button" role="tab" aria-selected={left === 'assistant'} onClick={() => setLeft('assistant')} className={tab(left === 'assistant')}><Wand2 className="mr-1 inline h-3.5 w-3.5" /> AI assistant</button>
              <button type="button" role="tab" aria-selected={left === 'editor'} onClick={() => setLeft('editor')} className={tab(left === 'editor')}><FileJson className="mr-1 inline h-3.5 w-3.5" /> JSON editor</button>
            </div>

            {left === 'assistant' ? (
              <div className="space-y-3">
                <p className="text-sm text-slate-600">{current ? 'Describe what to change, and the AI updates this flow.' : 'Describe your flow — what it is for and which details to collect — or start from an idea below.'}</p>
                <textarea
                  value={prompt}
                  onChange={(e) => setPrompt(e.target.value)}
                  rows={5}
                  maxLength={2000}
                  disabled={!editable}
                  aria-label="Describe the flow"
                  placeholder="e.g. A home-loan enquiry: name, phone, city, loan amount (dropdown), employment type (radio) and a callback time."
                  className="w-full resize-none rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100 disabled:bg-slate-50"
                />
                <div className="flex flex-wrap items-center gap-2">
                  <select value={aiCategory} onChange={(e) => setAiCategory(e.target.value)} aria-label="Category" disabled={!editable} className="rounded-lg border border-slate-300 bg-white px-2 py-2 text-xs">
                    <option value="">Any category</option>
                    {META_FLOW_CATEGORIES.map((c) => <option key={c.value} value={c.value}>{c.label}</option>)}
                  </select>
                  <button type="button" disabled={!editable || busy !== null || prompt.trim().length < 10} onClick={() => void generate(prompt.trim(), aiCategory)} className="inline-flex items-center gap-2 rounded-lg bg-gradient-to-r from-emerald-600 to-teal-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:opacity-95 disabled:opacity-50">
                    {busy === 'ai' ? <Loader2 className="h-4 w-4 animate-spin" /> : <Sparkles className="h-4 w-4" />} {current ? 'Update with AI' : 'Generate with AI'}
                  </button>
                  <span className="text-[11px] text-slate-400">Uses AI credits</span>
                </div>
                {!current && (
                  <div className="grid gap-2 sm:grid-cols-2">
                    {STARTERS.map((s) => (
                      <button key={s.title} type="button" onClick={() => { setPrompt(s.prompt); setAiCategory(s.category); }} className="rounded-xl border border-slate-200 p-3 text-left transition hover:border-emerald-300 hover:bg-emerald-50/50">
                        <p className="text-[10px] font-semibold uppercase tracking-wide text-emerald-700">Starter idea</p>
                        <p className="mt-0.5 text-sm font-semibold text-slate-900">{s.title}</p>
                        <p className="mt-1 line-clamp-2 text-xs text-slate-500">{s.prompt}</p>
                      </button>
                    ))}
                  </div>
                )}
              </div>
            ) : (
              <div className="space-y-2">
                <div className="flex items-center justify-between">
                  <p className="text-xs text-slate-500">Meta Flow JSON (version {parsed.json?.version ?? '—'})</p>
                  <button type="button" disabled={!parsed.json || !editable} onClick={() => setJsonText(pretty(parsed.json))} className="text-xs font-semibold text-emerald-700 hover:underline disabled:opacity-40">Format</button>
                </div>
                <textarea
                  value={jsonText}
                  onChange={(e) => setJsonText(e.target.value)}
                  readOnly={!editable}
                  spellCheck={false}
                  aria-label="Flow JSON"
                  className="h-[520px] w-full resize-none rounded-lg border border-slate-300 bg-slate-950 px-3 py-2 font-mono text-xs leading-relaxed text-emerald-100 outline-none focus:border-emerald-500"
                />
                {parsed.error && <p className="text-xs text-red-600">{parsed.error}</p>}
              </div>
            )}
          </section>

          {/* Right: preview / details / validation */}
          <section className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            <div className="mb-3 flex rounded-xl bg-slate-100 p-1" role="tablist">
              <button type="button" role="tab" aria-selected={right === 'preview'} onClick={() => setRight('preview')} className={tab(right === 'preview')}>Preview</button>
              <button type="button" role="tab" aria-selected={right === 'details'} onClick={() => setRight('details')} className={tab(right === 'details')}>Flow details</button>
              <button type="button" role="tab" aria-selected={right === 'validation'} onClick={() => setRight('validation')} className={tab(right === 'validation')}>
                Validation {errors.length + (metaErrors?.length ?? 0) > 0 && <span className="ml-1 rounded-full bg-red-100 px-1.5 text-red-700">{errors.length + (metaErrors?.length ?? 0)}</span>}
              </button>
            </div>

            {right === 'preview' && <FlowPreview json={parsed.json} />}

            {right === 'details' && (
              <div className="space-y-4">
                <div>
                  <label htmlFor="mf-name" className="mb-1 block text-xs font-medium text-slate-600">Flow name<span className="text-red-500"> *</span></label>
                  <input id="mf-name" value={name} onChange={(e) => setName(e.target.value)} maxLength={50} disabled={!editable} className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100 disabled:bg-slate-50" />
                  <p className="mt-1 text-[11px] text-slate-400">Internal name, shown in your flow list ({name.length}/50).</p>
                </div>
                <div>
                  <p className="mb-1 text-xs font-medium text-slate-600">Category<span className="text-red-500"> *</span> <span className="font-normal text-slate-400">(up to 3)</span></p>
                  <div className="flex flex-wrap gap-1.5">
                    {META_FLOW_CATEGORIES.map((c) => {
                      const on = categories.includes(c.value);
                      return (
                        <button key={c.value} type="button" disabled={!editable} aria-pressed={on} onClick={() => setCategories((list) => (on ? list.filter((x) => x !== c.value) : list.length >= 3 ? list : [...list, c.value]))} className={`rounded-full border px-2.5 py-1 text-xs font-medium ${on ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-200 text-slate-700 hover:border-emerald-300'}`}>
                          {c.label}
                        </button>
                      );
                    })}
                  </div>
                </div>
                <div className="rounded-xl bg-slate-50 p-3 text-xs text-slate-600">
                  <p className="font-semibold text-slate-800">Using it in a journey</p>
                  <p className="mt-1">After publishing, add a <strong>WhatsApp Flow</strong> node: Flow ID <span className="font-mono">{current?.meta_flow_id ?? '(after sending to Meta)'}</span>, start screen <span className="font-mono">{parsed.json?.screens?.[0]?.id ?? '—'}</span>. The answers come back when the customer taps the last button.</p>
                </div>
              </div>
            )}

            {right === 'validation' && (
              <div className="space-y-4 text-sm">
                <div>
                  <p className="mb-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500">Our check</p>
                  {errors.length === 0 ? (
                    <p className="flex items-center gap-2 text-emerald-700"><CheckCircle2 className="h-4 w-4" /> No problems found.{!current && ' Save to keep it.'}</p>
                  ) : (
                    <ul className="space-y-1.5">{errors.map((e) => <li key={e} className="flex gap-2 text-red-700"><XCircle className="mt-0.5 h-4 w-4 flex-shrink-0" /> {e}</li>)}</ul>
                  )}
                </div>
                <div>
                  <p className="mb-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500">Meta's check</p>
                  {metaErrors === null ? (
                    <p className="text-slate-500">Not sent to Meta yet. Save, then <strong>Send to Meta</strong> — Meta checks the flow and lists any problems here.</p>
                  ) : metaErrors.length === 0 ? (
                    <p className="flex items-center gap-2 text-emerald-700"><CheckCircle2 className="h-4 w-4" /> Meta found no problems. You can publish.</p>
                  ) : (
                    <ul className="space-y-1.5">{metaErrors.map((e) => <li key={e} className="flex gap-2 text-red-700"><XCircle className="mt-0.5 h-4 w-4 flex-shrink-0" /> {e}</li>)}</ul>
                  )}
                </div>
              </div>
            )}
          </section>
        </div>
      </div>
    </div>
  );
}
