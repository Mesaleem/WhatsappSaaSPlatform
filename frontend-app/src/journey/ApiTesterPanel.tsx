import { useState } from 'react';
import { Copy, Loader2, Plus, Send, Trash2 } from 'lucide-react';
import axiosInstance from '../core/api/axiosInstance';
import { extractErrorMessage } from '../utils/apiError';

/**
 * Live API tester (owner request 2026-10-18, like Connexxa's "Manage All APIs"): build a request,
 * press Send, see the real response — status, time, size, body (pretty / raw) and headers. Runs from
 * the server (POST /api/whatsapp/api-connections/test), public addresses only. Nothing is saved.
 */

type Pair = { key: string; value: string; on: boolean };
type Auth = { type: 'none' | 'bearer' | 'basic' | 'api_key'; token?: string; username?: string; password?: string; key_name?: string; key_value?: string; in?: 'header' | 'query' };

interface TestResult {
  status: number;
  ok: boolean;
  time_ms: number;
  size_bytes: number;
  content_type: string;
  headers: Record<string, string>;
  body: string;
  truncated: boolean;
  json: unknown;
}

const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'] as const;

export interface ApiTesterSeed {
  url?: string;
  headers?: { key: string; value?: string | null }[];
  query?: { key: string; value?: string | null }[];
}

const toPairs = (list?: { key: string; value?: string | null }[]): Pair[] =>
  list && list.length > 0 ? list.map((p) => ({ key: p.key, value: p.value ?? '', on: true })) : [{ key: '', value: '', on: true }];

export default function ApiTesterPanel({ seed }: { seed?: ApiTesterSeed }) {
  const [method, setMethod] = useState<(typeof METHODS)[number]>('GET');
  const [url, setUrl] = useState(seed?.url ?? '');
  const [tab, setTab] = useState<'params' | 'headers' | 'auth' | 'body'>('params');
  const [params, setParams] = useState<Pair[]>(toPairs(seed?.query));
  const [headers, setHeaders] = useState<Pair[]>(toPairs(seed?.headers));
  const [auth, setAuth] = useState<Auth>({ type: 'none', in: 'header' });
  const [body, setBody] = useState('');
  const [bodyType, setBodyType] = useState<'json' | 'text' | 'form'>('json');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [result, setResult] = useState<TestResult | null>(null);
  const [view, setView] = useState<'body' | 'headers'>('body');
  const [pretty, setPretty] = useState(true);

  const send = async () => {
    setBusy(true);
    setError(null);
    setResult(null);
    try {
      const { data } = await axiosInstance.post<{ data: TestResult }>('/whatsapp/api-connections/test', {
        method,
        url: url.trim(),
        query: params.filter((p) => p.on && p.key.trim()).map(({ key, value }) => ({ key: key.trim(), value })),
        headers: headers.filter((p) => p.on && p.key.trim()).map(({ key, value }) => ({ key: key.trim(), value })),
        auth,
        ...(body.trim() && !['GET', 'HEAD'].includes(method) ? { body, body_type: bodyType } : {}),
      });
      setResult(data.data);
      setView('body');
    } catch (e) {
      setError(extractErrorMessage(e, 'The request could not be sent.'));
    } finally {
      setBusy(false);
    }
  };

  const shownBody = result ? (pretty && result.json !== null ? JSON.stringify(result.json, null, 2) : result.body) : '';
  const input = 'w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100';
  const tabBtn = (on: boolean) => `flex-1 rounded-lg px-3 py-1.5 text-xs font-semibold ${on ? 'bg-white text-emerald-700 shadow-sm' : 'text-slate-600 hover:text-slate-900'}`;

  return (
    <div className="space-y-4">
      <div className="flex gap-2">
        <select value={method} onChange={(e) => setMethod(e.target.value as (typeof METHODS)[number])} aria-label="Method" className="rounded-lg border border-slate-300 bg-white px-2 py-2 text-sm font-semibold text-slate-800">
          {METHODS.map((m) => <option key={m}>{m}</option>)}
        </select>
        <input value={url} onChange={(e) => setUrl(e.target.value)} placeholder="https://api.example.com/orders" aria-label="Request URL" className={`${input} flex-1 font-mono`} />
        <button type="button" onClick={() => void send()} disabled={busy || !url.trim()} className="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-50">
          {busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <Send className="h-4 w-4" />} Send
        </button>
      </div>

      <div className="flex rounded-xl bg-slate-100 p-1" role="tablist">
        {(['params', 'headers', 'auth', 'body'] as const).map((t) => (
          <button key={t} type="button" role="tab" aria-selected={tab === t} onClick={() => setTab(t)} className={tabBtn(tab === t)}>
            {t === 'params' ? 'Params' : t === 'headers' ? 'Headers' : t === 'auth' ? 'Auth' : 'Body'}
          </button>
        ))}
      </div>

      {(tab === 'params' || tab === 'headers') && (
        <PairRows pairs={tab === 'params' ? params : headers} onChange={tab === 'params' ? setParams : setHeaders} input={input} />
      )}

      {tab === 'auth' && (
        <div className="space-y-2">
          <div className="flex flex-wrap gap-1.5">
            {(['none', 'bearer', 'basic', 'api_key'] as const).map((t) => (
              <button key={t} type="button" onClick={() => setAuth({ ...auth, type: t })} className={`rounded-lg border px-3 py-1.5 text-xs font-semibold ${auth.type === t ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-200 text-slate-700'}`}>
                {t === 'none' ? 'None' : t === 'bearer' ? 'Bearer Token' : t === 'basic' ? 'Basic' : 'API Key'}
              </button>
            ))}
          </div>
          {auth.type === 'bearer' && <input value={auth.token ?? ''} onChange={(e) => setAuth({ ...auth, token: e.target.value })} placeholder="Token" aria-label="Bearer token" className={input} />}
          {auth.type === 'basic' && (
            <div className="grid gap-2 sm:grid-cols-2">
              <input value={auth.username ?? ''} onChange={(e) => setAuth({ ...auth, username: e.target.value })} placeholder="Username" aria-label="Username" className={input} />
              <input type="password" value={auth.password ?? ''} onChange={(e) => setAuth({ ...auth, password: e.target.value })} placeholder="Password" aria-label="Password" className={input} />
            </div>
          )}
          {auth.type === 'api_key' && (
            <div className="grid gap-2 sm:grid-cols-[1fr_1fr_auto]">
              <input value={auth.key_name ?? ''} onChange={(e) => setAuth({ ...auth, key_name: e.target.value })} placeholder="Key name, e.g. x-api-key" aria-label="Key name" className={input} />
              <input value={auth.key_value ?? ''} onChange={(e) => setAuth({ ...auth, key_value: e.target.value })} placeholder="Value" aria-label="Key value" className={input} />
              <select value={auth.in ?? 'header'} onChange={(e) => setAuth({ ...auth, in: e.target.value as 'header' | 'query' })} aria-label="Add to" className="rounded-lg border border-slate-300 bg-white px-2 text-sm">
                <option value="header">Header</option>
                <option value="query">Query</option>
              </select>
            </div>
          )}
          {auth.type === 'none' && <p className="text-xs text-slate-500">No authentication.</p>}
        </div>
      )}

      {tab === 'body' && (
        <div className="space-y-2">
          <div className="flex gap-1.5">
            {(['json', 'text', 'form'] as const).map((t) => (
              <button key={t} type="button" onClick={() => setBodyType(t)} className={`rounded-lg border px-2.5 py-1 text-xs font-semibold ${bodyType === t ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-200 text-slate-700'}`}>
                {t === 'json' ? 'JSON' : t === 'text' ? 'Text' : 'Form'}
              </button>
            ))}
          </div>
          <textarea value={body} onChange={(e) => setBody(e.target.value)} rows={6} spellCheck={false} aria-label="Request body" placeholder={bodyType === 'json' ? '{\n  "phone": "{{phone}}"\n}' : bodyType === 'form' ? 'name=Asha&city=Pune' : 'Plain text'} className={`${input} resize-y font-mono text-xs`} />
          {['GET', 'HEAD'].includes(method) && <p className="text-xs text-amber-700">{method} requests are sent without a body.</p>}
        </div>
      )}

      {error && <p className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{error}</p>}

      <section className="rounded-xl border border-slate-200" aria-label="Response">
        {result ? (
          <>
            <div className="flex flex-wrap items-center gap-3 border-b border-slate-100 px-3 py-2 text-xs">
              <span className={`font-semibold ${result.ok ? 'text-emerald-700' : 'text-red-600'}`}>Status: {result.status}</span>
              <span className="text-slate-600">Time: {result.time_ms} ms</span>
              <span className="text-slate-600">Size: {result.size_bytes.toLocaleString('en-IN')} bytes</span>
              <span className="ml-auto flex gap-1">
                <button type="button" onClick={() => setView('body')} className={`rounded px-2 py-0.5 ${view === 'body' ? 'bg-slate-900 text-white' : 'text-slate-600'}`}>Body</button>
                <button type="button" onClick={() => setView('headers')} className={`rounded px-2 py-0.5 ${view === 'headers' ? 'bg-slate-900 text-white' : 'text-slate-600'}`}>Headers</button>
              </span>
            </div>
            {view === 'body' ? (
              <div>
                <div className="flex items-center gap-2 px-3 pt-2 text-xs">
                  {result.json !== null && (
                    <>
                      <button type="button" onClick={() => setPretty(true)} className={pretty ? 'font-semibold text-emerald-700' : 'text-slate-500'}>Pretty</button>
                      <button type="button" onClick={() => setPretty(false)} className={!pretty ? 'font-semibold text-emerald-700' : 'text-slate-500'}>Raw</button>
                    </>
                  )}
                  <button type="button" onClick={() => void navigator.clipboard?.writeText(shownBody)} className="ml-auto inline-flex items-center gap-1 text-slate-500 hover:text-slate-800"><Copy className="h-3 w-3" /> Copy</button>
                </div>
                <pre className="m-3 max-h-72 overflow-auto rounded-lg bg-slate-950 p-3 font-mono text-xs leading-relaxed text-emerald-100" data-testid="api-response-body">{shownBody || '(empty)'}</pre>
                {result.truncated && <p className="px-3 pb-2 text-xs text-slate-500">Only the first 200 KB is shown.</p>}
              </div>
            ) : (
              <dl className="max-h-72 overflow-auto px-3 py-2 text-xs">
                {Object.entries(result.headers).map(([k, v]) => (
                  <div key={k} className="flex gap-2 border-b border-slate-50 py-1"><dt className="w-48 flex-shrink-0 font-semibold text-slate-700">{k}</dt><dd className="break-all text-slate-600">{v}</dd></div>
                ))}
              </dl>
            )}
          </>
        ) : (
          <div className="px-3 py-10 text-center text-sm text-slate-500">
            <p className="font-medium text-slate-700">No response</p>
            <p>Send a request to see the response.</p>
          </div>
        )}
      </section>
    </div>
  );
}

function PairRows({ pairs, onChange, input }: { pairs: Pair[]; onChange: (p: Pair[]) => void; input: string }) {
  return (
    <div className="space-y-1.5">
      {pairs.map((p, i) => (
        <div key={i} className="flex items-center gap-1.5">
          <input type="checkbox" checked={p.on} onChange={(e) => onChange(pairs.map((x, j) => (j === i ? { ...x, on: e.target.checked } : x)))} aria-label="Send this row" className="h-4 w-4 accent-emerald-600" />
          <input value={p.key} onChange={(e) => onChange(pairs.map((x, j) => (j === i ? { ...x, key: e.target.value } : x)))} placeholder="Key" aria-label="Key" className={input} />
          <input value={p.value} onChange={(e) => onChange(pairs.map((x, j) => (j === i ? { ...x, value: e.target.value } : x)))} placeholder="Value" aria-label="Value" className={input} />
          <button type="button" onClick={() => onChange(pairs.length > 1 ? pairs.filter((_, j) => j !== i) : [{ key: '', value: '', on: true }])} aria-label="Remove row" className="rounded p-1 text-slate-400 hover:text-red-600"><Trash2 className="h-4 w-4" /></button>
        </div>
      ))}
      <button type="button" onClick={() => onChange([...pairs, { key: '', value: '', on: true }])} className="inline-flex items-center gap-1 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white"><Plus className="h-3.5 w-3.5" /> Add</button>
    </div>
  );
}
