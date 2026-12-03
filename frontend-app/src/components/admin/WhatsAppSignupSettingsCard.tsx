import { useEffect, useState } from 'react';
import { CheckCircle2, Loader2, MessageCircle, XCircle } from 'lucide-react';
import axiosInstance from '../../core/api/axiosInstance';
import { extractErrorMessage } from '../../utils/apiError';

interface SignupSettings {
  config_id: string | null;
  /** 2026-12-03: Facebook Login for Business configuration for the 'login' mode (optional). */
  login_config_id?: string | null;
  meta_app_id: string | null;
  meta_app_ready: boolean;
  /** 2026-10-20: 'login' = Facebook login + pick a number; 'embedded' = Meta's Embedded Signup (Tech Provider approved). */
  mode?: 'login' | 'embedded';
  ready: boolean;
}

/**
 * Super Admin — WhatsApp Embedded Signup with the platform's Meta app (2026-10-18). With the Meta
 * app above and this configuration ID, every Meta-plan client just clicks "Connect with Facebook"
 * on Channels; Meta's callback fills in its number, WhatsApp Business Account and token.
 */
export default function WhatsAppSignupSettingsCard() {
  const [settings, setSettings] = useState<SignupSettings | null>(null);
  const [configId, setConfigId] = useState('');
  const [loginConfigId, setLoginConfigId] = useState('');
  const [mode, setMode] = useState<'login' | 'embedded'>('login');
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<{ ok: boolean; text: string } | null>(null);

  useEffect(() => {
    axiosInstance
      .get<SignupSettings>('/admin/meta-whatsapp-signup')
      .then((res) => {
        setSettings(res.data);
        setConfigId(res.data.config_id ?? '');
        setLoginConfigId(res.data.login_config_id ?? '');
        setMode(res.data.mode ?? 'login');
      })
      .catch((e: unknown) => setMessage({ ok: false, text: extractErrorMessage(e, 'Could not load the WhatsApp signup settings.') }));
  }, []);

  const save = () => {
    setBusy(true);
    setMessage(null);
    axiosInstance
      .put<SignupSettings>('/admin/meta-whatsapp-signup', { config_id: configId.trim(), login_config_id: loginConfigId.trim(), mode })
      .then((res) => {
        setSettings(res.data);
        setMessage({ ok: true, text: res.data.ready ? 'Saved. Clients on Meta plans can now connect with Facebook.' : 'Saved. Add the Meta app (App ID and secret) above to finish.' });
      })
      .catch((e: unknown) => setMessage({ ok: false, text: extractErrorMessage(e, 'Could not save.') }))
      .finally(() => setBusy(false));
  };

  return (
    <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" aria-label="WhatsApp Embedded Signup">
      <div className="flex items-start justify-between gap-3">
        <div>
          <h2 className="flex items-center gap-2 text-base font-semibold text-slate-900">
            <MessageCircle className="h-4 w-4 text-emerald-700" /> WhatsApp Embedded Signup
          </h2>
          <p className="mt-1 text-sm text-slate-500">
            Lets every client on a Meta plan connect its WhatsApp number with one click ("Connect with Facebook" on Channels), using the Meta app above. In Meta for Developers, open your app → WhatsApp → Embedded Signup → Configurations, and paste the configuration ID here.
          </p>
        </div>
        {settings && (
          <span className={`flex flex-shrink-0 items-center gap-1 rounded-full px-2.5 py-1 text-xs font-semibold ${settings.ready ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'}`}>
            {settings.ready ? <CheckCircle2 className="h-3.5 w-3.5" /> : <XCircle className="h-3.5 w-3.5" />} {settings.ready ? 'Ready' : 'Not set up'}
          </span>
        )}
      </div>

      {settings && !settings.meta_app_ready && (
        <p className="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">Save the Meta app's App ID and App Secret in the Meta card above first.</p>
      )}

      <fieldset className="mt-4 space-y-2" aria-label="How clients connect">
        <legend className="text-sm font-medium text-slate-700">How "Connect with Facebook" works</legend>
        <label className="flex cursor-pointer items-start gap-2 text-sm text-slate-700">
          <input type="radio" name="wa-signup-mode" className="mt-0.5 h-4 w-4 accent-emerald-600" checked={mode === 'login'} onChange={() => setMode('login')} />
          <span>
            <span className="font-medium">Facebook login</span> — the client logs in with Facebook and picks its number. Works now, before Meta's Tech Provider approval (for people with a role on the Meta app until App Review gives Advanced Access). If your Meta app uses Facebook Login for Business, add its login configuration ID below.
          </span>
        </label>
        <label className="flex cursor-pointer items-start gap-2 text-sm text-slate-700">
          <input type="radio" name="wa-signup-mode" className="mt-0.5 h-4 w-4 accent-emerald-600" checked={mode === 'embedded'} onChange={() => setMode('embedded')} />
          <span>
            <span className="font-medium">Embedded Signup</span> — Meta's full signup (can also add a new number). Switch to this once Meta has approved this app as a Tech Provider; needs the configuration ID below.
          </span>
        </label>
      </fieldset>

      {mode === 'login' && (
        <div className="mt-4">
          <label htmlFor="wa-login-config" className="mb-1 block text-sm font-medium text-slate-700">
            Facebook login configuration ID
          </label>
          <input
            id="wa-login-config"
            value={loginConfigId}
            onChange={(e) => setLoginConfigId(e.target.value)}
            inputMode="numeric"
            placeholder="e.g. 123123123123123"
            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100"
          />
          <p className="mt-1 text-xs text-slate-500">
            Facebook Login for Business → Configurations: a configuration with a User access token and the whatsapp_business_management and whatsapp_business_messaging permissions. Leave it empty to ask for those permissions directly (works only for people with a role on the Meta app).
          </p>
        </div>
      )}

      <div className="mt-4 flex flex-wrap items-end gap-3">
        <div className="min-w-[240px] flex-1">
          <label htmlFor="wa-signup-config" className="mb-1 block text-sm font-medium text-slate-700">
            Embedded Signup configuration ID{mode === 'embedded' && <> <span className="text-red-500">*</span></>}
          </label>
          <input
            id="wa-signup-config"
            value={configId}
            onChange={(e) => setConfigId(e.target.value)}
            inputMode="numeric"
            placeholder="e.g. 123123123123123"
            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100"
          />
          {mode === 'embedded' && <p className="mt-1 text-xs text-slate-500">Required for Embedded Signup mode.</p>}
          {settings?.meta_app_id && <p className="mt-1 text-xs text-slate-500">Meta app: <span className="font-mono">{settings.meta_app_id}</span></p>}
        </div>
        <button type="button" onClick={save} disabled={busy} className="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60">
          {busy && <Loader2 className="h-4 w-4 animate-spin" />} Save
        </button>
      </div>
      {message && <p className={`mt-3 text-sm ${message.ok ? 'text-emerald-700' : 'text-red-600'}`}>{message.text}</p>}
    </section>
  );
}
