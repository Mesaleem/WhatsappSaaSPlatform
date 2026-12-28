import { useEffect, useRef, useState } from 'react';
import { Sparkles } from 'lucide-react';
import adsService from '../../services/adsService';
import aiService from '../../services/aiService';
import mediaService from '../../services/mediaService';
import { AD_OBJECTIVE_LABELS, type AdObjective, type AdLocation, type AdTargetingOption } from '../../types/ads';
import type { CampaignDraft } from '../../types/ai';
import type { UploadedMedia } from '../../types/media';
import { extractErrorMessage } from '../../utils/apiError';

type Area = CampaignDraft['areas'][number];
const normalize = (s: string) => s.trim().toLowerCase().replace(/\s+/g, ' ');

// Never use invented Meta IDs or silently pick the first result for an ambiguous place.
export function matchArea(area: Area, rows: AdLocation[]) {
  const matches = rows.filter(row => {
    const parts = row.name.split(',').map(normalize);
    return ['city', 'neighborhood', 'subcity', 'zip'].includes(row.type) && row.key &&
      row.country_code?.toUpperCase() === area.country_code && parts[0] === normalize(area.name) &&
      (!area.region || (row.region ? normalize(row.region) === normalize(area.region) : parts.includes(normalize(area.region))));
  });
  return matches.length === 1 ? matches[0] : undefined;
}

// Keep qualifiers. "Real Estate (band)" is not a match for "Real estate".
export function matchInterest(term: string, rows: AdTargetingOption[]) {
  const exact = rows.filter(row => /^\d{1,64}$/.test(row.id) && normalize(row.name) === normalize(term));
  if (new Set(exact.map(row => row.id)).size !== 1) return undefined;
  return { id: exact[0].id, name: exact[0].name };
}

async function resolveInterests(draft: CampaignDraft) {
  // Older servers return only industry. Respect an explicit empty list.
  const terms = [...new Set((draft.interests ?? [draft.industry]).map(term => term.trim()))]
    .filter(term => term.length >= 2 && term.length <= 100).slice(0, 5);
  const matches = await Promise.all(terms.map(async term => {
    try { return matchInterest(term, await adsService.targetingSearch('interests', term)); }
    catch { return undefined; }
  }));
  return {
    interests: matches.filter((row): row is NonNullable<typeof row> => !!row)
      .filter((row, i, all) => all.findIndex(other => other.id === row.id) === i),
    unmatched: terms.filter((_, i) => !matches[i]),
  };
}

export function nextStart(time: string, now = new Date()) {
  const [hour, minute] = time.split(':').map(Number);
  const next = new Date(now);
  next.setHours(hour, minute, 0, 0);
  if (next.getTime() < now.getTime() + 30 * 60000) next.setDate(next.getDate() + 1);
  const pad = (value: number) => String(value).padStart(2, '0');
  return next.getFullYear() + '-' + pad(next.getMonth() + 1) + '-' + pad(next.getDate()) + 'T' + time;
}

export type CampaignPlan = {
  draft: CampaignDraft;
  targeting: Awaited<ReturnType<typeof resolveInterests>>;
  locations: AdLocation[];
  start: string;
  media?: UploadedMedia;
  language: string;
  website?: string;
  privacy?: string;
  objective: AdObjective;
  pageId: number | null;
};

type Props = {
  objective: AdObjective;
  hasForm: boolean;
  pageId: number | null;
  busy: boolean;
  setBusy: (value: boolean) => void;
  apply: (plan: CampaignPlan) => void;
  language: string;
};
const input = 'mt-1 block w-full rounded-lg border border-slate-300 bg-white p-2 text-sm font-normal';

export default function CampaignAssistant({ objective, hasForm, pageId, busy, setBusy, apply, language: initialLanguage }: Props) {
  const [notes, setNotes] = useState('');
  const [language, setLanguage] = useState(initialLanguage);
  const [intent, setIntent] = useState('Qualified enquiry');
  const [withForm, setWithForm] = useState(!hasForm);
  const [file, setFile] = useState<File>();
  const [uploaded, setUploaded] = useState<UploadedMedia>();
  const [readPhoto, setReadPhoto] = useState(true);
  const [error, setError] = useState('');
  const [progress, setProgress] = useState('');
  const [generated, setReview] = useState<CampaignPlan>();
  const review = generated?.objective === objective && generated.pageId === pageId ? generated : undefined;
  const active = useRef(true);
  useEffect(() => {
    active.current = true;
    return () => { active.current = false; };
  }, []);
  const lead = objective === 'LEAD_GENERATION';
  const include = lead && withForm;

  async function generate() {
    if (busy || !notes.trim()) return;
    setBusy(true);
    setReview(undefined);
    setError('');
    try {
      let media = uploaded;
      if (file && !media) {
        setProgress('Uploading photo…');
        media = await mediaService.upload(file);
        if (!active.current) return;
        if (media.type !== 'image') throw new Error('Choose an image.');
        setUploaded(media);
      }
      setProgress('Writing your campaign…');
      const { draft } = await aiService.campaign({
        objective, language, intent: lead ? intent : AD_OBJECTIVE_LABELS[objective],
        offer_details: notes.trim(), include_form: include,
        ...(media && readPhoto ? { image_path: media.path } : {}),
      });
      if (!active.current) return;
      setProgress('Checking areas and interests with Meta…');
      const [results, targeting] = await Promise.all([
        Promise.all(draft.areas.map(async area => {
          try { return matchArea(area, await adsService.locations(area.name)); }
          catch { return undefined; }
        })),
        resolveInterests(draft),
      ]);
      if (!active.current) return;
      const locations = results.filter((row): row is AdLocation => !!row)
        .filter((row, i, all) => all.findIndex(other => other.key === row.key && other.type === row.type) === i);
      // Destinations must come verbatim from the advertiser. Never send people to an AI-invented URL.
      const urls = [...new Set((notes.match(/https:\/\/[^\s<>"']+/gi) ?? []).map(s => s.replace(/[.,)]+$/, '')))]
        .filter(raw => {
          try {
            const url = new URL(raw);
            return !url.username && !url.password && url.hostname.includes('.') &&
              !/(^|\.)(facebook\.com|instagram\.com|wa\.me|fb\.me|fb\.com)$/i.test(url.hostname);
          } catch { return false; }
        });
      const policies = urls.filter(url => /privacy/i.test(url));
      const sites = urls.filter(url => !policies.includes(url));
      const website = sites.length === 1 ? sites[0] : undefined;
      const privacy = policies.length === 1 ? policies[0] : undefined;
      const plan = { draft, locations, targeting, language, media, website, privacy, start: nextStart(draft.start_time), objective, pageId };
      apply(plan);
      setReview(plan);
    } catch (err) {
      if (!active.current) return;
      const code = (err as {response?: {data?: {error_code?: string}}})?.response?.data?.error_code;
      const help: Record<string, string> = {
        AI_PROVIDER_NOT_CONFIGURED: 'Ask the Super Admin to select an enabled AI provider with a saved key.',
        AI_PROVIDER_UNAVAILABLE: 'Ask the Super Admin to check the enabled AI provider and model.',
        AI_PROVIDER_FAILED: file && readPhoto ? 'Check that the configured model accepts images, or uncheck photo analysis and retry with the text.' : 'Ask the Super Admin to check the provider key, model and quota.',
        AI_MALFORMED_RESPONSE: 'The AI returned an incomplete draft. Check the brief and try again.',
        INSUFFICIENT_CREDITS: 'Check the available daily credits and AI wallet, or shorten the brief.',
      };
      setError([extractErrorMessage(err, 'Could not prepare the campaign.'), code && help[code]].filter(Boolean).join(' '));
    } finally {
      if (active.current) { setProgress(''); setBusy(false); }
    }
  }

  return <fieldset disabled={busy} className="min-w-0 space-y-3 rounded-xl border border-emerald-100 bg-emerald-50/40 p-4 text-sm text-slate-800">
    <div><h3 className="flex items-center gap-2 font-semibold"><Sparkles size={17} /> Campaign from a brief</h3>
      <p className="mt-1 text-xs text-slate-600">Include the offer, area, benefits and any website link.</p>
    </div>
    <label className="block font-medium">Client brief
      <textarea className={input} rows={4} maxLength={8000} value={notes} onChange={e => { setNotes(e.target.value); setReview(undefined); }}
        placeholder="Paste a WhatsApp message, product details or service description…" />
      <span className="block text-right text-xs text-slate-500">{notes.length} / 8000</span>
    </label>
    <div className="grid gap-3 sm:grid-cols-2">
      <label className="font-medium">Ad photo (optional)
        <input type="file" className={input} accept="image/jpeg,image/png,image/webp" onChange={e => {
          const next = e.target.files?.[0];
          setUploaded(undefined); setReview(undefined); setError('');
          if (next && (next.size > 8 * 1024 * 1024 || !['image/jpeg','image/png','image/webp'].includes(next.type))) {
            e.target.value = ''; setFile(undefined); setError('Choose a JPEG, PNG or WebP photo up to 8 MB.'); return;
          }
          setFile(next);
        }} /></label>
      <label className="font-medium">Ad language<select className={input} value={language} onChange={e => { setLanguage(e.target.value); setReview(undefined); }}>
        <option>English</option><option>Hindi</option><option>Hinglish</option></select></label>
      {file && <label className="sm:col-span-2"><input type="checkbox" checked={readPhoto} onChange={e => { setReadPhoto(e.target.checked); setReview(undefined); }} /> Analyse the uploaded photo with the AI provider</label>}
      {lead && <>
        <label className="font-medium">Lead goal<select className={input} value={intent} onChange={e => { setIntent(e.target.value); setReview(undefined); }}>
          {['Qualified enquiry', 'Visit a physical location', 'Request a quote', 'Request an appointment', 'Schedule a demo or trial', 'Request a callback', 'Booking enquiry'].map(label => <option key={label}>{label}</option>)}
        </select></label>
        <label className="self-center"><input type="checkbox" checked={withForm} onChange={e => { setWithForm(e.target.checked); setReview(undefined); }} /> Draft a new Instant Form
          <span className="mt-1 block text-xs text-slate-600">{include ? 'Review the questions and privacy policy before publishing in step 3.' : 'Keep your form or choose an existing one or create one manually in step 3.'}</span>
        </label>
      </>}
    </div>
    <p className="text-xs text-slate-600">Uses AI credits. Replaces areas and AI interests, keeps manual interests. Nothing is published.</p>
    {include && !pageId && <p>Choose a connected Facebook Page to draft a form.</p>}
    {objective === 'VIDEO_VIEWS' && <p>Use a photo for reference here and attach your video in step 3.</p>}
    <button type="button" className="w-full rounded-lg sm:w-auto bg-emerald-700 px-4 py-2 font-semibold text-white disabled:opacity-50" onClick={generate}
      disabled={busy || !notes.trim() || (include && !pageId)}>{progress || 'Autofill campaign'}</button>
    {error && <p role="alert" className="text-red-700">{error}</p>}
    {review && <div role="status" className="space-y-2 rounded-lg border border-slate-200 bg-white p-4">
      <strong>{review.draft.headline}</strong>
      <details>
        <summary className="cursor-pointer text-sm font-medium text-emerald-800">Preview ad copy</summary>
        <p className="mt-2 whitespace-pre-line">{review.draft.primary_text}</p>
      </details>
      <p>Selected areas · {review.locations.map(row => row.name).join(' · ') || 'Choose locations in step 2'}</p>
      {review.draft.areas.length > review.locations.length && <p className="text-amber-800">Check unmatched or ambiguous suggestions in step 2. Suggested areas · {review.draft.areas.map(a => a.name).join(', ')}</p>}
      <p>Matched interests · {review.targeting.interests.map(row => row.name).join(' · ') || 'No automatic selections'}</p>
      {review.targeting.unmatched.length > 0 && <p className="text-amber-800">Review in step 2 · {review.targeting.unmatched.join(', ')}</p>}
      <p>Suggested local start · {review.start.replace('T',' ')} · {review.draft.rationale}</p>
      {review.draft.form && <p>Form draft · {review.draft.form.name} · {review.draft.form.questions.map(q => q.label).join(' · ')}</p>}
      {lead && !review.website && <p>For lead ads, confirm the website or create a WapHub landing page in step 3.</p>}
      <p className="text-xs text-emerald-800">Check your account, Page and budget. Review targeting in step 2 and creative in step 3.</p>
    </div>}
  </fieldset>;
}
