import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '../../core/context/AuthContext';
import moduleAddonService, { type ModuleAddonOffer, type ModuleAddonRow, type ModuleAddonTier } from '../../services/moduleAddonService';

const STATUS_TEXT: Record<ModuleAddonRow['status'], string> = {
  requested: 'Waiting for approval',
  invoiced: 'Invoice sent. Waiting for payment',
  paid: 'Active',
  expired: 'Term ended',
  rejected: 'Not approved',
  cancelled: 'Cancelled',
};

function formatDate(value: string | null | undefined): string {
  if (!value) return '—';
  return new Date(value).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
}

/** The tier that holds a number of units (client-side display only; the server prices the request). */
function tierFor(tiers: ModuleAddonTier[], units: number): ModuleAddonTier | null {
  return tiers.find((t) => units >= t.from_units && (t.to_units === null || units <= t.to_units)) ?? null;
}

function tierLabel(t: ModuleAddonTier, unit: string): string {
  return t.to_units === null ? `${t.from_units}+ ${unit}` : `${t.from_units}–${t.to_units} ${unit}`;
}

interface ModuleAddonCardProps {
  /** The module this card offers, for example 'contact_groups'. */
  module: string;
  /** The client account the request is for (the Super Admin or agent selected account). */
  accountId?: number;
  /** Whether the module is already on for this account. */
  enabled: boolean;
  /** What one unit is called, for example 'groups'. */
  unitLabel?: string;
  /**
   * The account's plan already includes this module with no paid term behind it (e.g. a
   * plan bundling native WhatsApp groups): there is nothing to buy, so the card hides.
   */
  includedInPlan?: boolean;
}

/**
 * A paid module add-on the account does not include. The client says how many units it
 * needs, the price comes from the tier that holds that number, and the request goes to the
 * Super Admin or agent, who approves it and sends an invoice. Nothing is charged here.
 */
export default function ModuleAddonCard({ module, accountId, enabled, unitLabel = 'units', includedInPlan = false }: ModuleAddonCardProps) {
  const [offer, setOffer] = useState<ModuleAddonOffer | null>(null);
  const [rows, setRows] = useState<ModuleAddonRow[]>([]);
  const [units, setUnits] = useState('1');
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const { isSuperAdmin, hasRole } = useAuth();
  // A Super Admin or agent acting for a client cancels through the admin route.
  const actsAsAdmin = isSuperAdmin() || hasRole('agent');

  const load = () =>
    moduleAddonService.list(accountId).then((res) => {
      const mine = res.data.filter((r) => r.module === module);
      setOffer(res.offers.find((o) => o.module === module) ?? null);
      setRows(mine);
      // An upgrade starts from one more than the running term holds -- set in the same
      // update as the rows, so the first render already shows it (never a stale "1").
      const running = mine
        .filter((r) => r.status === 'paid' && r.term_ends_at && new Date(r.term_ends_at) > new Date())
        .reduce((max, r) => Math.max(max, r.units ?? 0), 0);
      if (running > 0) setUnits(String(running + 1));
    });

  useEffect(() => {
    void load().catch(() => setOffer(null));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [module, accountId]);

  const tiers = offer?.tiers ?? [];
  // Units in the term running now (a tiered add-on already paid for).
  const runningUnits = rows
    .filter((r) => r.status === 'paid' && r.term_ends_at && new Date(r.term_ends_at) > new Date())
    .reduce((max, r) => Math.max(max, r.units ?? 0), 0);
  const upgrade = tiers.length > 0 && runningUnits > 0;
  const minUnits = upgrade ? runningUnits + 1 : 1;


  // Hidden when: no offer, free for everyone, included in the plan, or a flat (untiered)
  // module that is already on. A TIERED add-on stays visible while a term runs, as an
  // upgrade: the server accepts a bigger tier at any time (ModuleAddonService::request()).
  if (!offer || offer.is_free) return null;
  if (includedInPlan && !upgrade) return null;
  if (enabled && !upgrade) return null;

  const count = Number.parseInt(units, 10);
  const tier = Number.isFinite(count) && count >= minUnits ? tierFor(tiers, count) : null;
  const open = rows.find((r) => r.status === 'requested' || r.status === 'invoiced');
  const latest = open ?? rows[0];

  const request = async () => {
    setBusy(true);
    setMessage(null);
    try {
      const res = await moduleAddonService.request(module, undefined, accountId, count);
      setMessage(res.message);
      await load();
    } catch (err) {
      const data = (err as { response?: { data?: { message?: string } } })?.response?.data;
      setMessage(data?.message ?? 'Could not send the request. Please try again.');
    } finally {
      setBusy(false);
    }
  };

  const update = async () => {
    if (!open) return;
    setBusy(true);
    setMessage(null);
    try {
      const res = await moduleAddonService.update(open.id, count, { admin: actsAsAdmin, accountId });
      setMessage(res.message);
      await load();
    } catch (err) {
      const data = (err as { response?: { data?: { message?: string } } })?.response?.data;
      setMessage(data?.message ?? 'Could not change the request. Please try again.');
    } finally {
      setBusy(false);
    }
  };

  const cancel = async () => {
    if (!open || !window.confirm('Cancel this add-on request? Its unpaid invoice is cancelled too.')) return;
    setBusy(true);
    setMessage(null);
    try {
      const res = await moduleAddonService.cancel(open.id, { admin: actsAsAdmin, accountId });
      setMessage(res.message);
      await load();
    } catch (err) {
      const data = (err as { response?: { data?: { message?: string } } })?.response?.data;
      setMessage(data?.message ?? 'Could not cancel the request. Please try again.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="text-sm text-slate-700">
          <p className="font-medium text-slate-900">{upgrade ? `Need more ${unitLabel}?` : `${offer.label} is a paid add-on`}</p>
          {upgrade && (
            <p className="mt-0.5 text-xs text-slate-600">
              Your current term includes <strong>{runningUnits}</strong> {unitLabel}. You can move to a bigger tier any time.
            </p>
          )}
          {tiers.length > 0 ? (
            <p className="mt-0.5 text-xs text-slate-500">
              {tiers.map((t) => `${tierLabel(t, unitLabel)}: ₹${Number(t.price).toFixed(2)}`).join(' · ')} per {offer.term_months} month
              {offer.term_months === 1 ? '' : 's'}.
            </p>
          ) : (
            <p className="mt-0.5 text-xs text-slate-500">
              ₹{offer.price.toFixed(2)} for {offer.term_months} month{offer.term_months === 1 ? '' : 's'} from payment.
            </p>
          )}
          {open && (
            <p className="mt-1 text-xs font-medium text-emerald-800">
              Already requested on {formatDate(open.created_at)}. {open.status === 'requested' ? 'Waiting for approval.' : 'Approved, waiting for payment.'}{' '}
              <button
                type="button"
                onClick={() => void cancel()}
                disabled={busy}
                className="font-medium text-rose-700 underline hover:text-rose-800 disabled:opacity-50"
              >
                Cancel request
              </button>
            </p>
          )}
          {!open && latest && (
            <p className="mt-1 text-xs font-medium text-emerald-800">
              Last request {formatDate(latest.created_at)}: {STATUS_TEXT[latest.status]}
              {latest.decided_at ? ` (decided ${formatDate(latest.decided_at)})` : ''}
            </p>
          )}
          {open?.status === 'invoiced' && (
            <p className="mt-1 text-xs text-slate-600">Your invoice is on the Billing page, where you can pay it.</p>
          )}
          {rows.length > 0 && (
            <Link to="/add-ons" className="mt-1 inline-block text-xs font-medium text-emerald-800 underline">
              View add-on history
            </Link>
          )}
        </div>

        {tiers.length > 0 ? (
          <div className="flex flex-col items-end gap-2">
            <label className="text-xs font-medium text-slate-700">
              How many {unitLabel} do you need?
              <input
                type="number"
                min={minUnits}
                value={units}
                onChange={(e) => setUnits(e.target.value)}
                className="ml-2 w-20 rounded-lg border border-slate-300 px-2 py-1 text-sm"
              />
            </label>
            <p className="text-xs text-slate-600">
              {tier ? (
                <>
                  Price: <strong>₹{Number(tier.price).toFixed(2)}</strong>
                </>
              ) : (
                `Enter a number of at least ${minUnits}.`
              )}
            </p>
            <button
              type="button"
              onClick={() => void (open ? update() : request())}
              disabled={busy || !tier || (!!open && count === open.units)}
              title={open ? 'Change how many your open request is for (until it is paid).' : 'Ask your Super Admin or agent for this add-on.'}
              className="rounded-lg bg-emerald-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:bg-slate-300"
            >
              {open ? 'Update request' : upgrade ? 'Request upgrade' : 'Request add-on'}
            </button>
          </div>
        ) : (
          <button
            type="button"
            onClick={() => void request()}
            disabled={busy || !!open}
            title={open ? 'A request for this add-on is already open.' : 'Ask your Super Admin or agent for this add-on.'}
            className="rounded-lg bg-emerald-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:bg-slate-300"
          >
            {open ? 'Requested' : upgrade ? 'Request upgrade' : 'Request add-on'}
          </button>
        )}
      </div>
      {message && <p className="mt-2 text-xs text-slate-600">{message}</p>}
    </div>
  );
}
