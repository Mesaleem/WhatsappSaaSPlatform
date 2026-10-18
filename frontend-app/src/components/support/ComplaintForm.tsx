import { useState, type FormEvent } from 'react';
import { Loader2, Send } from 'lucide-react';
import { describeApiError } from '../../utils/apiError';
import { SUPPORT_CATEGORIES, type RaiseTicketPayload, type SupportCategory } from '../../types/support';

/**
 * Raise a complaint (2026-10-18): the same form in the website chatbot, on the website's complaint
 * page and on the app's Help & Support page. `askContact` adds name / email / phone (a website
 * visitor); a signed-in user is known already. `compact` fits the chat panel.
 */
export default function ComplaintForm({
  askContact,
  defaults,
  compact = false,
  submitLabel = 'Raise complaint',
  onSubmit,
  onCancel,
}: {
  askContact: boolean;
  defaults?: { name?: string; email?: string };
  compact?: boolean;
  submitLabel?: string;
  onSubmit: (payload: RaiseTicketPayload) => Promise<unknown>;
  onCancel?: () => void;
}) {
  const [form, setForm] = useState<RaiseTicketPayload>({
    name: defaults?.name ?? '',
    email: defaults?.email ?? '',
    phone: '',
    category: 'technical',
    subject: '',
    description: '',
    website: '',
  });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});

  const set = <K extends keyof RaiseTicketPayload>(key: K, value: RaiseTicketPayload[K]) => setForm((f) => ({ ...f, [key]: value }));

  const submit = (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    setFieldErrors({});
    const payload: RaiseTicketPayload = askContact
      ? { ...form, phone: form.phone?.trim() || undefined }
      : { category: form.category, subject: form.subject, description: form.description };
    onSubmit(payload)
      .catch((err: unknown) => {
        const d = describeApiError(err, 'Could not send your complaint. Please try again.');
        setError(d.message);
        setFieldErrors(d.fieldErrors);
      })
      .finally(() => setBusy(false));
  };

  const input = `w-full rounded-lg border border-slate-300 bg-white px-3 ${compact ? 'py-2' : 'py-2.5'} text-sm text-slate-900 outline-none transition placeholder:text-slate-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100`;
  const label = 'mb-1 block text-xs font-medium text-slate-600';
  const req = <span className="ml-0.5 text-red-500" aria-hidden="true">*</span>;
  const err = (key: string) => (fieldErrors[key] ? <p className="mt-1 text-xs text-red-600">{fieldErrors[key]}</p> : null);

  return (
    <form onSubmit={submit} className={compact ? 'space-y-2.5' : 'space-y-4'} noValidate aria-label="Raise a complaint">
      {askContact && (
        <div className={compact ? 'space-y-2.5' : 'grid gap-4 sm:grid-cols-2'}>
          <div>
            <label className={label} htmlFor="cf-name">Your name{req}</label>
            <input id="cf-name" className={input} value={form.name} onChange={(e) => set('name', e.target.value)} required autoComplete="name" />
            {err('name')}
          </div>
          <div>
            <label className={label} htmlFor="cf-email">Email{req}</label>
            <input id="cf-email" type="email" className={input} value={form.email} onChange={(e) => set('email', e.target.value)} required autoComplete="email" />
            {err('email')}
          </div>
          <div className={compact ? '' : 'sm:col-span-2'}>
            <label className={label} htmlFor="cf-phone">Phone / WhatsApp (optional)</label>
            <input id="cf-phone" type="tel" className={input} value={form.phone} onChange={(e) => set('phone', e.target.value)} autoComplete="tel" placeholder="+91 98765 43210" />
            {err('phone')}
          </div>
        </div>
      )}
      <div>
        <label className={label} htmlFor="cf-category">What is it about?{req}</label>
        <select id="cf-category" className={input} value={form.category} onChange={(e) => set('category', e.target.value as SupportCategory)}>
          {SUPPORT_CATEGORIES.map((c) => (
            <option key={c.value} value={c.value}>{c.label}</option>
          ))}
        </select>
        {err('category')}
      </div>
      <div>
        <label className={label} htmlFor="cf-subject">Subject{req}</label>
        <input id="cf-subject" className={input} value={form.subject} onChange={(e) => set('subject', e.target.value)} maxLength={150} required placeholder="e.g. Messages are not delivered" />
        {err('subject')}
      </div>
      <div>
        <label className={label} htmlFor="cf-description">Describe the problem{req}</label>
        <textarea
          id="cf-description"
          className={`${input} resize-none`}
          rows={compact ? 3 : 5}
          value={form.description}
          onChange={(e) => set('description', e.target.value)}
          maxLength={5000}
          required
          placeholder="What happened, when, and what you expected."
        />
        {err('description')}
      </div>
      {/* Honeypot: hidden from people, filled only by bots. */}
      {askContact && (
        <input type="text" name="website" tabIndex={-1} autoComplete="off" aria-hidden="true" className="hidden" value={form.website} onChange={(e) => set('website', e.target.value)} />
      )}
      {error && <p className="rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700" role="alert">{error}</p>}
      <div className="flex items-center gap-2">
        <button
          type="submit"
          disabled={busy}
          className="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-700 disabled:opacity-60"
        >
          {busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <Send className="h-4 w-4" />}
          {submitLabel}
        </button>
        {onCancel && (
          <button type="button" onClick={onCancel} className="rounded-lg px-3 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100">
            Cancel
          </button>
        )}
      </div>
    </form>
  );
}
