import { useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { CheckCircle2, Clock, Loader2, XCircle } from 'lucide-react';
import billingService from '../../services/billingService';
import { extractErrorMessage } from '../../utils/apiError';

const ATTEMPTS = 5;
const DELAY_MS = 3000;

type State = 'checking' | 'paid' | 'pending' | 'error';

/**
 * PhonePe return page (2026-10-20). PhonePe sends the browser here after its hosted payment page with
 * ?order=<our merchant order id>&invoice=<id>. The server asks PhonePe for the order's state — a
 * payment PhonePe is still processing is retried a few times; the signed webhook confirms it later
 * anyway, so "pending" is not a failure.
 */
export default function PhonePeReturnPage() {
  const [params] = useSearchParams();
  const order = params.get('order') ?? '';
  const invoiceId = Number(params.get('invoice') ?? 0);
  const [state, setState] = useState<State>('checking');
  const [message, setMessage] = useState<string | null>(null);
  const started = useRef(false);

  useEffect(() => {
    if (started.current) return;
    started.current = true;
    if (!order || !invoiceId) {
      setState('error');
      setMessage('This link is missing the payment details. Open Billing to see your invoice.');
      return;
    }

    let cancelled = false;
    const attempt = async (n: number): Promise<void> => {
      try {
        const res = await billingService.verifyPayment({ invoice_id: invoiceId, phonepe_order_id: order });
        if (!cancelled) {
          setState('paid');
          setMessage(res.message);
        }
      } catch (err) {
        if (cancelled) return;
        const status = (err as { response?: { status?: number } })?.response?.status;
        if (status === 422 && n < ATTEMPTS) {
          window.setTimeout(() => void attempt(n + 1), DELAY_MS);
          return;
        }
        setState(status === 422 ? 'pending' : 'error');
        setMessage(extractErrorMessage(err, 'Could not confirm the payment.'));
      }
    };
    void attempt(1);

    return () => {
      cancelled = true;
    };
  }, [order, invoiceId]);

  return (
    <div className="p-6">
      <div className="w-full space-y-6">
        <div>
          <h1 className="text-xl font-semibold text-slate-900">PhonePe Payment</h1>
          <p className="mt-1 text-sm text-slate-500">Confirming your payment with PhonePe.</p>
        </div>

        <div className="max-w-xl rounded-xl border border-slate-200 bg-white p-6 shadow-sm" data-testid="phonepe-return">
          {state === 'checking' && (
            <p className="flex items-center gap-2 text-sm text-slate-700">
              <Loader2 className="h-4 w-4 animate-spin text-emerald-600" /> Checking the payment with PhonePe…
            </p>
          )}
          {state === 'paid' && (
            <p className="flex items-start gap-2 text-sm text-emerald-800">
              <CheckCircle2 className="mt-0.5 h-4 w-4 flex-shrink-0" /> Payment received. {message}
            </p>
          )}
          {state === 'pending' && (
            <p className="flex items-start gap-2 text-sm text-amber-800">
              <Clock className="mt-0.5 h-4 w-4 flex-shrink-0" />
              {message ?? 'PhonePe has not confirmed this payment yet.'} If you cancelled on PhonePe, you can pay the invoice again from Billing.
            </p>
          )}
          {state === 'error' && (
            <p className="flex items-start gap-2 text-sm text-red-700">
              <XCircle className="mt-0.5 h-4 w-4 flex-shrink-0" /> {message}
            </p>
          )}
          {state !== 'checking' && (
            <Link to="/billing" className="mt-4 inline-flex rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700">
              Go to Billing
            </Link>
          )}
        </div>
      </div>
    </div>
  );
}
