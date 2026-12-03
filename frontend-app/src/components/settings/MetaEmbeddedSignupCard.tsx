import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { CheckCircle2, LogIn, Loader2, XCircle } from 'lucide-react';
import { Link } from 'react-router-dom';
import { useAuth } from '../../core/context/AuthContext';
import whatsappService from '../../services/whatsappService';
import type { MetaAppCredentialsResponse, MetaLoginAccountsResponse } from '../../types/whatsapp';
import { describeApiError } from '../../utils/apiError';
import { loadFacebookSdk, waitForEmbeddedSignupMessage } from '../../utils/facebookSdk';
import DismissibleAlert from '../common/DismissibleAlert';

const inputClass =
  'mt-1.5 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 shadow-sm outline-none transition focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100';

/**
 * Phase 1 — Meta Channel Creation / Embedded Signup (per-tenant Meta App
 * model, confirmed with the user over the shared-platform-App alternative
 * — see the roadmap doc's Phase 1 / Open Questions). Two steps:
 *
 *   1. The tenant pastes their own Facebook App's ID/Secret/Embedded-
 *      Signup Config ID (created by them in Meta's Developer Console —
 *      that creation step itself happens outside this app, on Meta's
 *      site, and can take days if App Review is still pending).
 *   2. "Connect with Facebook" — FB.login() opens Meta's hosted Embedded
 *      Signup flow; on completion this exchanges the returned code for a
 *      channel connection via MetaConfigController::oauthExchange().
 *
 * Renders above MetaConfigCard, which stays as the manual/advanced
 * fallback (e.g. for a tenant who already has a long-lived token from
 * some other setup). Both write to the same WhatsAppSession row, so
 * either path leaves the tenant in the same "configured" state.
 */
/** `onConnected` (Channels wizard, 2026-10-18): called after a successful connect instead of reloading the page. */
export default function MetaEmbeddedSignupCard({ onConnected }: { onConnected?: () => void } = {}) {
  const { hasRole, isSuperAdmin } = useAuth();
  const isAdmin = hasRole('admin');

  const [appConfig, setAppConfig] = useState<MetaAppCredentialsResponse | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);

  const [metaAppId, setMetaAppId] = useState('');
  const [metaAppSecret, setMetaAppSecret] = useState('');
  const [metaConfigId, setMetaConfigId] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});

  const [isSavingApp, setIsSavingApp] = useState(false);
  const [saveAppError, setSaveAppError] = useState<string | null>(null);
  const [saveAppSuccess, setSaveAppSuccess] = useState<string | null>(null);

  const [isConnecting, setIsConnecting] = useState(false);
  // 2026-10-18: the client's own Meta app is optional -- with the platform's app it only clicks Connect.
  const [ownAppOpen, setOwnAppOpen] = useState(false);
  const [connectError, setConnectError] = useState<string | null>(null);
  const [connectSuccess, setConnectSuccess] = useState<string | null>(null);
  // 2026-10-20 — login mode: the WhatsApp accounts / numbers the user shared, to pick one.
  const [picker, setPicker] = useState<MetaLoginAccountsResponse | null>(null);
  const [chosen, setChosen] = useState<{ waba_id: string; phone_number_id: string } | null>(null);
  const [isSavingNumber, setIsSavingNumber] = useState(false);

  const loadAppConfig = useCallback(async () => {
    if (!isAdmin) {
      setIsLoading(false);
      return;
    }
    setIsLoading(true);
    setLoadError(null);
    try {
      const data = await whatsappService.getMetaAppCredentials();
      setAppConfig(data);
      setMetaAppId(data.meta_app_id ?? '');
      setMetaConfigId(data.meta_config_id ?? '');
    } catch (err) {
      setLoadError(describeApiError(err, 'Could not load your Meta App credentials.').message);
    } finally {
      setIsLoading(false);
    }
  }, [isAdmin]);

  useEffect(() => {
    void loadAppConfig();
  }, [loadAppConfig]);

  const clearFieldError = (field: string) => {
    setFieldErrors((prev) => {
      if (!(field in prev)) return prev;
      const next = { ...prev };
      delete next[field];
      return next;
    });
  };

  const handleSaveAppCredentials = async (event: FormEvent) => {
    event.preventDefault();
    if (isSavingApp) return;

    setSaveAppError(null);
    setSaveAppSuccess(null);

    const nextFieldErrors: Record<string, string> = {};
    if (!metaAppId.trim()) nextFieldErrors.meta_app_id = 'App ID is required.';
    if (!metaAppSecret.trim()) nextFieldErrors.meta_app_secret = 'App Secret is required.';
    if (!metaConfigId.trim()) nextFieldErrors.meta_config_id = 'Embedded Signup Config ID is required.';

    if (Object.keys(nextFieldErrors).length > 0) {
      setFieldErrors(nextFieldErrors);
      return;
    }

    setFieldErrors({});
    setIsSavingApp(true);
    try {
      const result = await whatsappService.saveMetaAppCredentials({
        meta_app_id: metaAppId.trim(),
        meta_app_secret: metaAppSecret.trim(),
        meta_config_id: metaConfigId.trim(),
      });
      setAppConfig({ configured: true, meta_app_id: result.meta_app_id, meta_config_id: result.meta_config_id });
      setMetaAppSecret('');
      setSaveAppSuccess('App credentials saved.');
    } catch (err) {
      const described = describeApiError(err, 'Could not verify this App ID / App Secret pair with Meta.');
      setFieldErrors(described.fieldErrors);
      setSaveAppError(described.message);
    } finally {
      setIsSavingApp(false);
    }
  };

  const handleConnectWithFacebook = async () => {
    if (!appConfig?.configured) return;

    setConnectError(null);
    setConnectSuccess(null);
    setIsConnecting(true);

    try {
      const { mode, meta_app_id, meta_config_id, scope } = await whatsappService.startMetaOAuth();

      await loadFacebookSdk(meta_app_id);

      // 2026-10-20 — login mode (before Meta's Tech Provider approval): a Facebook login with the WhatsApp
      // permissions, then the user picks one of the numbers it shared; the server keeps the token.
      if (mode === 'login') {
        const token = await new Promise<string>((resolve, reject) => {
          if (!window.FB) {
            reject(new Error('Facebook SDK did not load. Turn off ad blockers on this page and try again.'));
            return;
          }
          window.FB.login(
            (response) => {
              if (response.authResponse?.accessToken) resolve(response.authResponse.accessToken);
              else reject(new Error('Facebook sign-in was closed before it finished.'));
            },
            // 2026-12-03: with a Facebook Login for Business configuration the permissions come from it;
            // `scope` alone works only for people with a role on the Meta app.
            meta_config_id
              ? { config_id: meta_config_id, return_scopes: true, auth_type: 'rerequest' }
              : { scope, return_scopes: true, auth_type: 'rerequest' },
          );
        });
        const found = await whatsappService.metaLoginAccounts(token);
        setPicker(found);
        const first = found.accounts.find((a) => a.numbers.length > 0);
        setChosen(first ? { waba_id: first.waba_id, phone_number_id: first.numbers[0].phone_number_id } : null);
        return;
      }

      const code = await new Promise<string>((resolve, reject) => {
        if (!window.FB) {
          reject(new Error('Facebook SDK did not load.'));
          return;
        }
        window.FB.login(
          (response) => {
            if (response.authResponse?.code) {
              resolve(response.authResponse.code);
            } else {
              reject(new Error('Sign-in with Meta did not complete.'));
            }
          },
          {
            config_id: meta_config_id,
            response_type: 'code',
            override_default_response_type: true,
            extras: { sessionInfoVersion: '3' },
          },
        );
      });

      const { wabaId, phoneNumberId } = await waitForEmbeddedSignupMessage();

      const result = await whatsappService.exchangeMetaOAuthCode({
        code,
        waba_id: wabaId,
        phone_number_id: phoneNumberId,
      });

      setConnectSuccess((result.message || 'WhatsApp channel connected.') + ' Refreshing…');
      // The number, WhatsApp Business Account and token came back from Meta: show the connected state.
      if (onConnected) onConnected();
      else window.setTimeout(() => window.location.reload(), 1500);
    } catch (err) {
      const described = describeApiError(err, 'Could not complete sign-in with Meta.');
      setConnectError(err instanceof Error && !('response' in err) ? err.message : described.message);
    } finally {
      setIsConnecting(false);
    }
  };

  const saveChosenNumber = async () => {
    if (!picker || !chosen || isSavingNumber) return;
    setIsSavingNumber(true);
    setConnectError(null);
    try {
      const result = await whatsappService.metaLoginConnect({ nonce: picker.nonce, ...chosen });
      setPicker(null);
      setConnectSuccess((result.message || 'WhatsApp connected.') + ' Refreshing…');
      if (onConnected) onConnected();
      else window.setTimeout(() => window.location.reload(), 1500);
    } catch (err) {
      setConnectError(describeApiError(err, 'Could not connect this number.').message);
    } finally {
      setIsSavingNumber(false);
    }
  };

  if (!isAdmin) return null;

  if (isLoading) {
    return (
      <div className="mt-6 flex items-center gap-2 text-sm text-slate-500">
        <Loader2 className="h-4 w-4 animate-spin" />
        Loading…
      </div>
    );
  }

  // Owner request (2026-10-19): a client only ever sees "Connect with Facebook", like Connexxa.
  // Their own Meta app is for the Super Admin (or a client that already set one up).
  const expert = isSuperAdmin() || !!appConfig?.own_app;

  return (
    <div className="mt-6 border-t border-slate-200 pt-6">
      <div className="flex items-center gap-2">
        {appConfig?.configured ? <CheckCircle2 className="h-4 w-4 text-emerald-500" /> : <XCircle className="h-4 w-4 text-amber-500" />}
        <span className="text-sm font-medium text-slate-900">Connect with Facebook (recommended)</span>
      </div>
      <p className="mt-1 text-xs text-slate-500">
        {appConfig?.configured
          ? appConfig.mode === 'login'
            ? 'Log in with Facebook, allow access to your WhatsApp Business Account, and choose your number. We save your Phone Number ID, WhatsApp Business Account ID and access token for you.'
            : 'Log in with Facebook, pick your WhatsApp Business Account and phone number, and enter your two-step PIN. We fill in your Phone Number ID, WhatsApp Business Account ID and access token for you.'
          : expert
            ? 'Connecting with Facebook is not set up on this platform yet: set the platform Meta app and its WhatsApp signup configuration ID in Admin → Social settings, or use an own Meta app / the manual details below.'
            : 'Connecting your WhatsApp number is not switched on yet — our team has to finish a one-time setup first. Raise a support request and we will get your number connected.'}
      </p>
      {!appConfig?.configured && !expert && (
        <Link to="/support" className="mt-2 inline-flex text-xs font-semibold text-emerald-700 hover:underline">
          Contact support →
        </Link>
      )}

      {loadError && (
        <DismissibleAlert className="mt-4 flex items-center gap-2 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
          <XCircle className="h-4 w-4 flex-shrink-0" />
          {loadError}
        </DismissibleAlert>
      )}

      <div className="mt-4 flex flex-wrap items-center gap-3">
        <button
          type="button"
          onClick={() => void handleConnectWithFacebook()}
          disabled={!appConfig?.configured || isConnecting}
          title={!appConfig?.configured ? 'Not switched on yet — see the note above' : undefined}
          className="flex items-center gap-2 rounded-lg bg-[#1877F2] px-5 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-[#1465D8] disabled:opacity-60"
        >
          {isConnecting ? <Loader2 className="h-4 w-4 animate-spin" /> : <LogIn className="h-4 w-4" />}
          Connect with Facebook
        </button>
        {expert && (
          <button type="button" onClick={() => setOwnAppOpen((o) => !o)} className="text-xs font-medium text-slate-500 hover:text-slate-700 hover:underline">
            {ownAppOpen || appConfig?.own_app ? 'Hide own Meta app settings' : 'Use your own Meta app (advanced)'}
          </button>
        )}
      </div>

      {picker && (
        <div className="mt-4 rounded-xl border border-emerald-200 bg-emerald-50/40 p-4" data-testid="meta-number-picker">
          <p className="text-sm font-medium text-slate-900">Choose the WhatsApp number to connect</p>
          <div className="mt-3 space-y-3">
            {picker.accounts.map((acc) => (
              <fieldset key={acc.waba_id} className="rounded-lg border border-slate-200 bg-white p-3">
                <legend className="px-1 text-xs font-semibold text-slate-600">{acc.name}</legend>
                {acc.numbers.length === 0 ? (
                  <p className="text-xs text-slate-500">No number on the WhatsApp Cloud API in this account yet — add one in Meta's WhatsApp Manager, then connect again.</p>
                ) : (
                  acc.numbers.map((n) => (
                    <label key={n.phone_number_id} className="flex cursor-pointer items-center gap-2 py-1 text-sm text-slate-800">
                      <input
                        type="radio"
                        name="meta-number"
                        className="h-4 w-4 accent-emerald-600"
                        checked={chosen?.phone_number_id === n.phone_number_id}
                        onChange={() => setChosen({ waba_id: acc.waba_id, phone_number_id: n.phone_number_id })}
                      />
                      <span className="font-medium">{n.display_phone_number}</span>
                      {n.verified_name && <span className="text-slate-500">· {n.verified_name}</span>}
                    </label>
                  ))
                )}
              </fieldset>
            ))}
          </div>
          <div className="mt-3 flex gap-2">
            <button
              type="button"
              onClick={() => void saveChosenNumber()}
              disabled={!chosen || isSavingNumber}
              className="flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700 disabled:opacity-60"
            >
              {isSavingNumber && <Loader2 className="h-4 w-4 animate-spin" />}
              Connect this number
            </button>
            <button type="button" onClick={() => setPicker(null)} disabled={isSavingNumber} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
              Cancel
            </button>
          </div>
        </div>
      )}

      {connectError && (
        <DismissibleAlert className="mt-3 flex items-center gap-2 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
          <XCircle className="h-4 w-4 flex-shrink-0" />
          {connectError}
        </DismissibleAlert>
      )}
      {connectSuccess && (
        <div className="mt-3 flex items-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
          <CheckCircle2 className="h-4 w-4 flex-shrink-0" />
          {connectSuccess}
        </div>
      )}

      {expert && (ownAppOpen || appConfig?.own_app) && (
        <div className="mt-5 rounded-xl border border-slate-200 bg-slate-50 p-4">
          <p className="text-xs text-slate-600">
            Your own Facebook App for WhatsApp Embedded Signup (Meta Developer Console; App Review for WhatsApp permissions may take a few days). When saved, it is used instead of the platform's app.
          </p>
          <form onSubmit={(e) => void handleSaveAppCredentials(e)} noValidate className="mt-4 space-y-4">
            <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
              <div>
                <label htmlFor="meta-app-id" className="text-sm font-medium text-slate-700">
                  App ID <span className="text-red-500">*</span>
                </label>
                <input
                  id="meta-app-id"
                  type="text"
                  value={metaAppId}
                  onChange={(e) => {
                    setMetaAppId(e.target.value);
                    clearFieldError('meta_app_id');
                  }}
                  placeholder="e.g. 987654321098765"
                  aria-invalid={Boolean(fieldErrors.meta_app_id)}
                  className={inputClass}
                />
                {fieldErrors.meta_app_id && <p className="mt-1.5 text-xs text-red-600">{fieldErrors.meta_app_id}</p>}
              </div>

              <div>
                <label htmlFor="meta-app-secret" className="text-sm font-medium text-slate-700">
                  App Secret <span className="text-red-500">*</span>
                </label>
                <input
                  id="meta-app-secret"
                  type="password"
                  value={metaAppSecret}
                  onChange={(e) => {
                    setMetaAppSecret(e.target.value);
                    clearFieldError('meta_app_secret');
                  }}
                  placeholder={appConfig?.own_app ? 'Leave filled in only to replace' : '••••••••'}
                  autoComplete="off"
                  aria-invalid={Boolean(fieldErrors.meta_app_secret)}
                  className={inputClass}
                />
                {fieldErrors.meta_app_secret && (
                  <p className="mt-1.5 text-xs text-red-600">{fieldErrors.meta_app_secret}</p>
                )}
              </div>

              <div>
                <label htmlFor="meta-config-id" className="text-sm font-medium text-slate-700">
                  Embedded Signup Config ID <span className="text-red-500">*</span>
                </label>
                <input
                  id="meta-config-id"
                  type="text"
                  value={metaConfigId}
                  onChange={(e) => {
                    setMetaConfigId(e.target.value);
                    clearFieldError('meta_config_id');
                  }}
                  placeholder="e.g. 123123123123123"
                  aria-invalid={Boolean(fieldErrors.meta_config_id)}
                  className={inputClass}
                />
                {fieldErrors.meta_config_id && (
                  <p className="mt-1.5 text-xs text-red-600">{fieldErrors.meta_config_id}</p>
                )}
              </div>
            </div>

            {saveAppError && (
              <DismissibleAlert className="flex items-center gap-2 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                <XCircle className="h-4 w-4 flex-shrink-0" />
                {saveAppError}
              </DismissibleAlert>
            )}
            {saveAppSuccess && (
              <div className="flex items-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
                <CheckCircle2 className="h-4 w-4 flex-shrink-0" />
                {saveAppSuccess}
              </div>
            )}

            <div className="flex items-center gap-3 pt-1">
              <button
                type="submit"
                disabled={isSavingApp}
                className="flex items-center gap-2 rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60"
              >
                {isSavingApp ? <Loader2 className="h-4 w-4 animate-spin" /> : null}
                {appConfig?.own_app ? 'Update App Credentials' : 'Save App Credentials'}
              </button>

    
            </div>

          </form>
        </div>
      )}
    </div>
  );
}
