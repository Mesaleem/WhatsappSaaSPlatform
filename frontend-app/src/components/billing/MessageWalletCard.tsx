import { useCallback, useEffect, useState } from 'react';
import { Wallet } from 'lucide-react';
import messageWalletService, { type MessageWallet, type WalletCategory } from '../../services/messageWalletService';
import { extractErrorMessage } from '../../utils/apiError';

const CATEGORY_LABEL: Record<WalletCategory, string> = {
  marketing: 'Marketing',
  utility: 'Utility',
  authentication: 'Authentication',
  service: 'Service',
};

const inr = (n: number) => `₹${n.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 3 })}`;

function formatDate(value: string | null): string {
  if (!value) return '—';
  return new Date(value).toLocaleString('en-IN', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
}

/**
 * The message wallet of a Meta plan (2026-10-17): balance, free service messages left this
 * month, the per-message rates, a recharge (an invoice paid under Amounts due) and the
 * latest movements. Renders nothing for a plan that does not use a wallet (QR, CRM).
 */
export default function MessageWalletCard({ accountId, onRechargeCreated }: { accountId?: number; onRechargeCreated?: () => void }) {
  const [wallet, setWallet] = useState<MessageWallet | null>(null);
  const [amount, setAmount] = useState('1000');
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    messageWalletService
      .get(accountId)
      .then(setWallet)
      .catch(() => setWallet(null));
  }, [accountId]);

  useEffect(() => {
    load();
  }, [load]);

  if (!wallet?.applies) return null;

  const recharge = () => {
    const value = Number(amount);
    if (!Number.isFinite(value) || value < wallet.min_recharge) {
      setError(`Enter at least ₹${wallet.min_recharge}.`);
      return;
    }
    setBusy(true);
    setError(null);
    setMessage(null);
    messageWalletService
      .recharge(value, accountId)
      .then((res) => {
        setMessage(`${res.message} (${res.invoice_number})`);
        onRechargeCreated?.();
      })
      .catch((err: unknown) => setError(extractErrorMessage(err, 'Could not create the recharge.')))
      .finally(() => setBusy(false));
  };

  const low = wallet.balance < wallet.rates.marketing * 10;

  return (
    <section className="rounded-xl border border-slate-200 bg-white shadow-sm" data-testid="message-wallet">
      <div className="flex flex-wrap items-start justify-between gap-4 border-b border-slate-200 px-6 py-4">
        <div className="flex items-start gap-3">
          <span className="flex h-9 w-9 items-center justify-center rounded-lg bg-emerald-50 text-emerald-700">
            <Wallet className="h-5 w-5" />
          </span>
          <div>
            <h2 className="text-sm font-semibold text-slate-900">Message wallet</h2>
            <p className="mt-0.5 text-xs text-slate-500">Each WhatsApp message is paid from this balance by its type. Incoming messages are free.</p>
          </div>
        </div>
        <div className="text-right">
          <p className={`text-2xl font-semibold ${wallet.balance <= 0 ? 'text-red-600' : low ? 'text-amber-700' : 'text-slate-900'}`}>{inr(wallet.balance)}</p>
          <p className="text-xs text-slate-500">
            {wallet.free_service_left.toLocaleString('en-IN')} of {wallet.free_service_per_month.toLocaleString('en-IN')} free service messages left this month
          </p>
        </div>
      </div>

      <div className="grid gap-6 px-6 py-4 md:grid-cols-2">
        <div>
          <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Per-message rates</p>
          <dl className="mt-2 divide-y divide-slate-100 text-sm">
            {(Object.keys(CATEGORY_LABEL) as WalletCategory[]).map((c) => (
              <div key={c} className="flex justify-between py-1.5">
                <dt className="text-slate-600">{CATEGORY_LABEL[c]}</dt>
                <dd className="font-medium text-slate-900">{inr(wallet.rates[c])}</dd>
              </div>
            ))}
          </dl>
          <p className="mt-2 text-xs text-emerald-700">First {wallet.free_service_per_month.toLocaleString('en-IN')} service messages every month are free.</p>
        </div>

        <div>
          <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Recharge</p>
          <div className="mt-2 flex items-center gap-2">
            <span className="text-sm text-slate-600">₹</span>
            <input
              type="number"
              min={wallet.min_recharge}
              value={amount}
              onChange={(e) => setAmount(e.target.value)}
              className="w-32 rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
              aria-label="Recharge amount"
            />
            <button
              type="button"
              onClick={recharge}
              disabled={busy}
              className="rounded-lg bg-emerald-600 px-4 py-1.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60"
            >
              Recharge
            </button>
          </div>
          <p className="mt-1 text-xs text-slate-500">Creates an invoice; pay it under Amounts due. The amount is added once it is paid.</p>
          {message && <p className="mt-2 text-xs text-emerald-700">{message}</p>}
          {error && <p className="mt-2 text-xs text-red-600">{error}</p>}
        </div>
      </div>

      {wallet.entries.length > 0 && (
        <div className="overflow-x-auto border-t border-slate-200">
          <table className="min-w-full text-sm">
            <thead className="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
              <tr>
                <th className="px-6 py-2">Date</th>
                <th className="px-6 py-2">Type</th>
                <th className="px-6 py-2 text-right">Amount</th>
                <th className="px-6 py-2 text-right">Balance</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {wallet.entries.map((e) => (
                <tr key={e.id}>
                  <td className="px-6 py-2 text-slate-600">{formatDate(e.created_at)}</td>
                  <td className="px-6 py-2 text-slate-700">
                    {e.type === 'charge' ? `${CATEGORY_LABEL[e.category ?? 'service']} message` : e.type === 'recharge' ? 'Recharge' : 'Adjustment'}
                    {e.note && e.type !== 'charge' ? <span className="text-xs text-slate-500"> · {e.note}</span> : null}
                  </td>
                  <td className={`px-6 py-2 text-right font-medium ${e.amount < 0 ? 'text-slate-700' : 'text-emerald-700'}`}>
                    {e.amount < 0 ? '−' : '+'}
                    {inr(Math.abs(e.amount))}
                  </td>
                  <td className="px-6 py-2 text-right text-slate-600">{inr(e.balance_after)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  );
}
