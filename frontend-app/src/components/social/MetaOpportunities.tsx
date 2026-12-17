import MetaLibrary from './MetaLibrary';
import { useEffect, useState } from 'react';
import adsService, { type OpportunitySnapshot } from '../../services/adsService';
import type { AdAssetOption } from '../../types/ads';

export function AccountScore({ asset }: { asset: AdAssetOption }) {
  const [snapshot, setSnapshot] = useState<OpportunitySnapshot>();
  const [refresh, setRefresh] = useState(0);
  const [state, setState] = useState<'loading' | 'ready' | 'error'>('loading');
  useEffect(() => {
    let active = true;
    Promise.resolve().then(() => adsService.opportunities(asset.id, refresh > 0))
      .then(result => {
        if (active && result) { setSnapshot(result); setState('ready'); }
        else if (active) setState('error');
      })
      .catch(() => { if (active) setState('error'); });
    return () => { active = false; };
  }, [asset.id, refresh]);

  const id = asset.provider_id?.replace(/^act_/, '');
  const suggestions = snapshot?.suggestions;
  return <div className="text-xs text-slate-700">
    <div className="flex flex-wrap items-center gap-2">
      <strong className="text-slate-900">Meta Opportunity Score</strong>
      <span className="rounded-full bg-emerald-50 px-2 py-1 font-semibold text-emerald-800">
        {state === 'loading' ? 'Checking…' : snapshot?.score != null ? snapshot.score + ' / 100' : 'Unavailable'}
      </span>
      <button type="button" className="font-semibold text-emerald-800 underline disabled:opacity-50" disabled={state === 'loading'}
        onClick={() => { setState('loading'); setSnapshot(undefined); setRefresh(n => n + 1); }}>Refresh score</button>
      {snapshot && <span className="text-slate-500">Checked {new Date(snapshot.checked_at).toLocaleString()}</span>}
    </div>
    {state === 'error' && <p className="mt-1">Could not read this account’s score. Check your connection and retry.</p>}
    {state === 'ready' && <details className="mt-2">
      <summary className="cursor-pointer font-medium">{suggestions?.length ? 'View recommendations (' + suggestions.length + ')' :
        suggestions ? 'No recommendations returned' : 'Recommendations unavailable'}</summary>
      <p className="my-2">These are account-wide suggestions from Meta. Points reflect possible score changes. Results vary. WapHub applies no changes automatically.</p>
      {suggestions?.map((s, i) => <div className="border-t py-2" key={i}>
        <strong>{s.title}</strong>{s.points != null && <span className="ml-2 font-semibold text-emerald-800">+{s.points} points</span>}
        {s.description && <p className="mt-1">{s.description}</p>}
      </div>)}
      {id && /^\d+$/.test(id) && <a className="text-emerald-800 underline" href={'https://adsmanager.facebook.com/adsmanager/manage/campaigns?act=' + id} target="_blank" rel="noopener noreferrer">Review in Ads Manager</a>}
    </details>}
  </div>;
}

export default function MetaOpportunities({ preferred, onAccount }: { preferred?: number | null; onAccount?: (id: number) => void }) {
  const [accounts, setAccounts] = useState<AdAssetOption[]>([]);
  const [id, setId] = useState<number>();
  useEffect(() => {
    let active = true;
    Promise.resolve().then(() => adsService.assets()).then(result => {
      if (active) setAccounts(result?.ad_accounts ?? []);
    }).catch(() => { /* The campaign list reports connection failures. */ });
    return () => { active = false; };
  }, []);
  const selected = accounts.find(a => a.id === (id ?? preferred)) ?? accounts[0];
  useEffect(() => {
    if (selected?.id) onAccount?.(selected.id);
  }, [selected?.id, onAccount]);
  if (!selected) return null;
  return <section className="mb-4 flex flex-wrap items-start gap-4 rounded-xl border border-slate-200 bg-white p-3">
    <label className="max-w-full space-y-1 text-xs text-slate-600">Account for recommendations
    <select aria-label="Account for recommendations" className="block max-w-full rounded-lg border border-slate-200 bg-white p-2 text-xs" value={selected.id} onChange={e => setId(Number(e.target.value))}>
      {accounts.map(a => <option key={a.id} value={a.id}>{a.name} ({a.provider_id})</option>)}
    </select>
    </label>
    <AccountScore key={selected.id} asset={selected} />
    <MetaLibrary key={'library-' + selected.id} account={selected.id} name={selected.name} />
  </section>;
}
