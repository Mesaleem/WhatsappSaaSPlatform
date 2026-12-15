import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '../../core/context/AuthContext';
import adsService from '../../services/adsService';
import type { AdAssets, AdObjective } from '../../types/ads';

export function AdPageSetup({ page, assets, objective, canConnect, usesInstagram, profiles, selected, choose }: {
  page: AdAssets['pages'][number]; assets: AdAssets; objective: AdObjective; canConnect: boolean;
  usesInstagram: boolean; profiles: NonNullable<AdAssets['instagram']>; selected: number | null; choose: (id: number | null) => void;
}) {
  const { isSuperAdmin, hasPermission, hasModule } = useAuth();
  const canConfigure = isSuperAdmin() || (hasPermission('manage-whatsapp-setup') && hasModule('whatsapp_setup'));
  const [check, setCheck] = useState(0);
  const [result, setResult] = useState<Awaited<ReturnType<typeof adsService.pageSetup>> | null>();
  const leads = objective === 'LEAD_GENERATION';
  const chat = objective === 'CLICK_TO_WHATSAPP';
  const needsCheck = leads || chat;
  useEffect(() => {
    if (!needsCheck) return;
    let current = true;
    Promise.resolve().then(() => adsService.pageSetup(page.id))
      .then(data => { if (current) setResult(data ?? null); })
      .catch(() => { if (current) setResult(null); });
    return () => { current = false; };
  }, [page.id, check, needsCheck]);

  const settings = canConnect
    ? <Link to="/social/accounts" target="_blank" rel="noopener noreferrer" className="font-medium underline">Social Accounts</Link>
    : 'Social Accounts (ask an admin)';
  const terms = result?.leadgen_tos_accepted;
  const business = result?.has_whatsapp_business_number;
  const missing = selected && !profiles.some(p => p.id === selected);
  const loading = result === undefined;
  if (!needsCheck && !usesInstagram) return null;
  return (
    <section aria-label="Ad setup checks" className="rounded-xl border border-slate-200 bg-white px-4 py-3 text-xs leading-5 text-slate-600">
      <div className="mb-2 flex items-center justify-between gap-2">
        <h4 className="text-sm font-semibold text-slate-900">Ad setup · {page.name}</h4>
        {needsCheck && <button type="button" className="font-medium text-emerald-800 disabled:text-slate-500" disabled={loading}
          onClick={() => { setResult(undefined); setCheck(n => n + 1); }}>{loading ? 'Checking Page…' : 'Recheck Page'}</button>}
      </div>
      <div className="grid gap-3 sm:grid-cols-2">
        {usesInstagram && assets.instagram && (
          <div>
            <label className="font-medium text-slate-800">Instagram profile
              <select className="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-2 py-1.5" value={selected ?? ''}
                onChange={event => choose(Number(event.target.value) || null)}>
                <option value="">Automatic{profiles[0] ? ' · ' + profiles[0].name : ''}</option>
                {missing ? <option value={selected!}>Previously selected profile unavailable</option> : null}
                {profiles.map(ig => <option key={ig.id} value={ig.id}>{ig.name}</option>)}
              </select>
            </label>
            {(!profiles.length || missing) && <p className="mt-1 text-amber-800">No confirmed match for this Page. Instagram Stories may be unavailable. Check {settings} or use Facebook-only placements.</p>}
          </div>
        )}
        {leads && <div>
          <p className="font-medium text-slate-800">Instant form · WhatsApp chat is optional</p>
          {!loading && (terms === false ? <p className="text-amber-800">A Page admin must <a className="underline" href="https://www.facebook.com/ads/leadgen/tos" target="_blank" rel="noopener noreferrer">accept the Lead Ads Terms in Meta</a> for this Page.</p>
            : <p>{terms ? 'Lead Ads Terms accepted.' : 'Meta did not confirm the Lead Ads Terms.'}</p>)}
          {page.webhooks_subscribed === false ? <p className="text-amber-800">Lead sync setup failed. Reconnect the Page in {settings}.</p>
            : <p>{page.webhooks_subscribed ? 'Lead sync subscription saved.' : 'Lead sync subscription unconfirmed.'}</p>}
        </div>}
        {chat && <div>
          <p className="font-medium text-slate-800">WhatsApp Business</p>
          {assets.whatsapp_configured === false ? <p className="text-amber-800">Connect a Business number in {canConfigure
            ? <Link to="/settings/whatsapp" className="underline" target="_blank" rel="noopener noreferrer">WhatsApp Setup</Link> : 'WhatsApp Setup (ask an admin)'}. Reopen this form after setup.</p>
            : assets.whatsapp_configured && <p>A number is configured in WapHub.</p>}
          {!loading && (business === false ? <p className="text-amber-800">This Page has no linked WhatsApp Business number. Register the number with WhatsApp Business and link it to this Page in Meta.</p>
            : <p>{business ? 'Meta reports a Business number on this Page. Check it matches your WapHub number.' : 'Meta did not confirm a Business number for this Page.'}</p>)}
        </div>}
      </div>
    </section>
  );
}
