import { useState } from 'react';
import { ExternalLink, Globe, Loader2, Trash2 } from 'lucide-react';
import { inputClass } from '../common/Card';
import adsService, { type AdLandingPage, type LandingCreative } from '../../services/adsService';
import { extractErrorMessage } from '../../utils/apiError';

// Only suggest a number explicitly advertised for WhatsApp in the public ad copy.
function suggestedNumber(copy: string) {
  const match = copy.match(/\bwhats\s*app\s*[:\-–]?\s*(\+?\d[\d ()-]{6,20}\d)/i);
  if (!match) return '';
  const digits = match[1].replace(/\D/g, '');
  if (/^[6-9]\d{9}$/.test(digits)) return '91' + digits;
  return /^(91[6-9]\d{9})$/.test(digits) || match[1].startsWith('+') ? digits : '';
}

export function LandingGenerator({ creative, url, onLink, busy, onBusy, disabled }: {
  creative: LandingCreative;
  url: string;
  onLink: (url: string) => void;
  busy: boolean;
  onBusy: (busy: boolean) => void;
  disabled: boolean;
}) {
  const [number, setNumber] = useState<string | null>(null);
  const [error, setError] = useState('');
  const [last, setLast] = useState<{ url: string; snapshot: string } | null>(null);
  const phone = number ?? suggestedNumber(creative.primary_text);
  const payload = { ...creative, whatsapp: phone.replace(/[+\s()-]/g, '') || null };
  const published = last?.url === url;
  const changed = published && last.snapshot !== JSON.stringify(payload);
  const preview = /^https?:\/\/[^/]+\/(?:[^/?#]+\/)*landing\/[a-z0-9-]{20,100}$/i.test(url);

  async function generate() {
    if (busy || disabled) return;
    if (!creative.facebook_page_id) return setError('Choose a connected Facebook Page in step 1 first.');
    if (!creative.headline.trim() || !creative.primary_text.trim()) return setError('Fill in Headline and Primary Text first.');
    if (phone.trim() && !/^[1-9]\d{7,14}$/.test(payload.whatsapp ?? '')) return setError('Enter the WhatsApp number with country code, or leave it blank.');
    setError('');
    onBusy(true);
    try {
      const page = await adsService.publishLanding(payload);
      setLast({ url: page.url, snapshot: JSON.stringify(payload) });
      onLink(page.url);
    } catch (err) {
      setError(extractErrorMessage(err, 'Could not publish the landing page. Your website address is unchanged.'));
    } finally {
      onBusy(false);
    }
  }

  return (
    <section className="space-y-3 rounded-xl border border-emerald-200 bg-emerald-50/50 p-4 text-sm text-slate-700">
      <h3 className="flex items-center gap-2 font-semibold text-emerald-950"><Globe className="h-4 w-4" />No website? Generate a landing page</h3>
      <p className="text-xs leading-5">One click publishes your Facebook Page name, headline, primary text and uploaded media on a public page and fills in Website address. Your ad still opens the instant form.</p>
      <label className="block text-xs font-medium">
        Public WhatsApp number with country code (optional)
        <input type="tel" value={phone} disabled={busy} onChange={(e) => setNumber(e.target.value)}
          placeholder="Leave blank to link to your Facebook Page" className={inputClass} />
      </label>
      <div className="flex flex-wrap items-center gap-3">
        <button type="button" onClick={generate} disabled={busy || disabled}
          className="inline-flex items-center gap-2 rounded-lg bg-emerald-700 px-4 py-2 font-semibold text-white hover:bg-emerald-800 disabled:opacity-60">
          {busy && <Loader2 className="h-4 w-4 animate-spin" />}
          {busy ? 'Publishing…' : preview ? 'Regenerate landing page' : 'Generate landing page'}
        </button>
        {preview && <a className="inline-flex items-center gap-1 font-medium text-emerald-800 underline" target="_blank" rel="noopener noreferrer" href={url}>Preview page <ExternalLink className="h-3 w-3" /></a>}
      </div>
      {preview && <p className="text-xs" role="status">{changed ? 'Your creative has changed. Regenerate to publish the new details.' : 'Check the preview before launching. Changes to your ad only appear on a new page after you regenerate.'}</p>}
      {error && <p role="alert" className="text-xs text-red-700">{error}</p>}
    </section>
  );
}

export function PublishedPages() {
  const [items, setItems] = useState<AdLandingPage[]>([]);
  const [open, setOpen] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [page, setPage] = useState(1);
  const [more, setMore] = useState(false);

  async function load(n: number) {
    setBusy(true);
    setError('');
    try {
      const result = await adsService.landingPages(n);
      setItems(result.data);
      setPage(n);
      setMore(result.more);
    } catch (err) {
      setError(extractErrorMessage(err, 'Could not load landing pages.'));
    } finally {
      setBusy(false);
    }
  }

  async function remove(item: AdLandingPage) {
    if (!window.confirm('Unpublish “' + item.headline + '”? Its link will stop working for every ad and draft using it.')) return;
    setBusy(true);
    try {
      await adsService.unpublishLanding(item.id);
      await load(items.length === 1 && page > 1 ? page - 1 : page);
    } catch (err) {
      setError(extractErrorMessage(err, 'Could not unpublish this page.'));
      setBusy(false);
    }
  }

  return (
    <div className="mb-4 text-sm text-slate-700">
      <button type="button" aria-expanded={open} disabled={busy} className="inline-flex items-center gap-2 font-semibold text-emerald-800"
        onClick={() => { if (!open) void load(1); setOpen(!open); }}>
        <Globe className="h-4 w-4" />Published landing pages {open ? '−' : '+'}
      </button>
      {open && <div className="mt-2 space-y-3 rounded-xl border border-slate-200 bg-white p-4">
        {busy && <p role="status">Loading…</p>}
        {error && <p role="alert" className="text-red-700">{error}</p>}
        {!busy && !error && items.length === 0 && <p>Generate a public page in the creative step of a lead campaign.</p>}
        {items.map((item) => <div key={item.id} className="flex flex-wrap items-center justify-between gap-3">
          <a href={item.url} target="_blank" rel="noopener noreferrer" className="min-w-0 break-words font-medium underline">{item.brand} · {item.headline} ↗</a>
          <button type="button" disabled={busy} className="inline-flex items-center gap-1 text-xs text-red-700" onClick={() => remove(item)}><Trash2 className="h-4 w-4" />Unpublish</button>
        </div>)}
        <div className="flex gap-4">
          {page > 1 && <button type="button" disabled={busy} onClick={() => load(page - 1)}>Previous</button>}
          {more && <button type="button" disabled={busy} onClick={() => load(page + 1)}>Next page</button>}
        </div>
      </div>}
    </div>
  );
}
