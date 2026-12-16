import { useState } from 'react';
import adsService from '../../services/adsService';
import type { AdLeadForm, InstantFormInput } from '../../types/ads';
import { extractErrorMessage } from '../../utils/apiError';

const input = 'mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-normal text-slate-900';
const action = 'rounded-lg border border-emerald-200 bg-white px-3 py-2 text-xs font-semibold text-emerald-800 disabled:opacity-50';
const presets = {
  'Appointment': { label: 'Which time works best for an appointment?', options: ['Weekday', 'Weekend', 'Flexible'] },
  'Demo': { label: 'How would you prefer a demo?', options: ['Online', 'In person', 'No preference'] },
  'Quote': { label: 'Which product or service would you like a quote for?' },
  'Site visit': { label: 'When would you like to visit?', options: ['This week', 'This weekend', 'Later'] },
  'Callback': { label: 'When should we call you?', options: ['Morning', 'Afternoon', 'Evening'] },
  'Enquiry': { label: 'What would you like to know?' },
};
const extraFields: Record<string, string> = {
  COMPANY_NAME: 'Company name', JOB_TITLE: 'Job title', WEBSITE: 'Business website', WORK_PHONE_NUMBER: 'Work phone',
  WHATSAPP_NUMBER: 'WhatsApp number', POST_CODE: 'Postal code', STATE: 'State', COUNTRY: 'Country', STREET_ADDRESS: 'Street address',
};
const validUrl = (value: string) => { try { const u = new URL(value); return u.protocol === 'https:' && !u.username && !u.password && u.hostname.includes('.'); } catch { return false; } };

export default function InstantFormBuilder({ page, campaign, headline, website, draft, change, busy, setBusy, created }: {
  page: { id: number; name: string }; campaign: string; headline: string; website: string;
  draft?: InstantFormInput; change: (data: InstantFormInput | undefined) => void;
  busy: boolean; setBusy: (v: boolean) => void; created: (form: AdLeadForm) => void;
}) {
  const [reviewed, setReviewed] = useState<InstantFormInput>();
  const preview = reviewed === draft;
  const [error, setError] = useState('');
  const [note, setNote] = useState('');
  const [policy, setPolicy] = useState('');
  const [hosting, setHosting] = useState(false);
  const start = () => {
    setNote(''); setError(''); setReviewed(undefined);
    change({ name: (campaign + ' Lead Form').trim().slice(0, 100), locale: 'EN_GB', mode: 'volume', intro: headline.slice(0, 60),
      description: headline ? 'Share your contact details so our team can follow up on your enquiry.' : '',
      privacy_url: '', email: 'personal', city: false, otp: 'NOT_ENABLED', questions: [], thanks: 'Thank you for your enquiry',
      follow_up: validUrl(website) ? website : '' });
  };
  if (!draft) return <div className="space-y-2">
    {note && <p role="status" className="text-xs text-emerald-800">{note}</p>}
    <button type="button" disabled={busy} onClick={start} className={action}>+ Create instant form</button>
  </div>;

  const set = (patch: Partial<InstantFormInput>) => { change({ ...draft, ...patch }); setError(''); };
  const questions = draft.questions;
  const fields = draft.extra_fields ?? [];
  const consent = draft.consent;
  const completion = draft.completion ?? (draft.follow_up ? 'VIEW_WEBSITE' : 'NONE');
  const hostPolicy = async () => {
    if (!policy.trim() || busy) return;
    setBusy(true); setError(''); setHosting(true);
    try {
      const published = await adsService.publishLanding({ kind: 'privacy', facebook_page_id: page.id,
        headline: 'Privacy policy', primary_text: policy.trim(), media_url: null, cover_url: null, whatsapp: null });
      set({ privacy_url: published.url });
      setPolicy('');
    } catch (err) { setError(extractErrorMessage(err, 'Could not publish this privacy policy.')); }
    finally { setBusy(false); setHosting(false); }
  };
  const edit = (index: number, q: InstantFormInput['questions'][number]) => set({ questions: questions.map((old, i) => i === index ? q : old) });
  const review = () => {
    if (!draft.name.trim()) return setError('Give the form a name.');
    if (!!draft.intro.trim() !== !!draft.description.trim()) return setError('Complete both intro fields or clear both.');
    if (!validUrl(draft.privacy_url)) return setError('Enter the advertiser’s public HTTPS privacy policy URL.');
    if (consent && (!consent.notice.trim() || !consent.checkbox.trim())) return setError('Complete both consent fields.');
    if (completion === 'CALL_BUSINESS' && !/^\+[1-9]\d{6,14}$/.test(draft.business_phone ?? '')) return setError('Enter a phone number with + and country code.');
    if (['BOOK_ON_WEBSITE', 'VIEW_WEBSITE'].includes(completion) && !validUrl(draft.follow_up)) return setError('Use HTTPS for the thank-you link.');
    const unique = (values: string[]) => new Set(values.map(v => v.trim().toLowerCase())).size === values.length;
    if (questions.some(q => q.conditional_questions_group_id !== undefined && !/^[1-9]\d{0,31}$/.test(q.conditional_questions_group_id))) return setError('Enter a valid Meta conditional group ID.');
    if (questions.some(q => !q.label.trim() || (q.options && (!unique(q.options) || q.options.length < 2 || q.options.length > 10 || q.options.some(v => !v.trim() || v.length > 80))))
      || !unique(questions.map(q => q.label))) return setError('Use distinct questions and 2–10 distinct choices of up to 80 characters for each list.');
    setError(''); setReviewed(draft);
  };
  const publish = async () => {
    if (busy) return;
    setBusy(true); setError('');
    try {
      const form = await adsService.publishForm(page.id, draft);
      created(form);
      setNote(form.name + ' was created on ' + page.name + ' and selected. The campaign has not been launched.');
    } catch (err) {
      setError(extractErrorMessage(err, 'Could not confirm publication. Refresh the form list before trying again.'));
    } finally { setBusy(false); }
  };
  return <fieldset disabled={busy} className="min-w-0 space-y-3 rounded-xl border border-emerald-200 bg-emerald-50/40 p-4 text-sm text-slate-800">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <strong>{preview ? 'Form preview' : 'New instant form'} · {page.name}</strong>
      <button type="button" className="text-xs underline" onClick={() => change(undefined)}>Discard form draft</button>
    </div>
    {preview ? <>
      <div className="mx-auto max-w-sm space-y-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <p className="text-center text-xs text-slate-500">{page.name} · {draft.locale} · {draft.mode === 'quality' ? 'Higher intent' : 'More volume'}</p>
        <p className="text-center text-base font-semibold">{draft.intro || draft.name}</p>
        <p>{draft.description}</p>
        {['Full name', 'Phone number', ...(draft.email === 'none' ? [] : [draft.email === 'work' ? 'Work email' : 'Email']), ...(draft.city ? ['City'] : []), ...fields.map(f => extraFields[f])].map(label =>
          <div key={label} className="rounded-lg bg-slate-50 p-2 text-slate-600">{label}</div>)}
        {draft.otp !== 'NOT_ENABLED' && <p>Phone verification · {draft.otp === 'OTP_REQUIRED' ? 'Required' : 'Optional'}</p>}
        {questions.map(q => <div key={q.label}><strong>{q.label}</strong><p>{q.conditional_questions_group_id ? 'Conditional group ' + q.conditional_questions_group_id : q.options?.join(' · ') || 'Short answer'}</p></div>)}
        <a target="_blank" rel="noopener noreferrer" className="block text-blue-700 underline" href={draft.privacy_url}>Privacy policy</a>
        {consent && <div>{consent.notice}<p>☐ {consent.checkbox} ({consent.required ? 'Required' : 'Optional'})</p></div>}
        <div className="border-t pt-2">{draft.thanks}
          {completion === 'CALL_BUSINESS' && <p>Call {draft.business_phone}</p>}
          {draft.follow_up && <a className="block text-blue-700 underline" href={draft.follow_up} target="_blank" rel="noopener noreferrer">{completion === 'BOOK_ON_WEBSITE' ? 'Book now' : 'View website'}</a>}
        </div>
      </div>
      <p className="text-xs">Publishing creates a reusable form on {page.name}. This preview illustrates the questions. Meta controls the final layout.</p>
      <div className="flex flex-wrap gap-2">
        <button type="button" className={action} onClick={() => setReviewed(undefined)}>Edit form</button>
        <button type="button" className="rounded-lg bg-emerald-700 px-4 py-2 font-semibold text-white" onClick={publish}>{busy ? 'Publishing…' : 'Publish form to Meta'}</button>
      </div>
    </> : <>
      <button type="button" className={action} onClick={() => document.getElementById('ad-autofill')?.scrollIntoView({ block: 'center' })}>Use AI to draft ad & questions</button>
      <label className="block">Form name<input className={input} maxLength={100} value={draft.name} onChange={e => set({ name: e.target.value })} /></label>
      <div className="grid gap-3 sm:grid-cols-2">
        <label>Form type<select className={input} value={draft.mode} onChange={e => set({ mode: e.target.value as InstantFormInput['mode'] })}>
          <option value="volume">More volume</option><option value="quality">Higher intent</option>
        </select></label>
        <label>Standard field language<select className={input} value={draft.locale} onChange={e => set({ locale: e.target.value as InstantFormInput['locale'] })}>
          <option value="EN_GB">English (UK)</option><option value="EN_US">English (US)</option><option value="HI_IN">हिन्दी</option>
        </select></label>
      </div>
      <label className="block">Intro title (optional)<input className={input} value={draft.intro} maxLength={60} onChange={e => set({ intro: e.target.value })} /></label>
      <label className="block">How will you use their details?<textarea className={input} value={draft.description} maxLength={300} onChange={e => set({ description: e.target.value })} /></label>
      <p className="font-medium">Contact details · Full name and phone</p>
      <div className="grid gap-3 sm:grid-cols-2">
        <label>Email<select className={input} value={draft.email} onChange={e => set({ email: e.target.value as InstantFormInput['email'] })}>
          <option value="personal">Email address</option><option value="work">Work email only</option><option value="none">Skip email</option>
        </select></label>
        <label>Lead phone verification<select className={input} value={draft.otp} onChange={e => set({ otp: e.target.value as InstantFormInput['otp'] })}>
          <option value="NOT_ENABLED">Off</option><option value="OTP_OPTIONAL">Optional OTP</option><option value="OTP_REQUIRED">Require OTP</option>
        </select></label>
      </div>
      <label className="flex gap-2"><input type="checkbox" checked={draft.city} onChange={e => set({ city: e.target.checked })} />Ask for city</label>
      <details className="rounded-lg border bg-white p-3">
        <summary className="cursor-pointer font-medium">More contact and business fields ({fields.length})</summary>
        <p className="my-2 text-xs">Only ask for details you need for this request.</p>
        <div className="grid gap-2 sm:grid-cols-2">{Object.entries(extraFields).map(([value, label]) =>
          <label className="flex gap-2" key={value}><input type="checkbox" checked={fields.includes(value)}
            onChange={e => set({ extra_fields: e.target.checked ? [...fields, value] : fields.filter(f => f !== value) })} />{label}</label>)}</div>
      </details>
      <label className="flex gap-2"><input type="checkbox" checked={!!consent} onChange={e => set({ consent: e.target.checked ? { notice: '', checkbox: '', required: false } : undefined })} />Add a consent checkbox</label>
      {consent && <div className="space-y-2">
        <label className="block">Approved disclosure<textarea className={input} maxLength={500} value={consent.notice} onChange={e => set({ consent: { ...consent, notice: e.target.value } })} /></label>
        <label className="block">Consent checkbox text<input className={input} maxLength={150} value={consent.checkbox} onChange={e => set({ consent: { ...consent, checkbox: e.target.value } })} /></label>
        <label><input type="checkbox" checked={consent.required} onChange={e => set({ consent: { ...consent, required: e.target.checked } })} /> Require consent to submit</label>
      </div>}
      <div className="flex flex-wrap items-center gap-2">
        <strong>Add a question</strong>
        {Object.entries(presets).map(([name, q]) => <button key={name} disabled={questions.length >= 5} type="button" className={action} onClick={() => set({ questions: [...questions, q] })}>{name}</button>)}
        <button type="button" disabled={questions.length >= 5} className={action} onClick={() => set({ questions: [...questions, { label: '' }] })}>+ Custom</button>
      </div>
      {questions.map((q, i) => <div key={i} className="space-y-2 rounded-lg border bg-white p-3">
        <label>Question {i + 1}<input className={input} maxLength={100} value={q.label} onChange={e => edit(i, { ...q, label: e.target.value })} /></label>
        <div className="flex justify-between gap-2">
          <label><input type="checkbox" disabled={q.conditional_questions_group_id !== undefined} checked={!!q.options} onChange={e => edit(i, { ...q, options: e.target.checked ? [''] : undefined })} /> Multiple choice</label>
          <label><input type="checkbox" disabled={!!q.options} checked={q.conditional_questions_group_id !== undefined} onChange={e => edit(i, { ...q, conditional_questions_group_id: e.target.checked ? '' : undefined })} /> Reuse conditional answers</label>
          <button className="text-xs text-red-700" type="button" onClick={() => set({ questions: questions.filter((_, index) => index !== i) })}>Remove question</button>
        </div>
        {q.conditional_questions_group_id !== undefined && <label className="block">Meta conditional question group ID
          <input className={input} inputMode="numeric" maxLength={32} value={q.conditional_questions_group_id} onChange={e => edit(i, { ...q, conditional_questions_group_id: e.target.value.trim() })} />
          Use an existing group for this Page. Check the branching in Meta before running the ad.</label>}
        {q.options && <label className="block">One option per line<textarea className={input} value={q.options.join('\n')} onChange={e => edit(i, { ...q, options: e.target.value.split('\n') })} /></label>}
      </div>)}
      <label className="block">Advertiser privacy policy URL *<input className={input} type="url" placeholder="https://yourbusiness.com/privacy" value={draft.privacy_url} onChange={e => set({ privacy_url: e.target.value.trim() })} /></label>
      {validUrl(draft.privacy_url) && <a className="block text-xs text-emerald-800 underline" href={draft.privacy_url} target="_blank" rel="noopener noreferrer">Open privacy policy</a>}
      <details className="rounded-lg border bg-white p-3">
        <summary className="cursor-pointer text-xs font-semibold text-emerald-800">No website? Host your privacy policy on WapHub</summary>
        <p className="my-2 text-xs">Paste your approved policy for {page.name}. Publishing creates a public page immediately and fills the URL above. Keep it published while the form is in use. Unsaved policy text stays here only.</p>
        <textarea aria-label="Approved privacy policy" maxLength={12000} rows={5} className={input} value={policy} onChange={e => setPolicy(e.target.value)} />
        <button type="button" className={action} disabled={!policy.trim()} onClick={hostPolicy}>{hosting ? 'Publishing policy…' : 'Publish privacy policy'}</button>
      </details>
      <label className="block">Thank-you title<input className={input} value={draft.thanks} maxLength={60} onChange={e => set({ thanks: e.target.value })} /></label>
      <label className="block">After submission<select className={input} value={completion}
        onChange={e => set({ completion: e.target.value as InstantFormInput['completion'], follow_up: '', business_phone: undefined })}>
        <option value="NONE">Thank you only</option><option value="VIEW_WEBSITE">View website</option>
        <option value="BOOK_ON_WEBSITE">Book on website</option><option value="CALL_BUSINESS">Call business</option>
      </select></label>
      {completion === 'CALL_BUSINESS' && <label className="block">Business phone with country code<input className={input} type="tel" placeholder="+91…" value={draft.business_phone ?? ''} onChange={e => set({ business_phone: e.target.value.trim() })} /></label>}
      {['VIEW_WEBSITE', 'BOOK_ON_WEBSITE'].includes(completion) && <label className="block">Website after submission<input className={input} type="url" value={draft.follow_up} onChange={e => set({ follow_up: e.target.value.trim() })} /></label>}
      <button className={action} type="button" onClick={review}>Preview instant form</button>
    </>}
    {error && <p role="alert" className="text-sm text-red-700">{error}</p>}
  </fieldset>;
}
