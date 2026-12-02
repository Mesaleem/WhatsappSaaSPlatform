import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { CheckCircle2, Copy, Download, Loader2, Smartphone } from 'lucide-react';
import educationService from '../../services/educationService';
import { describeApiError } from '../../utils/apiError';
import type { PublicFee } from '../../types/education';

const rupees = (v: string | number) => `₹${Number(v).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const day = (d: string | null) => (d ? new Date(`${d}T00:00:00`).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }) : '—');

/**
 * Education (2026-12-02) — what a parent sees from the link in a fee reminder / receipt WhatsApp
 * (/fee/:token, no login): the fee, what is paid and still owed, a "Pay with UPI" button to the
 * institute's own UPI ID, and a PDF receipt for each payment. The institute records the payment itself.
 */
export default function PublicFeePage() {
  const { token = '' } = useParams();
  const [fee, setFee] = useState<PublicFee | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [copied, setCopied] = useState(false);

  useEffect(() => {
    educationService
      .publicFee(token)
      .then(setFee)
      .catch((e: unknown) => setError(describeApiError(e, 'This fee link is not valid.').message));
  }, [token]);

  const copyUpi = () => {
    if (!fee?.upi) return;
    void navigator.clipboard?.writeText(fee.upi.id).then(() => setCopied(true));
  };

  return (
    <div className="min-h-screen bg-slate-50 px-4 py-8">
      <div className="mx-auto w-full max-w-md space-y-4">
        {error ? (
          <div className="rounded-xl border border-red-200 bg-white p-6 text-center text-sm text-red-700" role="alert">{error}</div>
        ) : !fee ? (
          <div className="flex justify-center py-16 text-slate-400"><Loader2 className="h-6 w-6 animate-spin" aria-label="Loading" /></div>
        ) : (
          <>
            <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
              <p className="text-sm font-semibold text-emerald-700">{fee.institute}</p>
              <h1 className="mt-1 text-lg font-semibold text-slate-900">{fee.fee_name}</h1>
              <p className="text-sm text-slate-600">
                {fee.student_name}
                {fee.admission_number ? ` · Adm. no. ${fee.admission_number}` : ''}
              </p>

              <dl className="mt-4 grid grid-cols-2 gap-y-2 text-sm">
                <dt className="text-slate-500">Due date</dt>
                <dd className="text-right text-slate-900">{day(fee.due_date)}</dd>
                <dt className="text-slate-500">Fee</dt>
                <dd className="text-right text-slate-900">{rupees(fee.amount_due)}</dd>
                <dt className="text-slate-500">Paid</dt>
                <dd className="text-right text-slate-900">{rupees(fee.amount_paid)}</dd>
                <dt className="font-semibold text-slate-700">Balance</dt>
                <dd className="text-right text-base font-semibold text-slate-900" data-testid="fee-balance">{rupees(fee.outstanding)}</dd>
              </dl>

              {fee.status === 'cancelled' ? (
                <p className="mt-4 rounded-lg bg-slate-100 px-3 py-2 text-sm text-slate-600">This fee was cancelled by the institute.</p>
              ) : Number(fee.outstanding) <= 0 ? (
                <p className="mt-4 flex items-center gap-2 rounded-lg bg-emerald-50 px-3 py-2 text-sm font-medium text-emerald-800">
                  <CheckCircle2 className="h-4 w-4" /> Fully paid. Thank you!
                </p>
              ) : fee.upi ? (
                <div className="mt-4 space-y-2">
                  <a href={fee.upi.link} className="flex w-full items-center justify-center gap-2 rounded-lg bg-emerald-600 px-4 py-3 text-sm font-semibold text-white hover:bg-emerald-700">
                    <Smartphone className="h-4 w-4" /> Pay {rupees(fee.outstanding)} with UPI
                  </a>
                  <p className="text-center text-xs text-slate-500">Opens Google Pay, PhonePe, Paytm or your bank app on this phone.</p>
                  <button type="button" onClick={copyUpi} className="flex w-full items-center justify-center gap-2 rounded-lg border border-slate-200 px-4 py-2 text-sm text-slate-700 hover:bg-slate-50">
                    <Copy className="h-4 w-4" /> {copied ? 'Copied' : `UPI ID: ${fee.upi.id}`}
                  </button>
                  <p className="text-center text-xs text-slate-500">After paying, the institute records it and sends you the receipt on WhatsApp.</p>
                </div>
              ) : (
                <p className="mt-4 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
                  Please pay at the institute{fee.institute_phone ? ` or call ${fee.institute_phone}` : ''}.
                </p>
              )}
            </div>

            {fee.payments.length > 0 && (
              <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <h2 className="text-sm font-semibold text-slate-900">Receipts</h2>
                <ul className="mt-2 divide-y divide-slate-100">
                  {fee.payments.map((p) => (
                    <li key={p.id} className="flex items-center justify-between py-2 text-sm">
                      <span className="text-slate-700">{day(p.payment_date)} · {rupees(p.amount)}</span>
                      <a href={p.receipt_url} target="_blank" rel="noreferrer" className="flex items-center gap-1 font-medium text-emerald-700 hover:underline">
                        <Download className="h-4 w-4" /> Receipt
                      </a>
                    </li>
                  ))}
                </ul>
              </div>
            )}
          </>
        )}
      </div>
    </div>
  );
}
