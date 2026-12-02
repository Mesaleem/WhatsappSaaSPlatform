import { useEffect, useState } from 'react';
import { Copy, Loader2 } from 'lucide-react';
import educationService from '../../services/educationService';
import { Card, inputClass } from '../common/Card';
import { ErrorBanner, READ_ONLY_TITLE } from '../crm/CrmUi';
import { describeApiError } from '../../utils/apiError';
import { INSTITUTION_TYPE_LABELS } from './institutionWords';
import type { EducationSettings, InstitutionType } from '../../types/education';

/**
 * Education → Settings (2026-12-02): what kind of institute this is (the screens then say Batch, Class
 * or Course) and the UPI ID parents pay to from the fee link in their WhatsApp reminders.
 */
export default function SettingsTab({
  settings,
  canManage,
  readOnly,
  onSaved,
  onToast,
}: {
  settings: EducationSettings | null;
  canManage: boolean;
  readOnly: boolean;
  onSaved: (s: EducationSettings) => void;
  onToast: (message: string) => void;
}) {
  const [draft, setDraft] = useState<EducationSettings | null>(settings);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => setDraft(settings), [settings]);

  if (!draft) return <p className="text-sm text-slate-500">Loading…</p>;
  const disabled = !canManage || readOnly;
  const set = (patch: Partial<EducationSettings>) => setDraft((d) => (d ? { ...d, ...patch } : d));

  const save = () => {
    setSaving(true);
    setError(null);
    educationService
      .saveSettings({ ...draft, upi_id: draft.upi_id?.trim() || null, upi_name: draft.upi_name?.trim() || null, receipt_note: draft.receipt_note?.trim() || null })
      .then((res) => {
        onSaved(res.data);
        onToast(res.message);
      })
      .catch((e: unknown) => setError(describeApiError(e, 'Failed to save the settings.').message))
      .finally(() => setSaving(false));
  };

  return (
    <div className="space-y-4" data-testid="education-settings">
      {error && <ErrorBanner message={error} />}
      <Card className="space-y-4">
        <div>
          <h3 className="text-sm font-semibold text-slate-900">Your institute</h3>
          <p className="mt-0.5 text-xs text-slate-500">Sets the words used on these screens: Batch for tuition and coaching, Class for a school, Course for a college.</p>
        </div>
        <label className="block max-w-sm text-xs font-medium text-slate-600">
          Type of institute <span className="text-red-500">*</span>
          <select className={inputClass} value={draft.institution_type} disabled={disabled} onChange={(e) => set({ institution_type: e.target.value as InstitutionType })} aria-label="Type of institute">
            {(Object.keys(INSTITUTION_TYPE_LABELS) as InstitutionType[]).map((t) => (
              <option key={t} value={t}>{INSTITUTION_TYPE_LABELS[t]}</option>
            ))}
          </select>
        </label>
      </Card>

      <Card className="space-y-4">
        <div>
          <h3 className="text-sm font-semibold text-slate-900">Fee payments by parents</h3>
          <p className="mt-0.5 text-xs text-slate-500">
            Fee reminders carry a link to the fee’s page. With a UPI ID here, parents see a “Pay with UPI” button for the balance. You still record the payment in Fees; the parent then gets the receipt.
          </p>
        </div>
        <div className="grid gap-3 sm:grid-cols-2">
          <label className="block text-xs font-medium text-slate-600">
            UPI ID
            <input className={inputClass} value={draft.upi_id ?? ''} disabled={disabled} placeholder="yourname@okhdfcbank" maxLength={100} onChange={(e) => set({ upi_id: e.target.value })} aria-label="UPI ID" />
          </label>
          <label className="block text-xs font-medium text-slate-600">
            Name shown to the parent
            <input className={inputClass} value={draft.upi_name ?? ''} disabled={disabled} placeholder="Your institute’s name" maxLength={100} onChange={(e) => set({ upi_name: e.target.value })} aria-label="Name shown to the parent" />
          </label>
        </div>
        <label className="block text-xs font-medium text-slate-600">
          Note on receipts
          <input className={inputClass} value={draft.receipt_note ?? ''} disabled={disabled} placeholder="e.g. Fees once paid are not refundable." maxLength={300} onChange={(e) => set({ receipt_note: e.target.value })} aria-label="Note on receipts" />
        </label>
      </Card>

      <Card className="space-y-3">
        <div>
          <h3 className="text-sm font-semibold text-slate-900">Admission enquiry form</h3>
          <p className="mt-0.5 text-xs text-slate-500">
            Share this link on WhatsApp, Instagram or a poster. Parents fill it in without logging in, and the enquiry shows in the Enquiries tab.
          </p>
        </div>
        {draft.enquiry_url && (
          <div className="flex flex-wrap items-center gap-2">
            <input className={`${inputClass} mt-0 min-w-0 flex-1`} readOnly value={draft.enquiry_url} aria-label="Enquiry form link" onFocus={(e) => e.target.select()} />
            <button
              type="button"
              className="flex items-center gap-1 rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
              onClick={() => {
                navigator.clipboard?.writeText(draft.enquiry_url ?? '').then(() => onToast('Link copied.'), () => onToast('Could not copy — select the link and copy it.'));
              }}
            >
              <Copy className="h-4 w-4" /> Copy
            </button>
          </div>
        )}
        <label className="flex items-start gap-2 text-sm text-slate-700">
          <input type="checkbox" className="mt-0.5" checked={draft.enquiry_auto_reply ?? true} disabled={disabled} onChange={(e) => set({ enquiry_auto_reply: e.target.checked })} />
          <span>
            Thank the parent on WhatsApp when they send the form
            <span className="block text-xs text-slate-500">Sent from your QR WhatsApp number.</span>
          </span>
        </label>
      </Card>

      {canManage && (
        <div className="flex justify-end">
          <button
            type="button"
            onClick={save}
            disabled={disabled || saving}
            title={readOnly ? READ_ONLY_TITLE : undefined}
            className="flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
          >
            {saving && <Loader2 className="h-4 w-4 animate-spin" />}
            Save settings
          </button>
        </div>
      )}
    </div>
  );
}
