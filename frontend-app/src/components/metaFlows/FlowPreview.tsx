import { useEffect, useState } from 'react';
import { Calendar, ChevronDown, ChevronLeft, X } from 'lucide-react';
import type { FlowComponent, FlowJson } from '../../types/metaFlow';

/**
 * A phone-style preview of a Meta Flow JSON (2026-10-18), drawn here from the JSON so it updates as
 * the client types -- an approximation of WhatsApp's look. Meta's exact preview link is available
 * once the flow has been sent to Meta.
 */
export default function FlowPreview({ json }: { json: FlowJson | null }) {
  const screens = Array.isArray(json?.screens) ? json!.screens : [];
  const [index, setIndex] = useState(0);
  useEffect(() => {
    if (index >= screens.length) setIndex(0);
  }, [screens.length, index]);

  if (screens.length === 0) {
    return (
      <div className="flex h-full min-h-[420px] items-center justify-center rounded-2xl border border-dashed border-slate-300 bg-slate-50 p-6 text-center text-sm text-slate-500">
        No preview yet. Generate the flow with AI, or write the JSON in the editor.
      </div>
    );
  }

  const screen = screens[index] ?? screens[0];
  const goTo = (name?: string) => {
    const i = screens.findIndex((s) => s.id === name);
    if (i >= 0) setIndex(i);
  };

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap gap-1.5" role="tablist" aria-label="Screens">
        {screens.map((s, i) => (
          <button
            key={`${s.id}-${i}`}
            type="button"
            role="tab"
            aria-selected={i === index}
            onClick={() => setIndex(i)}
            className={`rounded-full px-2.5 py-1 font-mono text-[11px] font-semibold ${i === index ? 'bg-emerald-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'}`}
          >
            {s.id}
          </button>
        ))}
      </div>
      <div className="mx-auto w-full max-w-[320px] overflow-hidden rounded-[2rem] border-[6px] border-slate-800 bg-white shadow-xl">
        <div className="flex items-center gap-2 border-b border-slate-100 px-3 py-2.5">
          {index > 0 ? <ChevronLeft className="h-4 w-4 text-slate-500" /> : <X className="h-4 w-4 text-slate-500" />}
          <p className="flex-1 truncate text-center text-sm font-semibold text-slate-900">{screen.title || screen.id}</p>
          <span className="w-4" />
        </div>
        <div className="max-h-[440px] min-h-[360px] space-y-3 overflow-y-auto px-4 py-4">
          {(screen.layout?.children ?? []).map((c, i) => (
            <Component key={i} c={c} onNavigate={goTo} />
          ))}
        </div>
      </div>
    </div>
  );
}

function Component({ c, onNavigate }: { c: FlowComponent; onNavigate: (screen?: string) => void }) {
  const label = String(c.label ?? c.text ?? '');
  const field = 'w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-400';
  const req = c.required ? <span className="text-red-500"> *</span> : null;

  switch (c.type) {
    case 'Form':
      return (
        <div className="space-y-3">
          {(c.children ?? []).map((x, i) => (
            <Component key={i} c={x} onNavigate={onNavigate} />
          ))}
        </div>
      );
    case 'TextHeading':
      return <p className="text-lg font-bold text-slate-900">{label}</p>;
    case 'TextSubheading':
      return <p className="text-base font-semibold text-slate-800">{label}</p>;
    case 'TextBody':
      return <p className="text-sm text-slate-700">{label}</p>;
    case 'TextCaption':
      return <p className="text-xs text-slate-500">{label}</p>;
    case 'TextInput':
    case 'TextArea':
      return (
        <div>
          <p className="mb-1 text-xs font-medium text-slate-600">{label}{req}</p>
          <div className={`${field} ${c.type === 'TextArea' ? 'h-16' : ''}`}>{c['helper-text'] ? String(c['helper-text']) : ''}</div>
        </div>
      );
    case 'DatePicker':
      return (
        <div>
          <p className="mb-1 text-xs font-medium text-slate-600">{label}{req}</p>
          <div className={`${field} flex items-center justify-between`}>Select date <Calendar className="h-4 w-4" /></div>
        </div>
      );
    case 'Dropdown':
      return (
        <div>
          <p className="mb-1 text-xs font-medium text-slate-600">{label}{req}</p>
          <div className={`${field} flex items-center justify-between`}>Select <ChevronDown className="h-4 w-4" /></div>
        </div>
      );
    case 'RadioButtonsGroup':
    case 'CheckboxGroup':
      return (
        <div>
          <p className="mb-1.5 text-xs font-medium text-slate-600">{label}{req}</p>
          <div className="space-y-1.5">
            {(c['data-source'] ?? []).map((o) => (
              <p key={o.id} className="flex items-center gap-2 text-sm text-slate-700">
                <span className={`h-4 w-4 flex-shrink-0 border border-slate-400 ${c.type === 'RadioButtonsGroup' ? 'rounded-full' : 'rounded'}`} />
                {o.title}
              </p>
            ))}
          </div>
        </div>
      );
    case 'OptIn':
      return (
        <p className="flex items-center gap-2 text-sm text-slate-700">
          <span className="h-4 w-4 flex-shrink-0 rounded border border-slate-400" />
          {label}
        </p>
      );
    case 'Footer': {
      const action = c['on-click-action'];
      return (
        <button
          type="button"
          onClick={() => (action?.name === 'navigate' ? onNavigate(action.next?.name) : undefined)}
          className="mt-2 w-full rounded-full bg-emerald-600 py-2.5 text-sm font-semibold text-white"
          title={action?.name === 'complete' ? 'Completes the flow and sends the answers back' : action?.name === 'navigate' ? `Goes to ${action.next?.name}` : undefined}
        >
          {label || 'Continue'}
        </button>
      );
    }
    default:
      return <p className="rounded bg-slate-50 px-2 py-1 font-mono text-[11px] text-slate-400">{c.type}</p>;
  }
}
