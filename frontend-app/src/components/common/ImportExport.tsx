import { useEffect, useRef, useState, type FormEvent } from 'react';
import { ChevronDown, Download, FileSpreadsheet, Loader2, Upload, XCircle } from 'lucide-react';
import axiosInstance from '../../core/api/axiosInstance';
import { describeApiError } from '../../utils/apiError';

/**
 * 2026-12-02 (owner request) - one Import / Export look for every list page.
 *
 *   <ExportMenu path="/crm/leads/export" params={filters} />           CSV or Excel of what the list shows
 *   <ImportModal templatePath=".../import-template" importPath=".../import" columns={[...]} />
 *
 * Downloads go through the API client, so the Super Admin's selected client (account_id) and the auth
 * header ride along exactly as they do for the list itself.
 */

export type ImportResult = {
  message: string;
  created: number;
  updated?: number;
  /** Rows already there (e.g. a phone already in the CRM): never duplicated, counted in the message. */
  skipped?: number;
  failed: number;
  errors: Array<{ line: number; message: string }>;
};

function filenameFrom(header: unknown, fallback: string): string {
  if (typeof header !== 'string') return fallback;
  const match = /filename="?([^"]+)"?/.exec(header);
  return match?.[1] ?? fallback;
}

function saveBlob(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  document.body.removeChild(a);
  URL.revokeObjectURL(url);
}

async function blobErrorMessage(err: unknown, fallback: string): Promise<string> {
  const data = (err as { response?: { data?: unknown } })?.response?.data;
  if (data instanceof Blob) {
    try {
      const parsed = JSON.parse(await data.text()) as { message?: string };
      if (parsed.message) return parsed.message;
    } catch {
      // not JSON
    }
  }
  return describeApiError(err, fallback).message;
}

/** GET a file from the API and save it. Throws a readable message. */
export async function downloadFromApi(path: string, params: object = {}, fallbackName = 'export.csv'): Promise<void> {
  try {
    const clean = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== null && v !== undefined));
    const res = await axiosInstance.get<Blob>(path, { params: clean, responseType: 'blob' });
    saveBlob(res.data, filenameFrom(res.headers?.['content-disposition'], fallbackName));
  } catch (err) {
    throw new Error(await blobErrorMessage(err, 'The file could not be downloaded.'));
  }
}

const btn = 'inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60';

/** "Export ▾" → CSV / Excel. `params` are the list's current filters, so the file matches the screen. */
export function ExportMenu({ path, params = {}, label = 'Export', onError, disabled }: {
  path: string;
  params?: object;
  label?: string;
  onError?: (message: string) => void;
  disabled?: boolean;
}) {
  const [open, setOpen] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const ref = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!open) return;
    const close = (e: MouseEvent) => {
      if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false);
    };
    document.addEventListener('mousedown', close);
    return () => document.removeEventListener('mousedown', close);
  }, [open]);

  const run = (format: 'csv' | 'xlsx') => {
    setOpen(false);
    setBusy(true);
    setError(null);
    downloadFromApi(path, { ...params, format }, `export.${format}`)
      .catch((err: Error) => (onError ? onError(err.message) : setError(err.message)))
      .finally(() => setBusy(false));
  };

  return (
    <div className="relative inline-block" ref={ref}>
      <button type="button" className={btn} onClick={() => setOpen((o) => !o)} disabled={disabled || busy} aria-haspopup="menu" aria-expanded={open}>
        {busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <Download className="h-4 w-4" />}
        {label}
        <ChevronDown className="h-3.5 w-3.5" />
      </button>
      {open && (
        <div role="menu" className="absolute right-0 z-30 mt-1 w-44 overflow-hidden rounded-lg border border-slate-200 bg-white py-1 shadow-lg">
          <button type="button" role="menuitem" onClick={() => run('csv')} className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50">
            <Download className="h-4 w-4" /> CSV (.csv)
          </button>
          <button type="button" role="menuitem" onClick={() => run('xlsx')} className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50">
            <FileSpreadsheet className="h-4 w-4" /> Excel (.xlsx)
          </button>
        </div>
      )}
      {error && !onError && <p className="absolute right-0 mt-1 w-64 text-right text-xs text-red-600" role="alert">{error}</p>}
    </div>
  );
}

/** The "Import" button that opens an ImportModal. */
export function ImportButton({ onClick, label = 'Import', disabled }: { onClick: () => void; label?: string; disabled?: boolean }) {
  return (
    <button type="button" className={btn} onClick={onClick} disabled={disabled}>
      <Upload className="h-4 w-4" /> {label}
    </button>
  );
}

/**
 * Download the sample, fill it, upload it. Each row is saved on its own on the server: bad rows come back
 * with their line number and the rest still import. `columns`: [header, hint, required?].
 */
export function ImportModal({ title, intro, columns, templatePath, templateName, importPath, extraFields, maxRowsLabel = '1,000', onDone, onCancel }: {
  title: string;
  intro: string;
  columns: Array<[string, string, boolean?]>;
  templatePath: string;
  templateName: string;
  importPath: string;
  extraFields?: Record<string, string>;
  maxRowsLabel?: string;
  onDone: (message: string) => void;
  onCancel: () => void;
}) {
  const [file, setFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [result, setResult] = useState<ImportResult | null>(null);

  const sample = (format: 'xlsx' | 'csv') => {
    setError(null);
    downloadFromApi(templatePath, format === 'csv' ? { format } : {}, `${templateName}.${format}`).catch((err: Error) => setError(err.message));
  };

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (!file || busy) return;
    setBusy(true);
    setError(null);
    setResult(null);
    const body = new FormData();
    body.append('file', file);
    Object.entries(extraFields ?? {}).forEach(([k, v]) => body.append(k, v));
    axiosInstance
      .post<ImportResult>(importPath, body)
      .then((res) => {
        setResult(res.data);
        if (res.data.failed === 0) onDone(res.data.message);
      })
      .catch((err: unknown) => {
        const data = (err as { response?: { data?: Partial<ImportResult> } })?.response?.data;
        if (data && Array.isArray(data.errors) && typeof data.message === 'string') setResult(data as ImportResult);
        else setError(describeApiError(err, 'The file could not be imported.').message);
      })
      .finally(() => setBusy(false));
  };

  const saved = result ? result.created + (result.updated ?? 0) : 0;

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
      <form onSubmit={submit} className="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-xl bg-white p-6 shadow-xl" data-testid="import-modal">
        <div className="flex items-center justify-between">
          <h3 className="text-base font-semibold text-slate-900">{title}</h3>
          <button type="button" onClick={onCancel} disabled={busy} className="text-slate-400 hover:text-slate-600" aria-label="Close">
            <XCircle className="h-5 w-5" />
          </button>
        </div>
        <p className="mt-2 text-sm text-slate-600">{intro} Up to {maxRowsLabel} rows per file.</p>
        <div className="mt-3 flex flex-wrap gap-2">
          <button type="button" onClick={() => sample('xlsx')} className="flex items-center gap-2 rounded-lg border border-emerald-600 px-3 py-2 text-sm font-medium text-emerald-700 hover:bg-emerald-50">
            <Download className="h-4 w-4" /> Sample Excel (.xlsx)
          </button>
          <button type="button" onClick={() => sample('csv')} className="flex items-center gap-2 rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
            <Download className="h-4 w-4" /> Sample CSV
          </button>
        </div>

        <table className="mt-4 w-full text-left text-xs">
          <thead>
            <tr className="text-slate-500">
              <th className="py-1 pr-3 font-medium">Column</th>
              <th className="py-1 font-medium">What to put</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {columns.map(([col, hint, required]) => (
              <tr key={col}>
                <td className="py-1 pr-3 font-mono text-slate-800">
                  {col}
                  {required && <span className="text-red-500"> *</span>}
                </td>
                <td className="py-1 text-slate-600">{hint}</td>
              </tr>
            ))}
          </tbody>
        </table>
        <p className="mt-1 text-[11px] text-slate-500"><span className="text-red-500">*</span> required</p>

        <label className="mt-4 block text-xs font-medium text-slate-600">
          Your file (.xlsx or .csv, up to 2 MB) <span className="text-red-500">*</span>
          <input
            type="file"
            accept=".xlsx,.csv"
            aria-label="Import file"
            onChange={(e) => { setFile(e.target.files?.[0] ?? null); setResult(null); }}
            className="mt-1 block w-full text-sm text-slate-700 file:mr-3 file:rounded-lg file:border-0 file:bg-emerald-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-emerald-700"
          />
        </label>

        {error && <p className="mt-3 text-sm text-red-600" role="alert">{error}</p>}
        {result && (
          <div className="mt-3 rounded-lg border border-slate-200 p-3 text-sm" data-testid="import-result">
            <p className={result.failed ? 'text-amber-700' : 'text-emerald-700'}>{result.message}</p>
            {result.errors.length > 0 && (
              <ul className="mt-2 max-h-48 space-y-1 overflow-y-auto text-xs text-slate-700">
                {result.errors.map((r) => (
                  <li key={`${r.line}-${r.message}`}>
                    <span className="font-semibold">Line {r.line}:</span> {r.message}
                  </li>
                ))}
              </ul>
            )}
          </div>
        )}

        <div className="mt-5 flex justify-end gap-2">
          <button type="button" onClick={result && saved > 0 ? () => onDone(result.message) : onCancel} disabled={busy} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60">
            {result && saved > 0 ? 'Done' : 'Cancel'}
          </button>
          <button type="submit" disabled={busy || !file} className="flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700 disabled:opacity-60">
            {busy && <Loader2 className="h-4 w-4 animate-spin" />}
            Import
          </button>
        </div>
      </form>
    </div>
  );
}
