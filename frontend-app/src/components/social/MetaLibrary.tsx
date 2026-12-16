import { useEffect, useState } from 'react';
import api from '../../core/api/axiosInstance';
import { extractErrorMessage } from '../../utils/apiError';

interface Ad { meta_ad_id: string; campaign_name: string; ad_name: string; delivery: string; updated_at: string }
interface Library {
  ads: { data: Ad[]; last_page: number };
  local: { meta_ad_id: string; name: string }[];
  tests: { id: number; study_id: string | null; status: string; settings: { name: string; ads: string[]; percent: number } }[];
}
const url = '/social/ads/library';
const field = 'block w-full min-w-0 rounded-lg border border-slate-200 bg-white p-2';
const btn = 'rounded-lg border border-emerald-200 px-3 py-2 font-medium text-emerald-800 hover:bg-emerald-50 disabled:opacity-50';

export default function MetaLibrary({ account, name }: { account: number; name: string }) {
  const [open, setOpen] = useState(false);
  const [list, setList] = useState<Library>();
  const [query, setQuery] = useState({ search: '', page: 1 });
  const [after, setAfter] = useState<string | null>(null);
  const [picked, setPicked] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const [note, setNote] = useState('');
  const [error, setError] = useState('');
  const [title, setTitle] = useState('');
  const [start, setStart] = useState('');
  const [end, setEnd] = useState('');
  const [percent, setPercent] = useState('');
  const ids = Object.keys(picked);
  useEffect(() => {
    if (!open) return;
    let current = true;
    setList(undefined);
    const timer = setTimeout(() => {
      api.get<Library>(url, { params: { ad_account_id: account, ...query } })
        .then(res => { if (current) setList(res.data); })
        .catch(err => { if (current) setError(extractErrorMessage(err, 'Could not load the ad library.')); });
    }, 250);
    return () => { current = false; clearTimeout(timer); };
  }, [query, account, open]);

  async function run(task: () => Promise<void>) {
    if (busy) return;
    setBusy(true);
    setError('');
    setNote('');
    try { await task(); }
    catch (err) { setError(extractErrorMessage(err, 'Could not complete the request. Check the account before retrying.')); }
    finally { setBusy(false); }
  }
  function sync(cursor: string | null) {
    void run(async () => {
      const { data } = await api.post<{ synced: number; after: string | null }>(url + '/import', { ad_account_id: account, after: cursor });
      setAfter(data.after);
      setNote(data.synced + ' external ads synced in this batch.');
      setQuery({ page: 1, search: '' });
    });
  }
  function submit() {
    const from = Date.parse(start);
    const to = Date.parse(end);
    if (!title.trim() || !(from > Date.now() && to > from) || !Number.isInteger(+percent) || +percent < 1 || +percent > 100) {
      return setError('Enter a test name, future dates in order and a budget share from 1 to 100%.');
    }
    if (!window.confirm('Submit a paid Meta test on ' + name + '?\n' + Object.values(picked).join('\n') + '\n' +
      percent + '% of lifetime budget · ' + start + ' to ' + end + ' (local time). This changes delivery and can spend money.')) return;
    void run(async () => {
      try {
        await api.post(url + '/studies', { ad_account_id: account, ads: ids, confirm: true, name: title.trim(),
          percent: +percent, start: Math.floor(from / 1000), end: Math.floor(to / 1000) });
        setPicked({});
        setNote('Test submitted to Meta. Check results after the test ends.');
      } finally { setQuery(q => ({ ...q })); }
    });
  }
  function result(id: number) {
    void run(async () => {
      const { data } = await api.get<{ high_performers: string[] }>(url + '/studies/' + id, { params: { ad_account_id: account } });
      setNote(data.high_performers.length ? 'High-performing ad IDs · ' + data.high_performers.join(', ') : 'Meta has not returned a high performer.');
    });
  }
  function option(id: string, display: string) {
    return <label className="flex items-center gap-2 border-t border-slate-100 py-2" key={id}>
      <input type="checkbox" disabled={busy || (!picked[id] && ids.length === 2)} checked={!!picked[id]} onChange={e => {
        const next = { ...picked };
        if (e.target.checked) next[id] = display + ' · ' + id;
        else delete next[id];
        setPicked(next);
      }} />
      <span>{display} <span className="text-slate-500">· {id}</span></span>
    </label>;
  }
  return <details className="w-full min-w-0 text-xs text-slate-700" onToggle={e => setOpen(e.currentTarget.open)}>
    <summary className="cursor-pointer font-semibold text-emerald-800">Campaign library & creative A/B tests · {name}</summary>
    {open && <div className="mt-3 space-y-3">
      <p>Import campaign names, ads and delivery snapshots. Imported ads stay outside automatic pause rules. Use search to find an ad and select two to plan a test.</p>
      <div className="flex flex-wrap gap-2">
        <button className={btn} disabled={busy} onClick={() => sync(null)}>Import from Meta</button>
        {after && <button className={btn} disabled={busy} onClick={() => sync(after)}>Import next batch</button>}
        <input aria-label="Search ad library" placeholder="Campaign, ad or ID" value={query.search} className="rounded-lg border px-3" maxLength={100}
          onChange={e => setQuery({ page: 1, search: e.target.value })} />
      </div>
      {list && <div className="max-h-64 overflow-auto">
        {list.local.map(ad => option(ad.meta_ad_id, 'WapHub · ' + ad.name))}
        {list.ads.data.map(ad => option(ad.meta_ad_id, ad.campaign_name + ' / ' + ad.ad_name + ' · ' + ad.delivery + ' at ' + ad.updated_at + ' UTC'))}
        {!list.local.length && !list.ads.data.length && <p>No matching ads in this library.</p>}
        {list.ads.last_page > 1 && <div className="flex gap-2">
          <button className={btn} disabled={query.page <= 1} onClick={() => setQuery({ ...query, page: query.page - 1 })}>Previous</button>
          <button className={btn} disabled={query.page >= list.ads.last_page} onClick={() => setQuery({ ...query, page: query.page + 1 })}>Next</button>
        </div>}
      </div>}
      {!!ids.length && <p>{Object.values(picked).join(' vs ')} <button className="underline" onClick={() => setPicked({})}>Clear selection</button></p>}
      {ids.length === 2 && <fieldset disabled={busy} className="space-y-3 rounded-lg bg-slate-50 p-3">
        <p>50/50 paid test · Meta checks eligibility. Use two compatible ads and change only the creative. Times use your device timezone.</p>
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <label>Test name<input className={field} value={title} maxLength={100} onChange={e => setTitle(e.target.value)} /></label>
          <label>Lifetime budget share (%)<input className={field} type="number" min={1} max={100} value={percent} onChange={e => setPercent(e.target.value)} /></label>
          <label>Start<input className={field} type="datetime-local" value={start} onChange={e => setStart(e.target.value)} /></label>
          <label>End<input className={field} type="datetime-local" value={end} onChange={e => setEnd(e.target.value)} /></label>
        </div>
        <button type="button" className={btn} onClick={submit}>Review paid test</button>
      </fieldset>}
      {list?.tests.map(t => <p key={t.id}>{t.settings.name} · {t.settings.ads.join(' vs ')} · {t.settings.percent}% · {t.status} {t.study_id
        ? <button disabled={busy} className="underline" onClick={() => result(t.id)}>Get results</button>
        : '· Check Meta Experiments before retrying'}</p>)}
      {busy && <p role="status">Contacting Meta…</p>}
      {note && <p role="status">{note}</p>}
      {error && <p role="alert" className="text-red-700">{error}</p>}
    </div>}
  </details>;
}
