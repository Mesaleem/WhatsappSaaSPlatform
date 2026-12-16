import { useState } from 'react';
import aiService from '../../services/aiService';
import { extractErrorMessage } from '../../utils/apiError';

export default function CampaignAdvice({ id }: { id: number }) {
  const [result, setResult] = useState<Awaited<ReturnType<typeof aiService.analyse>>>();
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  async function analyse() {
    if (busy) return;
    setBusy(true);
    setError('');
    try { setResult(await aiService.analyse(id)); }
    catch (err) { setError(extractErrorMessage(err, 'Analysis unavailable. Check the campaign metrics.')); }
    finally { setBusy(false); }
  }
  return <details className="mt-2 max-w-sm whitespace-normal text-xs text-slate-600">
    <summary className="cursor-pointer font-medium text-emerald-800">AI performance review</summary>
    <p className="my-2">Uses synced totals from the last 7 days. Advice only. No campaign changes.</p>
    {result && <><p>{result.days} daily snapshots through {result.through}</p>
      {Object.entries(result.advice).map(([key, value]) => <p className="my-2" key={key}><strong className="block capitalize">{key}</strong>{value}</p>)}</>}
    {error && <p role="alert" className="text-red-700">{error}</p>}
    <button type="button" disabled={busy} onClick={analyse} className="font-medium text-emerald-800 underline">{busy ? 'Analysing…' : 'Analyse · Uses AI credits'}</button>
  </details>;
}
