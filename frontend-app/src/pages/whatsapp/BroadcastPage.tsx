import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { AlertTriangle, Info } from 'lucide-react';
import { useAuth } from '../../core/context/AuthContext';
import whatsappService from '../../services/whatsappService';
import { TemplateMessageTab } from '../alerts/SendAlertPage';

/**
 * Broadcast (owner request 2026-10-18, like Connexxa) — Meta plans: one approved Meta template to
 * many people at once (typed numbers, a CSV / Excel file or contact groups), now or scheduled.
 * Same sending form, rules, cooldown and wallet charges as Send Notification, opened in bulk mode.
 * (Not the Super Admin's email / in-app "Notifications" broadcast.)
 */
export default function BroadcastPage() {
  const { isReadOnly } = useAuth();
  const [waStatus, setWaStatus] = useState<'connected' | 'connecting' | 'disconnected' | null>(null);

  useEffect(() => {
    let cancelled = false;
    whatsappService
      .status()
      .then((res) => !cancelled && setWaStatus(res.status))
      .catch(() => !cancelled && setWaStatus(null));
    return () => {
      cancelled = true;
    };
  }, []);

  const disconnected = waStatus === 'disconnected';

  return (
    <div className="p-6">
      <div className="w-full space-y-6">
        <div>
          <h1 className="text-xl font-semibold text-slate-900">Broadcast</h1>
          <p className="mt-1 text-sm text-slate-500">Send one approved Meta template to many customers at once — type the numbers, upload a CSV or Excel file, or pick contact groups. Send now or schedule it.</p>
        </div>

        <p className="flex items-start gap-2 rounded-xl border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-800">
          <Info className="mt-0.5 h-4 w-4 flex-shrink-0" />
          Each message is charged from your message wallet by the template's category (marketing, utility or authentication). Marketing broadcasts must follow Meta's messaging guidelines.
        </p>

        {disconnected && (
          <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm">
            <span className="flex items-center gap-2 font-medium text-amber-800"><AlertTriangle className="h-4 w-4" /> Your WhatsApp number is not connected.</span>
            <Link to="/settings/whatsapp" className="rounded-lg border border-amber-300 bg-white px-3 py-1.5 text-sm font-semibold text-amber-800 hover:bg-amber-100">Go to Channels</Link>
          </div>
        )}

        <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
          <TemplateMessageTab disabled={disconnected} readOnly={isReadOnly()} initialBulk />
        </div>
      </div>
    </div>
  );
}
