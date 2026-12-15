import { Link } from 'react-router-dom';
import type { AdCampaign, AdDelivery } from '../../types/ads';
import { setupHint } from './useAdDelivery';

const labels: Record<string, string> = {
  PENDING_REVIEW: 'In review', IN_REVIEW: 'In review', IN_PROCESS: 'Processing', PREPARING: 'Preparing', PROCESSING: 'Processing',
  PREAPPROVED: 'Preapproved', WITH_ISSUES: 'Action needed', DISAPPROVED: 'Rejected',
  PENDING_BILLING_INFO: 'Billing required', CAMPAIGN_PAUSED: 'Campaign paused',
  ADSET_PAUSED: 'Ad set paused', PAUSED: 'Ad paused', ARCHIVED: 'Archived', DELETED: 'Deleted',
};

const checkedTime = new Intl.DateTimeFormat('en-IN', {
  timeZone: 'Asia/Kolkata', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', hour12: true,
});

export function AdDeliveryStatus({ campaign, row, loading, failed, checked, canConnect }: {
  campaign: AdCampaign; row?: AdDelivery; loading: boolean; failed: boolean; checked?: number; canConnect: boolean;
}) {
  const snap = row?.snapshot;
  const time = snap ? Date.parse(snap.checked_at) : NaN;
  const stale = failed || !!row?.error || (snap && (!Number.isFinite(time) || (checked ?? time) - time > 120000));
  const start = Date.parse(snap?.start_time ?? campaign.start_time ?? '');
  const end = Date.parse(snap?.end_time ?? campaign.end_time ?? '');
  const issues = snap?.issues ?? [];
  const status = snap?.status;
  let title = loading ? 'Checking delivery…' : 'Delivery unavailable';
  if (status === 'ACTIVE') {
    if (end <= time) title = 'Schedule ended';
    else if (start > time) title = 'Scheduled';
    else if (issues.length) title = 'Check delivery';
    else title = snap?.impressions ? 'Impressions recorded' : 'Delivery unconfirmed';
  } else if (status) title = labels[status] ?? status.replaceAll('_', ' ');
  const warning = issues.length > 0 || ['WITH_ISSUES', 'DISAPPROVED', 'PENDING_BILLING_INFO'].includes(status ?? '');
  const color = stale || !snap ? 'bg-slate-100 text-slate-700'
    : warning ? 'bg-amber-50 text-amber-900' : title === 'Impressions recorded' ? 'bg-emerald-50 text-emerald-800' : 'bg-blue-50 text-blue-800';
  const account = row?.ad_account?.replace(/^act_/, '');
  const hint = setupHint(issues.join(' ') + ' ' + status);
  return (
    <div className="min-w-[170px] max-w-[270px] space-y-1 text-xs leading-4 text-slate-600">
      <span className={'inline-block rounded-full px-2.5 py-1 font-semibold ' + color}>{stale && snap ? 'Last known · ' : ''}{title}</span>
      {snap && Number.isFinite(time) && <p>Checked {checkedTime.format(time)} IST</p>}
      {row?.error === 'reconnect' ? <p>Reconnect the ad account in {canConnect ? <Link className="underline" to="/social/accounts">Social Accounts</Link> : 'Social Accounts'}.</p>
        : row?.error === 'no_ad' ? <p>No linked Meta ad ID.</p>
        : row?.error === 'permission' ? <p>Meta denied access. Check ad account permissions in Social Accounts.</p>
        : row?.error === 'ad_access' ? <p>Meta could not read this ad. Check the ad ID and account access below.</p>
        : row?.error === 'rate_limit' ? <p>Meta is limiting requests. Wait before refreshing.</p>
        : stale ? <p>Could not verify current delivery. Refresh to retry.</p>
        : title === 'Processing' ? <p>Meta is processing the ad. Delivery is pending.</p>
        : title === 'In review' ? <p>Waiting for Meta approval.</p>
        : title === 'Delivery unconfirmed' ? <p>Meta enabled the ad. No impressions confirmed for today.</p> : null}
      {snap?.impressions != null && <p>{snap.impressions.toLocaleString('en-IN')} impressions · {snap.report_date || 'report date unavailable'}</p>}
      {issues.map(issue => <p className="break-words text-amber-800" key={issue}>{issue}</p>)}
      {hint && <p>{hint}</p>}
      {warning && !hint && !stale && <p>Check the ad details in Meta before making changes.</p>}
      {row?.ad_id && <details>
        <summary className="cursor-pointer font-medium text-emerald-800">Ad details</summary>
        <p>Ad ID {row.ad_id}</p>
        {account && <p>Ad account {account}</p>}
        {status && <p>Meta status · {status}</p>}
        {account && /^\d+$/.test(account) && /^\d+$/.test(row.ad_id) &&
          <a className="underline" target="_blank" rel="noopener noreferrer" href={'https://adsmanager.facebook.com/adsmanager/manage/ads?act=' + account + '&selected_ad_ids=' + row.ad_id}>Open this ad in Meta</a>}
      </details>}
    </div>
  );
}
