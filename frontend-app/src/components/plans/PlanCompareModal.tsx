import { useEffect, useRef } from 'react';
import { X } from 'lucide-react';
import PlanCompareTable from './PlanCompareTable';
import type { PlanCardPlan } from './PlanCard';

/**
 * "Compare plans" in a modal (owner request 2026-10-18): the same table on the website and in the
 * app. Closes on ×, Esc or a click outside; the table scrolls inside the panel.
 */
export default function PlanCompareModal({ plans, highlightKey, showCustom = true, onClose }: { plans: PlanCardPlan[]; highlightKey?: string | null; showCustom?: boolean; onClose: () => void }) {
  const closeRef = useRef<HTMLButtonElement>(null);

  useEffect(() => {
    closeRef.current?.focus();
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
    };
    window.addEventListener('keydown', onKey);
    const overflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    return () => {
      window.removeEventListener('keydown', onKey);
      document.body.style.overflow = overflow;
    };
  }, [onClose]);

  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4"
      onMouseDown={(e) => {
        if (e.target === e.currentTarget) onClose();
      }}
    >
      <div role="dialog" aria-modal="true" aria-labelledby="compare-plans-title" className="flex max-h-[90vh] w-full max-w-6xl flex-col rounded-2xl bg-white shadow-2xl">
        <div className="flex items-center justify-between gap-4 border-b border-slate-200 px-6 py-4">
          <div>
            <h2 id="compare-plans-title" className="font-display text-lg font-bold text-slate-900">
              Compare plans
            </h2>
            <p className="text-xs text-slate-500">Every plan side by side: price, messages, limits and features.</p>
          </div>
          <button
            ref={closeRef}
            type="button"
            onClick={onClose}
            className="rounded-lg p-1.5 text-slate-500 hover:bg-slate-100 hover:text-slate-700"
            aria-label="Close"
          >
            <X className="h-5 w-5" />
          </button>
        </div>
        <div className="overflow-auto p-4 sm:p-6">
          <PlanCompareTable plans={plans} highlightKey={highlightKey} showCustom={showCustom} />
        </div>
      </div>
    </div>
  );
}
