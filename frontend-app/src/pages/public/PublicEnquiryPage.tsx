import { useEffect, useState, type FormEvent } from 'react';
import { useParams } from 'react-router-dom';
import { CheckCircle2, Loader2 } from 'lucide-react';
import educationService from '../../services/educationService';
import { EnquiryFields } from '../../components/education/EnquiriesTab';
import { institutionWords } from '../../components/education/institutionWords';
import { describeApiError } from '../../utils/apiError';
import type { PublicEnquiryForm } from '../../types/education';

/**
 * An institute's public admission enquiry form (2026-12-02), /enquiry/:token — shared on WhatsApp,
 * Instagram or a poster. No login. The enquiry lands in Education → Enquiries.
 */
export default function PublicEnquiryPage() {
  const { token = '' } = useParams();
  const [form, setForm] = useState<PublicEnquiryForm | null>(null);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [f, setF] = useState({ student_name: '', parent_name: '', phone_number: '', group_id: '', message: '' });
  // Honeypot: hidden from people, filled only by bots.
  const [website, setWebsite] = useState('');
  const [sending, setSending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<string | null>(null);

  useEffect(() => {
    educationService
      .publicEnquiryForm(token)
      .then(setForm)
      .catch((e: unknown) => setLoadError(describeApiError(e, 'This enquiry form is not available.').message));
  }, [token]);

  const submit = (e: FormEvent) => {
    e.preventDefault();
    setSending(true);
    setError(null);
    educationService
      .submitPublicEnquiry(token, {
        student_name: f.student_name.trim(), parent_name: f.parent_name.trim(), phone_number: f.phone_number.trim(),
        group_id: f.group_id ? Number(f.group_id) : null, message: f.message.trim() || null, ...(website ? { website } : {}),
      })
      .then((res) => setDone(res.message))
      .catch((err: unknown) => setError(describeApiError(err, 'Could not send your enquiry. Please try again.').message))
      .finally(() => setSending(false));
  };

  return (
    <div className="min-h-screen bg-slate-50 px-4 py-8">
      <div className="mx-auto w-full max-w-md">
        {loadError ? (
          <div className="rounded-xl border border-red-200 bg-white p-6 text-center text-sm text-red-700" role="alert">{loadError}</div>
        ) : !form ? (
          <div className="flex justify-center py-16 text-slate-400"><Loader2 className="h-6 w-6 animate-spin" aria-label="Loading" /></div>
        ) : done ? (
          <div className="rounded-xl border border-emerald-200 bg-white p-6 text-center shadow-sm">
            <CheckCircle2 className="mx-auto h-8 w-8 text-emerald-600" />
            <p className="mt-2 text-base font-semibold text-slate-900">{done}</p>
            <p className="mt-1 text-sm text-slate-500">{form.institute}</p>
          </div>
        ) : (
          <form onSubmit={submit} className="space-y-3 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <div>
              <p className="text-sm font-semibold text-emerald-700">{form.institute}</p>
              <h1 className="text-lg font-semibold text-slate-900">Admission enquiry</h1>
              <p className="text-sm text-slate-500">Leave your details and we will contact you on WhatsApp.</p>
            </div>
            <EnquiryFields f={f} setF={setF} groups={form.groups} words={institutionWords(form.institution_type)} />
            <input type="text" name="website" tabIndex={-1} autoComplete="off" value={website} onChange={(e) => setWebsite(e.target.value)} className="hidden" aria-hidden="true" />
            {error && <p className="text-sm text-red-600" role="alert">{error}</p>}
            <button type="submit" disabled={sending} className="flex w-full items-center justify-center gap-2 rounded-lg bg-emerald-600 px-4 py-3 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60">
              {sending && <Loader2 className="h-4 w-4 animate-spin" />} Send enquiry
            </button>
          </form>
        )}
      </div>
    </div>
  );
}
