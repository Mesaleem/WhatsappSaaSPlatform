import { useEffect, useRef, useState } from 'react';
import adsDashboardService from '../../services/adsDashboardService';
import type { AdsDashboardQuery } from '../../types/adsDashboard';

// Key this control by tenant and range. Never continue a batch after a client switch.
export default function SyncMetaReports({ query, onDone }: { query: AdsDashboardQuery; onDone: () => void }) {
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState('');
  const request = useRef<AbortController | null>(null);
  const reload = useRef(onDone);
  useEffect(() => { reload.current = onDone; }, [onDone]);
  useEffect(() => () => request.current?.abort(), []);

  async function sync() {
    if (busy) return;
    const controller = new AbortController();
    request.current = controller;
    setBusy(true);
    setMessage('');
    let after = 0;
    let days = 0;
    let failed = 0;
    let empty = 0;
    try {
      while (!controller.signal.aborted) {
        const batch = await adsDashboardService.sync(query, after, controller.signal);
        if (controller.signal.aborted) return;
        days += batch.days;
        failed += batch.failed;
        empty += batch.empty;
        if (!batch.next_after || batch.next_after <= after) break;
        after = batch.next_after;
        setMessage(days + ' daily records updated…');
      }
      setMessage([
        days ? days + ' daily records updated.' : '',
        empty ? 'Meta returned no daily data for ' + empty + ' campaign(s).' : '',
        failed ? 'Could not sync ' + failed + ' campaign(s). Check Social Accounts or retry.' : '',
        !days && !empty && !failed ? 'No linked campaigns to sync.' : '',
      ].filter(Boolean).join(' '));
    } catch {
      if (!controller.signal.aborted) setMessage('Sync incomplete. Stored figures may be out of date. Try again.');
    } finally {
      if (!controller.signal.aborted) {
        setBusy(false);
        if (days) reload.current();
      }
    }
  }

  return <div className="flex flex-wrap items-center gap-2 text-xs">
    <button type="button" disabled={busy} onClick={sync}
      className="rounded-lg border border-emerald-200 bg-white px-3 py-2 font-medium text-emerald-800 disabled:opacity-60">
      {busy ? 'Syncing Meta…' : 'Sync Meta reports'}
    </button>
    <span role="status" className="text-slate-600">{message}</span>
  </div>;
}
