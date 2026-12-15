import { useEffect, useRef, useState } from 'react';
import adsService from '../../services/adsService';
import type { AdCampaign, AdDelivery } from '../../types/ads';

type Results = Record<number, AdDelivery>;
type State = { key: string; rows: Results; loading: boolean; failed: boolean; checked: number };

export function useAdDelivery(campaigns: AdCampaign[], tenant: number | string | null, enabled: boolean) {
  const selection = enabled ? campaigns.filter(c => c.status === 'ACTIVE' || c.status === 'PAUSED')
    .map(c => c.id + ':' + c.status).join(',') : '';
  const key = String(tenant) + '/' + selection;
  const [state, setState] = useState<State>();
  const refresh = useRef<() => void>(() => {});

  useEffect(() => {
    if (!selection) return;
    const ids = selection.split(',').map(value => Number(value.split(':')[0]));
    let cancelled = false;
    let busy = false;
    async function check(manual = false) {
      if (cancelled || busy || document.hidden) return;
      busy = true;
      setState(prev => ({ key, loading: true, failed: prev?.key === key && prev.failed, checked: Date.now(), rows: prev?.key === key ? prev.rows : {} }));
      try {
        const rows: Results = {};
        for (let i = 0; i < ids.length; i += 50) {
          const batch = await adsService.delivery(ids.slice(i, i + 50), manual);
          if (cancelled) return;
          for (const row of batch) rows[row.campaign_id] = row;
        }
        setState({ key, rows, loading: false, failed: false, checked: Date.now() });
      } catch {
        if (!cancelled) setState(prev => ({ key, loading: false, failed: true, checked: Date.now(), rows: prev?.key === key ? prev.rows : {} }));
      } finally {
        busy = false;
      }
    }
    refresh.current = () => { void check(true); };
    const tick = () => { void check(); };
    tick();
    const timer = window.setInterval(tick, 60000);
    document.addEventListener('visibilitychange', tick);
    return () => {
      cancelled = true;
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange', tick);
    };
  }, [key, selection]);

  const current = state?.key === key ? state : undefined;
  return { visible: !!selection, rows: current?.rows ?? {}, loading: current?.loading ?? true,
    failed: !!current?.failed, checked: current?.checked, refresh: () => refresh.current() };
}

export function setupHint(message: string) {
  if (/3858013|verified phone|verify.*phone number/i.test(message)) return 'An ad account admin must complete phone verification in Meta. Leave the lead form SMS setting unchanged.';
  if (/lead.*terms|terms.*lead/i.test(message)) return 'A Page admin must accept the Lead Ads Terms in Meta for the selected Facebook Page.';
  if (/billing|payment method/i.test(message)) return 'Check payment settings for the selected ad account in Meta Billing.';
  if (/whatsapp/i.test(message)) return 'For chat ads, register a WhatsApp Business number, link it to this Page and check WhatsApp Setup.';
  if (/instagram/i.test(message)) return 'Connect the Instagram profile linked to this Page in Social Accounts or choose Facebook-only placements for a new ad.';
  return null;
}
