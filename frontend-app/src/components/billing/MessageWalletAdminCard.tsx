import { useEffect, useState } from 'react';
import messageWalletService, { type WalletCategory, type WalletSettings } from '../../services/messageWalletService';
import accountService from '../../services/accountService';
import { extractErrorMessage } from '../../utils/apiError';

const CATEGORIES: { key: WalletCategory; label: string }[] = [
  { key: 'marketing', label: 'Marketing' },
  { key: 'utility', label: 'Utility' },
  { key: 'authentication', label: 'Authentication' },
  { key: 'service', label: 'Service' },
];

/**
 * Super Admin (2026-10-17): the per-message rates and the free service messages a month of the
 * Meta plans' message wallet, and a manual credit / debit of one client's wallet.
 */
export default function MessageWalletAdminCard() {
  const [settings, setSettings] = useState<WalletSettings | null>(null);
  const [saving, setSaving] = useState(false);
  const [saveMessage, setSaveMessage] = useState<string | null>(null);

  const [search, setSearch] = useState('');
  const [clients, setClients] = useState<{ id: number; company_name: string }[]>([]);
  const [clientId, setClientId] = useState('');
  const [amount, setAmount] = useState('');
  const [note, setNote] = useState('');
  const [adjustMessage, setAdjustMessage] = useState<string | null>(null);

  useEffect(() => {
    messageWalletService.settings().then(setSettings).catch(() => setSettings(null));
  }, []);

  useEffect(() => {
    const t = window.setTimeout(() => {
      accountService
        .list({ search: search || undefined, per_page: 20, account_type: 'client' })
        .then((res) => setClients(res.data.map((a) => ({ id: a.id, company_name: a.company_name }))))
        .catch(() => setClients([]));
    }, 300);
    return () => window.clearTimeout(t);
  }, [search]);

  if (!settings) return null;

  const save = () => {
    setSaving(true);
    setSaveMessage(null);
    messageWalletService
      .saveSettings(settings)
      .then((res) => setSaveMessage(res.message))
      .catch((err: unknown) => setSaveMessage(extractErrorMessage(err, 'Could not save the rates.')))
      .finally(() => setSaving(false));
  };

  const adjust = () => {
    const value = Number(amount);
    if (!clientId || !Number.isFinite(value) || value === 0 || !note.trim()) {
      setAdjustMessage('Choose a client, an amount (negative to take back) and a note.');
      return;
    }
    messageWalletService
      .adjust(Number(clientId), value, note.trim())
      .then((res) => {
        setAdjustMessage(`${res.message} New balance ₹${res.balance.toFixed(2)}.`);
        setAmount('');
        setNote('');
      })
      .catch((err: unknown) => setAdjustMessage(extractErrorMessage(err, 'Could not update the wallet.')));
  };

  const field = 'w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm';

  return (
    <section className="rounded-xl border border-slate-200 bg-white shadow-sm" data-testid="message-wallet-admin">
      <div className="border-b border-slate-200 px-6 py-4">
        <h2 className="text-sm font-semibold text-slate-900">Message wallet (Meta plans)</h2>
        <p className="mt-0.5 text-xs text-slate-500">
          Clients on the Meta plans pay each sent message from their wallet. New rates apply to messages sent from now on.
        </p>
      </div>
      <div className="grid gap-6 px-6 py-4 md:grid-cols-2">
        <div className="space-y-2">
          <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Rate per message (₹)</p>
          {CATEGORIES.map((c) => (
            <label key={c.key} className="flex items-center justify-between gap-3 text-sm text-slate-700">
              <span>
                {c.label} <span className="text-red-500">*</span>
              </span>
              <input
                type="number"
                step="0.001"
                min={0}
                value={settings.rates[c.key]}
                onChange={(e) => setSettings({ ...settings, rates: { ...settings.rates, [c.key]: Number(e.target.value) } })}
                className="w-28 rounded-lg border border-slate-300 px-2 py-1 text-right text-sm"
                aria-label={`${c.label} rate`}
              />
            </label>
          ))}
          <label className="flex items-center justify-between gap-3 text-sm text-slate-700">
            <span>
              Free service messages a month <span className="text-red-500">*</span>
            </span>
            <input
              type="number"
              min={0}
              value={settings.free_service_per_month}
              onChange={(e) => setSettings({ ...settings, free_service_per_month: Number(e.target.value) })}
              className="w-28 rounded-lg border border-slate-300 px-2 py-1 text-right text-sm"
              aria-label="Free service messages a month"
            />
          </label>
          <button type="button" onClick={save} disabled={saving} className="rounded-lg bg-emerald-600 px-4 py-1.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60">
            Save rates
          </button>
          {saveMessage && <p className="text-xs text-slate-600">{saveMessage}</p>}
        </div>

        <div className="space-y-2">
          <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Credit or debit a client</p>
          <p className="text-xs text-slate-500">
            Client, amount and note are required <span className="text-red-500">*</span>
          </p>
          <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search client…" className={field} aria-label="Search client" />
          <select value={clientId} onChange={(e) => setClientId(e.target.value)} className={field} aria-label="Client" required>
            <option value="">Choose a client *</option>
            {clients.map((c) => (
              <option key={c.id} value={c.id}>
                {c.company_name}
              </option>
            ))}
          </select>
          <input type="number" value={amount} onChange={(e) => setAmount(e.target.value)} placeholder="Amount ₹ (negative to take back) *" className={field} aria-label="Amount" required />
          <input value={note} onChange={(e) => setNote(e.target.value)} placeholder="Note (shown to the client) *" className={field} aria-label="Note" required />
          <button type="button" onClick={adjust} className="rounded-lg border border-emerald-600 px-4 py-1.5 text-sm font-semibold text-emerald-800 hover:bg-emerald-50">
            Update wallet
          </button>
          {adjustMessage && <p className="text-xs text-slate-600">{adjustMessage}</p>}
        </div>
      </div>
    </section>
  );
}
