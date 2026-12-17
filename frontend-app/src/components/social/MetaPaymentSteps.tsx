import { useState } from 'react';
import { ChevronDown, ChevronUp, ExternalLink, Wallet } from 'lucide-react';

/** Meta billing for one ad account when its number is known ("act_123" or "123"), else the billing hub. */
export function metaBillingUrl(adAccountId?: string | null): string {
  const number = adAccountId ? adAccountId.replace(/^act_/, '') : '';
  return /^[0-9]+$/.test(number)
    ? `https://business.facebook.com/billing_hub/payment_settings/?asset_id=${number}`
    : 'https://business.facebook.com/billing_hub/';
}

const STEPS: { title: string; detail: string }[] = [
  { title: 'Open Meta billing', detail: 'Use the button below and log in with the same Facebook account you connected to WapHub.' },
  { title: 'Confirm the ad account number', detail: 'Check it matches the account selected in WapHub before paying.' },
  { title: 'Add money (prepaid accounts)', detail: 'Choose Add funds if offered. Otherwise manage payment methods. Use the options Meta offers for this account.' },
  { title: 'Check payment activity', detail: 'Verify the payment and available funds in Meta, then return here to refresh the account status.' },
];

/**
 * How to add money to a Meta ad account, step by step. Meta's API does not let
 * any app add a card or funds, so this is the one step done on Meta; WapHub
 * never sees the card. Collapsible so it fits inside banners and forms.
 */
export default function MetaPaymentSteps({ adAccountId = null, startOpen = false, onRefresh }: { adAccountId?: string | null; startOpen?: boolean; onRefresh?: () => void }) {
  const [open, setOpen] = useState(startOpen);

  return (
    <div className="mt-2 text-left" data-testid="meta-payment-steps">
      {adAccountId && <div className="mb-2 space-y-2 text-xs">
        <div className="flex flex-wrap items-center gap-3">
          <a href={metaBillingUrl(adAccountId)} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 rounded-lg bg-emerald-700 px-3 py-2 font-semibold text-white">
            Add funds in Meta <ExternalLink className="h-3.5 w-3.5" />
          </a>
          {onRefresh && <button type="button" onClick={onRefresh} className="font-semibold text-emerald-800 underline">Refresh account status</button>}
        </div>
        <p>Account {adAccountId.replace(/^act_/, '')} · <a className="font-semibold text-emerald-800 underline" href={metaBillingUrl(adAccountId)} target="_blank" rel="noopener noreferrer">Check available funds in Meta</a>. WapHub credits are separate.</p>
      </div>}
      <button
        type="button"
        onClick={() => setOpen((v) => !v)}
        aria-expanded={open}
        className="inline-flex items-center gap-1.5 text-xs font-semibold text-emerald-800 hover:text-emerald-900"
      >
        <Wallet className="h-3.5 w-3.5" />
        How to add money to your Meta ad account
        {open ? <ChevronUp className="h-3.5 w-3.5" /> : <ChevronDown className="h-3.5 w-3.5" />}
      </button>
      {open && (
        <div className="mt-2 rounded-lg border border-slate-200 bg-white p-3 text-xs text-slate-700">
          <ol className="space-y-1.5">
            {STEPS.map((step, i) => (
              <li key={step.title} className="flex gap-2">
                <span className="flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full bg-emerald-50 text-[11px] font-semibold text-emerald-800">{i + 1}</span>
                <span>
                  <span className="font-semibold text-slate-900">{step.title}.</span> {step.detail}
                </span>
              </li>
            ))}
          </ol>
          <a
            href={metaBillingUrl(adAccountId)}
            target="_blank"
            rel="noopener noreferrer"
            className="mt-3 inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700"
          >
            Open Meta billing <ExternalLink className="h-3.5 w-3.5" />
          </a>
          <p className="mt-2 text-[11px] text-slate-500">Meta charges your ad spend directly to this method. WapHub never sees or stores your card or UPI details.</p>
        </div>
      )}
    </div>
  );
}
