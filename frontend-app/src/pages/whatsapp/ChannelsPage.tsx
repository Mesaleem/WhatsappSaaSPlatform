import { useCallback, useEffect, useState } from 'react';
import { useAuth } from '../../core/context/AuthContext';
import { Link } from 'react-router-dom';
import { ArrowLeft, Check, CheckCircle2, Loader2, MessageCircle, Pencil, Plus, Settings2, Smartphone, X } from 'lucide-react';
import MetaEmbeddedSignupCard from '../../components/settings/MetaEmbeddedSignupCard';
import whatsappService from '../../services/whatsappService';
import type { MetaConfigResponse, WhatsAppNumberRow } from '../../types/whatsapp';
import { extractErrorMessage } from '../../utils/apiError';

/**
 * Channels (owner request 2026-10-18, like Connexxa) — Meta plans: the WhatsApp numbers this client
 * runs on the official Meta API, each with its own name, and "Add channel": a short guided setup —
 * 1. Connect to Meta (Embedded Signup: number, WhatsApp Business Account and token come back from
 * Meta), 2. Name the channel, 3. Review & save. Manual details stay on WhatsApp Setup.
 */
export default function ChannelsPage() {
  const [numbers, setNumbers] = useState<WhatsAppNumberRow[] | null>(null);
  const [meta, setMeta] = useState<MetaConfigResponse | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [adding, setAdding] = useState(false);
  const [editing, setEditing] = useState<number | null>(null);
  const [draftLabel, setDraftLabel] = useState('');

  const load = useCallback(() => {
    whatsappService.listNumbers().then((r) => setNumbers(r.data)).catch((e: unknown) => setError(extractErrorMessage(e, 'Could not load your channels.')));
    whatsappService.getMetaConfig().then(setMeta).catch(() => setMeta(null));
  }, []);

  useEffect(() => load(), [load]);

  const saveLabel = (id: number) =>
    whatsappService
      .renameNumber(id, draftLabel)
      .then(() => {
        setEditing(null);
        load();
      })
      .catch((e: unknown) => setError(extractErrorMessage(e, 'Could not save the name.')));

  if (adding) return <AddChannelWizard meta={meta} numbers={numbers ?? []} onDone={() => { setAdding(false); load(); }} />;

  const connected = meta?.connection_status === 'connected' || !!meta?.configured;

  return (
    <div className="p-6">
      <div className="w-full space-y-6">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h1 className="text-xl font-semibold text-slate-900">Channels</h1>
            <p className="mt-1 text-sm text-slate-500">Your WhatsApp numbers on the official Meta API. Connect a number with Facebook in a few clicks and give it a name.</p>
          </div>
          <div className="flex gap-2">
            <Link to="/settings/whatsapp" className="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
              <Settings2 className="h-4 w-4" /> Setup &amp; manual details
            </Link>
            <button type="button" onClick={() => setAdding(true)} className="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700">
              <Plus className="h-4 w-4" /> {connected ? 'Add channel' : 'Connect WhatsApp'}
            </button>
          </div>
        </div>

        {error && <p className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{error}</p>}

        <div className="grid gap-4 sm:grid-cols-3">
          <Stat label="Meta / WhatsApp" value={connected ? 1 : 0} hint="Direct via Meta Business API" />
          <Stat label="Numbers on your plan" value={numbers?.length ?? 0} hint="1 included, more as add-on" />
          <Stat label="Status" value={connected ? 'Connected' : 'Not connected'} hint={meta?.meta_waba_id ? `WABA ${meta.meta_waba_id}` : 'Connect with Facebook'} />
        </div>

        <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-label="All channels">
          <h2 className="border-b border-slate-100 px-4 py-3 text-xs font-semibold uppercase tracking-wide text-slate-500">All channels</h2>
          {numbers === null ? (
            <p className="flex items-center gap-2 px-4 py-6 text-sm text-slate-500"><Loader2 className="h-4 w-4 animate-spin" /> Loading…</p>
          ) : numbers.length === 0 ? (
            <p className="px-4 py-10 text-center text-sm text-slate-500">No channels yet — connect your WhatsApp number to start.</p>
          ) : (
            <ul className="divide-y divide-slate-100">
              {numbers.map((n) => {
                const isMetaNumber = n.is_default && connected;
                return (
                  <li key={n.id} className="flex flex-wrap items-center gap-3 px-4 py-3">
                    <span className="flex h-9 w-9 items-center justify-center rounded-xl bg-emerald-50 text-emerald-700"><MessageCircle className="h-4 w-4" /></span>
                    <div className="min-w-0 flex-1">
                      {editing === n.id ? (
                        <div className="flex items-center gap-2">
                          <input value={draftLabel} onChange={(e) => setDraftLabel(e.target.value)} maxLength={60} aria-label="Channel name" autoFocus className="w-56 rounded-lg border border-slate-300 px-2 py-1 text-sm outline-none focus:border-emerald-500" />
                          <button type="button" onClick={() => void saveLabel(n.id)} aria-label="Save name" className="rounded p-1 text-emerald-700 hover:bg-emerald-50"><Check className="h-4 w-4" /></button>
                          <button type="button" onClick={() => setEditing(null)} aria-label="Cancel" className="rounded p-1 text-slate-400 hover:bg-slate-100"><X className="h-4 w-4" /></button>
                        </div>
                      ) : (
                        <p className="flex items-center gap-2 font-medium text-slate-900">
                          {n.label || (n.is_default ? 'Main number' : 'Extra number')}
                          <button type="button" onClick={() => { setEditing(n.id); setDraftLabel(n.label ?? ''); }} aria-label={`Rename ${n.label || 'channel'}`} className="rounded p-0.5 text-slate-400 hover:text-slate-600"><Pencil className="h-3.5 w-3.5" /></button>
                        </p>
                      )}
                      <p className="text-xs text-slate-500">
                        {isMetaNumber ? 'Meta' : 'WhatsApp'} · {n.has_pending_number ? 'number not set yet' : `+${n.phone_number}`}
                        {isMetaNumber && meta?.meta_phone_number_id && <span className="font-mono"> · Phone Number ID {meta.meta_phone_number_id}</span>}
                      </p>
                    </div>
                    {n.is_default && <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-600">Default</span>}
                    <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${isMetaNumber || n.status === 'linked' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'}`}>
                      {isMetaNumber || n.status === 'linked' ? 'Active' : 'Not connected'}
                    </span>
                  </li>
                );
              })}
            </ul>
          )}
        </section>
      </div>
    </div>
  );
}

function Stat({ label, value, hint }: { label: string; value: string | number; hint: string }) {
  return (
    <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
      <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">{label}</p>
      <p className="mt-1 text-2xl font-bold text-slate-900">{value}</p>
      <p className="text-xs text-slate-500">{hint}</p>
    </div>
  );
}

const STEPS = [
  { title: 'Connect to Meta', text: 'Embedded signup, phone verification, Cloud API registration' },
  { title: 'Name your channel', text: 'Internal label only — you can change this later' },
  { title: 'Review & save', text: 'Confirm everything before saving the channel' },
];

function AddChannelWizard({ meta, numbers, onDone }: { meta: MetaConfigResponse | null; numbers: WhatsAppNumberRow[]; onDone: () => void }) {
  const alreadyConnected = meta?.connection_status === 'connected' || !!meta?.configured;
  const superAdmin = useAuth().isSuperAdmin();
  const [step, setStep] = useState(alreadyConnected ? 1 : 0);
  const [current, setCurrent] = useState<MetaConfigResponse | null>(meta);
  const [label, setLabel] = useState(numbers.find((n) => n.is_default)?.label ?? '');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const connected = current?.connection_status === 'connected' || !!current?.configured;

  const refresh = () =>
    whatsappService.getMetaConfig().then((m) => {
      setCurrent(m);
      if (m.connection_status === 'connected' || m.configured) setStep(1);
    });

  const save = async () => {
    setBusy(true);
    setError(null);
    try {
      const list = await whatsappService.listNumbers();
      const target = list.data.find((n) => n.is_default) ?? list.data[0];
      if (target) await whatsappService.renameNumber(target.id, label);
      onDone();
    } catch (e) {
      setError(extractErrorMessage(e, 'Could not save the channel.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="p-6">
      <div className="w-full space-y-6">
        <div className="flex items-center gap-3">
          <button type="button" onClick={onDone} aria-label="Back to channels" className="rounded-lg p-1.5 text-slate-500 hover:bg-slate-100"><ArrowLeft className="h-5 w-5" /></button>
          <div>
            <h1 className="text-xl font-semibold text-slate-900">Configure Your Meta WhatsApp Channel</h1>
            <p className="mt-0.5 text-sm text-slate-500">Channels › Add › Meta WhatsApp</p>
          </div>
        </div>

        <div className="grid gap-6 lg:grid-cols-[280px_minmax(0,1fr)]">
          <ol className="space-y-1 rounded-2xl border border-slate-200 bg-slate-50 p-3" aria-label="Setup steps">
            {STEPS.map((s, i) => {
              const done = i < step || (i === 0 && connected);
              return (
                <li key={s.title}>
                  <button
                    type="button"
                    disabled={i > 0 && !connected}
                    onClick={() => setStep(i)}
                    className={`flex w-full items-start gap-3 rounded-xl px-3 py-2.5 text-left transition disabled:opacity-50 ${step === i ? 'bg-white shadow-sm ring-1 ring-slate-200' : 'hover:bg-white/70'}`}
                  >
                    <span className={`mt-0.5 flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full border text-[11px] ${done ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-300 text-slate-400'}`}>
                      {done ? <Check className="h-3 w-3" /> : i + 1}
                    </span>
                    <span>
                      <span className="block text-sm font-medium text-slate-900">{s.title}</span>
                      <span className="block text-xs text-slate-500">{s.text}</span>
                    </span>
                  </button>
                </li>
              );
            })}
          </ol>

          <section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Step {step + 1} of {STEPS.length}</p>
            <h2 className="mt-1 text-lg font-semibold text-slate-900">{STEPS[step].title}</h2>
            <p className="text-sm text-slate-500">{STEPS[step].text}</p>

            {step === 0 && (
              <div className="mt-4 space-y-3">
                {connected ? (
                  <p className="flex items-center gap-2 rounded-xl bg-emerald-50 px-4 py-3 text-sm text-emerald-800"><CheckCircle2 className="h-4 w-4" /> Connected to Meta — WABA {current?.meta_waba_id}, Phone Number ID {current?.meta_phone_number_id}.</p>
                ) : (
                  <ul className="list-disc space-y-1 pl-5 text-sm text-slate-600">
                    <li>Have your WhatsApp Business account and phone number ready.</li>
                    <li>Know the six-digit two-step verification PIN of the number (Meta Business Manager).</li>
                    <li>Turn off ad blockers on this page so Meta's popup can open.</li>
                  </ul>
                )}
                <MetaEmbeddedSignupCard onConnected={() => void refresh()} />
                {/* 2026-10-19: typing IDs / tokens is for the Super Admin only; a client connects with Facebook. */}
                {superAdmin && <p className="text-xs text-slate-500">Prefer typing the details? <Link to="/settings/whatsapp" className="font-medium text-emerald-700 hover:underline">Enter them by hand on WhatsApp Setup</Link>.</p>}
              </div>
            )}

            {step === 1 && (
              <div className="mt-4 max-w-md space-y-2">
                <label htmlFor="channel-name" className="block text-sm font-medium text-slate-700">Channel name</label>
                <input id="channel-name" value={label} onChange={(e) => setLabel(e.target.value)} maxLength={60} placeholder="e.g. Sales, Support line" className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100" />
                <p className="text-xs text-slate-500">Only you and your team see this name.</p>
              </div>
            )}

            {step === 2 && (
              <dl className="mt-4 grid gap-3 rounded-xl border border-slate-200 p-4 text-sm sm:grid-cols-2">
                <div><dt className="text-xs uppercase tracking-wide text-slate-500">Integration</dt><dd className="font-medium text-slate-900">Meta WhatsApp (Cloud API)</dd></div>
                <div><dt className="text-xs uppercase tracking-wide text-slate-500">Channel name</dt><dd className="font-medium text-slate-900">{label || 'Main number'}</dd></div>
                <div><dt className="text-xs uppercase tracking-wide text-slate-500">WhatsApp Business Account</dt><dd className="font-mono text-slate-900">{current?.meta_waba_id ?? '—'}</dd></div>
                <div><dt className="text-xs uppercase tracking-wide text-slate-500">Phone Number ID</dt><dd className="font-mono text-slate-900">{current?.meta_phone_number_id ?? '—'}</dd></div>
              </dl>
            )}

            {error && <p className="mt-3 text-sm text-red-600">{error}</p>}

            <div className="mt-6 flex justify-between">
              <button type="button" disabled={step === 0} onClick={() => setStep(step - 1)} className="rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-40">Back</button>
              {step < 2 ? (
                <button type="button" disabled={!connected} onClick={() => setStep(step + 1)} className="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50">
                  Continue
                </button>
              ) : (
                <button type="button" disabled={busy} onClick={() => void save()} className="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50">
                  {busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <Smartphone className="h-4 w-4" />} Save channel
                </button>
              )}
            </div>
          </section>
        </div>
      </div>
    </div>
  );
}
