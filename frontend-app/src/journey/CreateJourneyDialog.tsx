import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight, Check, LayoutTemplate, Rocket, Search, ShieldCheck, X } from 'lucide-react';
import senderNumberService from '../services/senderNumberService';
import type { SenderNumber } from '../types/senderNumber';
import type { JourneyGraph } from '../types/journey';
import { JOURNEY_PURPOSES, JOURNEY_TEMPLATES, withConsent } from './journeyTemplates';

/** What the builder opens a new journey with (2026-10-18). */
export interface JourneyPreset {
  name: string;
  channelIds: number[];
  graph: JourneyGraph;
}

const MAX_CHANNELS = 2;

/**
 * Create Journey (owner request 2026-10-18, like Connexxa): before the builder opens, the journey's
 * name, description, the WhatsApp number(s) it runs on (up to 2), its data-use purpose(s) and an
 * optional consent step -- then a template gallery or a blank canvas.
 */
export default function CreateJourneyDialog({ onClose, onCreate }: { onClose: () => void; onCreate: (preset: JourneyPreset) => void }) {
  const [step, setStep] = useState<'details' | 'gallery'>('details');
  const [name, setName] = useState('');
  const [description, setDescription] = useState('');
  const [showDescription, setShowDescription] = useState(false);
  const [channels, setChannels] = useState<SenderNumber[] | null>(null);
  const [channelIds, setChannelIds] = useState<number[]>([]);
  const [purposes, setPurposes] = useState<string[]>([]);
  const [consent, setConsent] = useState(false);
  const [category, setCategory] = useState<string>('All');
  const [query, setQuery] = useState('');

  useEffect(() => {
    senderNumberService
      .list()
      .then((list) => {
        setChannels(list);
        const def = list.find((n) => n.is_default) ?? list[0];
        if (def) setChannelIds([def.id]);
      })
      .catch(() => setChannels([]));
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && onClose();
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose]);

  const toggleChannel = (cid: number) =>
    setChannelIds((list) => (list.includes(cid) ? list.filter((x) => x !== cid) : list.length >= MAX_CHANNELS ? list : [...list, cid]));

  // Like Connexxa: a journey needs at least one channel -- no connected number, no Continue.
  const canContinue = name.trim().length > 0 && channelIds.length > 0;
  const categories = ['All', ...Array.from(new Set(JOURNEY_TEMPLATES.map((t) => t.category)))];
  const shown = useMemo(
    () => JOURNEY_TEMPLATES.filter((t) => (category === 'All' || t.category === category) && (query === '' || `${t.title} ${t.description}`.toLowerCase().includes(query.toLowerCase()))),
    [category, query],
  );

  const create = (templateId: string) => {
    const template = JOURNEY_TEMPLATES.find((t) => t.id === templateId) ?? JOURNEY_TEMPLATES[0];
    let graph = template.build();
    if (consent) graph = withConsent(graph, purposes.map((p) => JOURNEY_PURPOSES.find((x) => x.value === p)?.label ?? p));
    graph = { ...graph, meta: { description: description.trim() || undefined, purposes, needs_consent: consent, template: template.id } };
    onCreate({ name: name.trim(), channelIds, graph });
  };

  const chip = (on: boolean) => `rounded-lg border px-3 py-2 text-left text-xs font-medium transition ${on ? 'border-emerald-600 bg-emerald-50 text-emerald-800' : 'border-slate-200 bg-white text-slate-700 hover:border-emerald-300'}`;

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4" onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
      <div role="dialog" aria-modal="true" aria-labelledby="create-journey-title" className="flex max-h-[90vh] w-full max-w-3xl flex-col rounded-2xl bg-white shadow-2xl">
        <div className="flex items-start justify-between gap-3 border-b border-slate-200 px-6 py-4">
          <div className="flex items-start gap-3">
            <span className="flex h-9 w-9 items-center justify-center rounded-xl bg-emerald-50 text-emerald-700">{step === 'details' ? <Rocket className="h-4 w-4" /> : <LayoutTemplate className="h-4 w-4" />}</span>
            <div>
              <h2 id="create-journey-title" className="font-display text-lg font-bold text-slate-900">{step === 'details' ? 'Create Journey' : 'Start from a template'}</h2>
              <p className="text-xs text-slate-500">{step === 'details' ? 'Set up a new conversation flow — pick its channel and (optionally) declare its data-use purpose.' : 'Pick a ready journey to customise, or start from a blank canvas.'}</p>
            </div>
          </div>
          <button type="button" onClick={onClose} aria-label="Close" className="rounded-lg p-1.5 text-slate-500 hover:bg-slate-100"><X className="h-5 w-5" /></button>
        </div>

        {step === 'details' ? (
          <div className="flex-1 space-y-5 overflow-y-auto px-6 py-5">
            <section className="space-y-3">
              <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Details</p>
              <div>
                <label htmlFor="cj-name" className="mb-1 block text-sm font-medium text-slate-700">Journey name <span className="text-red-500">*</span></label>
                <input id="cj-name" value={name} onChange={(e) => setName(e.target.value)} maxLength={120} autoFocus placeholder="e.g. Onboarding flow" className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100" />
              </div>
              {showDescription ? (
                <textarea value={description} onChange={(e) => setDescription(e.target.value)} rows={2} maxLength={500} aria-label="Description" placeholder="What is this journey for?" className="w-full resize-none rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-emerald-500" />
              ) : (
                <button type="button" onClick={() => setShowDescription(true)} className="text-xs font-semibold text-emerald-700 hover:underline">+ Add a description</button>
              )}
              <div>
                <p className="mb-1 text-sm font-medium text-slate-700">Channels <span className="font-normal text-slate-400">(up to {MAX_CHANNELS})</span> <span className="text-red-500">*</span></p>
                {channels !== null && channels.length > 0 && channelIds.length === 0 && <p className="mb-1 text-xs text-red-600">Choose at least one channel.</p>}
                {channels === null ? (
                  <p className="text-xs text-slate-500">Loading channels…</p>
                ) : channels.length === 0 ? (
                  <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                    No WhatsApp number is connected yet. A journey needs a channel to run on —{' '}
                    <Link to="/channels" onClick={onClose} className="font-semibold underline">connect a number on Channels</Link> first.
                  </p>
                ) : (
                  <div className="flex flex-wrap gap-2">
                    {channels.map((c) => (
                      <button key={c.id} type="button" aria-pressed={channelIds.includes(c.id)} onClick={() => toggleChannel(c.id)} className={chip(channelIds.includes(c.id))}>
                        {channelIds.includes(c.id) && <Check className="mr-1 inline h-3.5 w-3.5" />}+{c.phone_number}{c.is_default ? ' · default' : ''}
                      </button>
                    ))}
                  </div>
                )}
              </div>
            </section>

            <section className="space-y-3">
              <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Compliance</p>
              <div>
                <p className="mb-1.5 text-sm font-medium text-slate-700">Purpose of journey <span className="font-normal text-slate-400">(optional)</span></p>
                <div className="grid gap-2 sm:grid-cols-3">
                  {JOURNEY_PURPOSES.map((p) => {
                    const on = purposes.includes(p.value);
                    return (
                      <button key={p.value} type="button" aria-pressed={on} onClick={() => setPurposes((list) => (on ? list.filter((x) => x !== p.value) : [...list, p.value]))} className={chip(on)}>
                        {p.label}
                        {'sensitive' in p && p.sensitive && <span className="ml-1 rounded bg-red-100 px-1 text-[10px] font-semibold text-red-700">SENSITIVE</span>}
                      </button>
                    );
                  })}
                </div>
              </div>
              <label className="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3">
                <input type="checkbox" checked={consent} onChange={(e) => setConsent(e.target.checked)} className="mt-0.5 h-4 w-4 accent-emerald-600" />
                <span>
                  <span className="flex items-center gap-1.5 text-sm font-medium text-slate-900"><ShieldCheck className="h-4 w-4 text-emerald-700" /> Take user consent</span>
                  <span className="block text-xs text-slate-500">Adds a consent step right after Start. The customer must tap Yes to continue; No ends the conversation.</span>
                </span>
              </label>
            </section>
          </div>
        ) : (
          <div className="flex min-h-0 flex-1 flex-col gap-3 px-6 py-5">
            <div className="flex flex-wrap items-center gap-2">
              {categories.map((c) => (
                <button key={c} type="button" onClick={() => setCategory(c)} className={`rounded-full px-3 py-1 text-xs font-semibold ${category === c ? 'bg-emerald-600 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200'}`}>{c}</button>
              ))}
              <div className="relative ml-auto w-full sm:w-56">
                <Search className="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" />
                <input value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Search templates" aria-label="Search templates" className="w-full rounded-lg border border-slate-300 py-1.5 pl-8 pr-3 text-xs outline-none focus:border-emerald-500" />
              </div>
            </div>
            <div className="grid min-h-0 flex-1 gap-3 overflow-y-auto sm:grid-cols-2">
              {shown.map((t) => (
                <button key={t.id} type="button" onClick={() => create(t.id)} className="group flex flex-col rounded-2xl border border-slate-200 p-4 text-left transition hover:border-emerald-400 hover:shadow-sm">
                  <span className="w-fit rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-emerald-700">{t.category}</span>
                  <span className="mt-2 font-display text-base font-bold text-slate-900">{t.title}</span>
                  <span className="mt-1 flex-1 text-xs text-slate-500">{t.description}</span>
                  <span className="mt-3 flex items-center gap-1 text-xs font-semibold text-emerald-700">{t.id === 'blank' ? 'Create blank journey' : 'Use this template'} <ArrowRight className="h-3.5 w-3.5 transition group-hover:translate-x-0.5" /></span>
                </button>
              ))}
            </div>
          </div>
        )}

        <div className="flex items-center justify-between gap-3 border-t border-slate-200 px-6 py-3">
          {step === 'details' ? (
            <>
              <button type="button" onClick={onClose} className="rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Cancel</button>
              <button type="button" disabled={!canContinue} onClick={() => setStep('gallery')} className="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50">
                Continue <ArrowRight className="h-4 w-4" />
              </button>
            </>
          ) : (
            <>
              <button type="button" onClick={() => setStep('details')} className="rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Back</button>
              <button type="button" onClick={() => create('blank')} className="rounded-lg border border-emerald-600 px-4 py-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-50">Create blank journey</button>
            </>
          )}
        </div>
      </div>
    </div>
  );
}
