import { useState, type FormEvent } from 'react';
import { Download, Loader2, XCircle } from 'lucide-react';
import educationService from '../../services/educationService';
import { describeApiError } from '../../utils/apiError';
import type { StudentImportResult } from '../../types/education';

const COLUMNS: Array<[string, string]> = [
  ['student_name *', 'Student’s full name'],
  ['student_phone *', 'Student’s WhatsApp number (10 digits, or with country code)'],
  ['admission_number', 'Optional — a row whose number already exists is skipped'],
  ['batch', 'Class / batch name — created if it does not exist yet'],
  ['parent_name', 'Parent / guardian name'],
  ['parent_phone *', 'Parent’s WhatsApp number — alerts go here'],
  ['relationship', 'parent or guardian (default parent)'],
  ['admission_date', 'YYYY-MM-DD (optional)'],
];

function save(blob: Blob, name: string) {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = name;
  a.click();
  URL.revokeObjectURL(url);
}

/**
 * Import students from Excel (.xlsx) or CSV (2026-10-19): download the sample, fill it, upload. Each row is
 * saved on its own — bad rows come back with their line number and the rest still import.
 */
export default function StudentImportModal({ onDone, onCancel }: { onDone: (message: string) => void; onCancel: () => void }) {
  const [file, setFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [result, setResult] = useState<StudentImportResult | null>(null);

  const download = (format: 'xlsx' | 'csv') => {
    educationService
      .importTemplate(format)
      .then((blob) => save(blob, `students-import-sample.${format}`))
      .catch((err: unknown) => setError(describeApiError(err, 'Could not download the sample file.').message));
  };

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (!file || busy) return;
    setBusy(true);
    setError(null);
    setResult(null);
    educationService
      .importStudents(file)
      .then((res) => {
        setResult(res);
        if (res.failed === 0) onDone(res.message);
      })
      .catch((err: unknown) => {
        // A file where every row failed comes back 422 with the same per-row body.
        const data = (err as { response?: { data?: Partial<StudentImportResult> } })?.response?.data;
        if (data && Array.isArray(data.errors)) {
          setResult(data as StudentImportResult);
        } else {
          setError(describeApiError(err, 'The file could not be imported.').message);
        }
      })
      .finally(() => setBusy(false));
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
      <form onSubmit={submit} className="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-xl bg-white p-6 shadow-xl" data-testid="student-import">
        <div className="flex items-center justify-between">
          <h3 className="text-base font-semibold text-slate-900">Import students from Excel</h3>
          <button type="button" onClick={onCancel} disabled={busy} className="text-slate-400 hover:text-slate-600" aria-label="Close">
            <XCircle className="h-5 w-5" />
          </button>
        </div>

        <p className="mt-2 text-sm text-slate-600">
          Download the sample, put your students in it (one row per student, up to 1,000), and upload it. Students are linked to CRM
          contacts and their batch, and the parent gets the WhatsApp alerts.
        </p>
        <div className="mt-3 flex flex-wrap gap-2">
          <button type="button" onClick={() => download('xlsx')} className="flex items-center gap-2 rounded-lg border border-emerald-600 px-3 py-2 text-sm font-medium text-emerald-700 hover:bg-emerald-50">
            <Download className="h-4 w-4" /> Sample Excel (.xlsx)
          </button>
          <button type="button" onClick={() => download('csv')} className="flex items-center gap-2 rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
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
            {COLUMNS.map(([col, hint]) => (
              <tr key={col}>
                <td className="py-1 pr-3 font-mono text-slate-800">{col}</td>
                <td className="py-1 text-slate-600">{hint}</td>
              </tr>
            ))}
          </tbody>
        </table>

        <label className="mt-4 block text-xs font-medium text-slate-600">
          Your file (.xlsx or .csv, up to 2 MB) <span className="text-red-500">*</span>
          <input
            type="file"
            accept=".xlsx,.csv"
            aria-label="Student file"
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
                  <li key={r.line}>
                    <span className="font-semibold">Line {r.line}:</span> {r.message}
                  </li>
                ))}
              </ul>
            )}
          </div>
        )}

        <div className="mt-5 flex justify-end gap-2">
          <button type="button" onClick={result && result.created > 0 ? () => onDone(result.message) : onCancel} disabled={busy} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60">
            {result && result.created > 0 ? 'Done' : 'Cancel'}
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
