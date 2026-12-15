import { useState } from 'react';
import aiService from '../../services/aiService';
import type { AdBrief, AdCopyTone, AiAdDraft } from '../../types/ai';
import { AD_CTA_LABELS, AD_OBJECTIVE_LABELS, type AdFormat, type AdObjective } from '../../types/ads';
import { extractErrorMessage } from '../../utils/apiError';

const control = 'mt-1 block w-full rounded-lg border border-slate-300 bg-white p-2 text-sm';
const action = 'rounded-lg bg-emerald-700 px-3 py-2 font-semibold text-white disabled:opacity-50';
const intents = ['Qualified enquiry', 'Visit a physical location', 'Request an appointment', 'Request a quote',
  'Schedule a demo or trial', 'Request a callback', 'Booking enquiry', 'Other'];

type Settings = { ai_language: string; ai_intent: string; ai_custom: string; ai_audience: string };

export default function AdAutofill({ name, industry, offer, objective, tone, locations, format, cards, includeForm, apply, disabled, settings, edit }: {
  settings: Settings; edit: (changes: Partial<Settings>) => void;
  name: string; industry: string; offer: string; objective: AdObjective; tone: AdCopyTone;
  locations: string[]; format: AdFormat; cards?: number; includeForm: boolean; disabled: boolean;
  apply: (draft: AiAdDraft, language: string) => void;
}) {
  const { ai_language: language, ai_intent: intent, ai_custom: custom, ai_audience: audience } = settings;
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [preview, setPreview] = useState<{ brief: string; draft: AiAdDraft }>();
  const [applied, setApplied] = useState('');
  if (format === 'post') return <p className="mt-3 text-xs">The selected post supplies its own copy.</p>;

  const lead = objective === 'LEAD_GENERATION';
  const brief: AdBrief = {
    business_name: name.trim(), target_industry: industry.trim(), target_goal: 'PAID_LEAD_AD',
    offer_details: offer.trim(), objective, language, tone, format, include_form: includeForm,
    intent: lead ? (intent === 'Other' ? custom.trim() : intent) : AD_OBJECTIVE_LABELS[objective],
    audience: audience.trim(), locations: locations.filter(Boolean).slice(0, 8).map(x => x.slice(0, 100)),
    ...(format === 'carousel' ? { card_count: cards ?? 0 } : {}),
  };
  const key = JSON.stringify(brief);
  const draft = preview?.brief === key ? preview.draft : undefined;
  const generate = async () => {
    setApplied(''); setError('');
    if (!brief.business_name || !brief.target_industry || !brief.intent) return setError('Enter the business, industry and desired action first.');
    if (format === 'carousel' && (!cards || cards < 2)) return setError('Add the carousel cards below first.');
    setBusy(true);
    try {
      const result = await aiService.autofill(brief);
      setPreview({ brief: key, draft: result.draft });
    } catch (err) { setError(extractErrorMessage(err, 'Could not create a draft. Your edits are safe.')); }
    finally { setBusy(false); }
  };
  return <fieldset id="ad-autofill" disabled={disabled || busy} className="my-3 min-w-0 space-y-3 rounded-lg border border-emerald-200 bg-white p-3 text-xs text-slate-800">
    <div><strong className="text-sm">AI autofill · {AD_OBJECTIVE_LABELS[objective]}</strong>
      <p className="mt-1">Tailor the copy to {name || 'your business'} and review before applying. Uses AI credits. Nothing is published.</p>
    </div>
    <div className="grid gap-3 sm:grid-cols-2">
      {lead && <label>Desired action<select className={control} value={intent} onChange={e => edit({ ai_intent: e.target.value })}>
        {intents.map(i => <option key={i}>{i}</option>)}</select></label>}
      {lead && intent === 'Other' && <label>What should the customer do?<input className={control} value={custom} maxLength={120} onChange={e => edit({ ai_custom: e.target.value })} /></label>}
      <label>Copy language<select className={control} value={language} onChange={e => edit({ ai_language: e.target.value })}>
        <option>English</option><option>Hindi</option><option>Hinglish</option></select></label>
      <label className={lead ? 'sm:col-span-2' : ''}>Audience and needs (optional)
        <input className={control} value={audience} maxLength={200} placeholder="Who is this for and what problem can you solve?" onChange={e => edit({ ai_audience: e.target.value })} /></label>
    </div>
    {lead && !includeForm && <p>To draft a new form, choose “Create instant form” below. Existing forms stay unchanged.</p>}
    <button type="button" className={action} onClick={generate}>{busy ? 'Writing…' : includeForm ? 'Draft ad & instant form with AI' : 'Draft ad with AI'}</button>
    {error && <p role="alert" className="text-red-700">{error}</p>}
    {draft && <div className="space-y-2 rounded-lg bg-slate-50 p-3">
      <strong className="text-sm">{draft.headline}</strong><p className="whitespace-pre-line">{draft.primary_text}</p>
      <p>Button · {AD_CTA_LABELS[draft.button]}</p>
      {draft.card_headlines?.map((s, i) => <p key={i}>Card {i + 1} · {s}</p>)}
      {draft.greeting && <><p>Greeting · {draft.greeting}</p><p>Customer message · {draft.customer_message}</p></>}
      {draft.form && <div className="space-y-1 border-t pt-2"><strong>{draft.form.name}</strong>
        <p>{draft.form.intro}</p><p>{draft.form.description}</p>
        {draft.form.questions.map(q => <p key={q.label}>{q.label} · {q.options?.join(' / ')}</p>)}
        <p>{draft.form.thanks}</p></div>}
      <p>Check all claims. Applying replaces ad copy{draft.form ? ' and draft form text and questions' : ''}. You can still edit before publishing.</p>
      <button className={action} type="button" onClick={() => {
        apply(draft, language); setPreview(undefined);
        setApplied(draft.form ? 'Ad and form filled. Review the questions and privacy policy below.' : 'Ad copy filled. Review it below.');
      }}>{draft.form ? 'Autofill ad & form' : 'Autofill ad'}</button>
    </div>}
    {applied && <p role="status" className="text-emerald-800">{applied}</p>}
  </fieldset>;
}
