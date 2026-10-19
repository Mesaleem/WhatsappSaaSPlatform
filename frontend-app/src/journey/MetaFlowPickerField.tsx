import { useEffect, useState } from 'react';
import metaFlowService from '../services/metaFlowService';
import type { MetaFlow } from '../types/metaFlow';

/**
 * The journey Flow node's "Meta Flow ID" (2026-10-18): pick one of this client's published
 * WhatsApp Flows (WhatsApp Flows page) -- it fills the Flow ID and the starting screen -- or type
 * the ID of a flow built elsewhere (Meta's WhatsApp Manager).
 */
export default function MetaFlowPickerField({
  value,
  screenName,
  inputClass,
  onChange,
}: {
  value: unknown;
  screenName: unknown;
  inputClass: string;
  onChange: (patch: Record<string, unknown>) => void;
}) {
  const [flows, setFlows] = useState<MetaFlow[] | null>(null);
  const flowId = value === undefined || value === null ? '' : String(value);

  useEffect(() => {
    metaFlowService
      .list()
      .then((res) => setFlows(res.data.filter((f) => f.status === 'published' && f.meta_flow_id)))
      .catch(() => setFlows([])); // not a Meta plan, or not allowed: typing the ID still works
  }, []);

  const known = (flows ?? []).find((f) => f.meta_flow_id === flowId);
  const [manual, setManual] = useState(false);
  const showInput = manual || (flowId !== '' && flows !== null && !known) || (flows !== null && flows.length === 0);

  return (
    <div className="space-y-1.5">
      {flows !== null && flows.length > 0 && (
        <select
          className={inputClass}
          aria-label="Published WhatsApp Flow"
          value={known ? flowId : showInput ? '__manual' : ''}
          onChange={(e) => {
            const id = e.target.value;
            if (id === '__manual') {
              setManual(true);
              return;
            }
            setManual(false);
            const flow = flows.find((f) => f.meta_flow_id === id);
            const previous = (flows ?? []).find((f) => f.meta_flow_id === flowId);
            // The start screen follows the chosen flow unless it was typed for a flow chosen by hand.
            const keepScreen = screenName && (!previous || previous.first_screen !== screenName);
            onChange({ flowId: id, ...(flow && !keepScreen ? { screenName: flow.first_screen ?? '' } : {}) });
          }}
        >
          <option value="">— choose a published flow —</option>
          {flows.map((f) => (
            <option key={f.id} value={f.meta_flow_id!}>
              {f.name} ({f.meta_flow_id})
            </option>
          ))}
          <option value="__manual">Another flow — type its ID</option>
        </select>
      )}
      {showInput && (
        <input className={inputClass} value={flowId} placeholder="Meta Flow ID, e.g. 1234567890" onChange={(e) => onChange({ flowId: e.target.value.trim() })} />
      )}
      {flows !== null && flows.length === 0 && (
        <p className="text-[11px] text-slate-500">No published flows yet — build one on the WhatsApp Flows page, or type the ID of a flow made in WhatsApp Manager.</p>
      )}
    </div>
  );
}
