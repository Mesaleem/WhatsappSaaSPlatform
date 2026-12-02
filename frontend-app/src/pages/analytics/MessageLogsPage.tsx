import { useCallback, useEffect, useMemo, useState } from 'react';
import { AxiosError } from 'axios';
import { ClipboardList, Eye, RefreshCw, Send, Users } from 'lucide-react';
import messageLogsService from '../../services/messageLogsService';
import type {
  MessageDispatchLog,
  MessageDispatchLogFilters,
  MessageDispatchRecipientType,
  MessageDispatchSource,
  MessageDispatchStatus,
} from '../../types/messageLog';
import type { ApiErrorResponse } from '../../types/auth';
import { PageHeader, PageShell } from '../../components/common/PageShell';
import { ExportMenu } from '../../components/common/ImportExport';
import { TableCard } from '../../components/common/Card';
import { ClearFiltersButton, Pagination, SearchInput, StatusFilterSelect } from '../../components/common/DataTableControls';
import { TableSkeletonRows } from '../../components/common/Skeleton';
import DismissibleAlert from '../../components/common/DismissibleAlert';
import MessageLogDetailModal from '../../components/messageLogs/MessageLogDetailModal';
import ApiKeySetupBanner from '../../components/profile/ApiKeySetupBanner';

/** Same pattern as AuditLogsPage.tsx's extractMessage() — surfaces the backend's real error (e.g. a missing-table 500 before the message_dispatch_logs migration has run) instead of a fixed generic string. */
function extractMessage(err: unknown, fallback: string): string {
  const axiosErr = err as AxiosError<ApiErrorResponse>;
  return axiosErr.response?.data?.message ?? fallback;
}

const STATUS_OPTIONS: { value: MessageDispatchStatus; label: string }[] = [
  { value: 'sent', label: 'Sent' },
  { value: 'failed', label: 'Failed' },
  // Group Messaging Phase 4 — a group dispatch batch sits here between
  // enqueue and ProcessGroupDispatchJob resolving it.
  { value: 'queued', label: 'Queued' },
];

const SOURCE_OPTIONS: { value: MessageDispatchSource; label: string }[] = [
  { value: 'web_ui', label: 'Web (Send Notification)' },
  { value: 'web_template', label: 'Web (Template)' },
  { value: 'api', label: 'Developer API' },
  { value: 'chatbot', label: 'Chatbot' },
  { value: 'journey', label: 'Journey Builder' },
  { value: 'social_inbox', label: 'Social Inbox' },
  { value: 'meta_lead_ads', label: 'Meta Lead Ads' },
];

// Group Messaging Phase 5.
const RECIPIENT_TYPE_OPTIONS: { value: MessageDispatchRecipientType; label: string }[] = [
  { value: 'individual', label: 'Individual' },
  { value: 'group', label: 'Group' },
];

const SOURCE_BADGE: Record<MessageDispatchSource, { label: string; className: string }> = {
  web_ui: { label: 'Web', className: 'bg-emerald-50 text-emerald-800 ring-emerald-600/20' },
  web_template: { label: 'Template', className: 'bg-teal-50 text-teal-800 ring-teal-600/20' },
  api: { label: 'API', className: 'bg-amber-50 text-amber-700 ring-amber-600/20' },
  chatbot: { label: 'Chatbot', className: 'bg-cyan-50 text-cyan-700 ring-cyan-600/20' },
  journey: { label: 'Journey', className: 'bg-fuchsia-50 text-fuchsia-700 ring-fuchsia-600/20' },  social_inbox: { label: 'Social Inbox', className: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' },
  meta_lead_ads: { label: 'Lead Ads', className: 'bg-sky-50 text-sky-700 ring-sky-600/20' },
};

const STATUS_BADGE: Record<MessageDispatchStatus, string> = {
  sent: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
  failed: 'bg-red-50 text-red-700 ring-red-600/20',
  queued: 'bg-amber-50 text-amber-700 ring-amber-600/20',
};

const filterInputClass =
  'rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 shadow-sm outline-none transition focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100';

function formatDateTime(value: string | null): string {
  if (!value) return '—';
  return new Date(value).toLocaleString();
}

/**
 * [New feature, disclosed] Message Logs / Audit Trail — unified dispatch
 * log across every send pathway (Send Alert, Send Template, Chatbot,
 * Journey Builder — web and external-API entry points alike), backed by
 * `message_dispatch_logs` / MessageDispatchLogController. Deliberately
 * separate from the pre-existing "Recent Transactions" grid embedded in
 * AnalyticsPage.tsx (that one reads `payment_alerts` via
 * MessageLogController/`/alerts/logs` and is left untouched — see
 * MessageDispatchLogController's own docblock).
 *
 * The "Media Attachment" column now reflects a real send-time flag --
 * see MessageDispatchLog.has_media's docblock in types/messageLog.ts for
 * the fix and its one remaining known gap (async Group Messaging media
 * dispatches).
 */
export default function MessageLogsPage() {
  const [logs, setLogs] = useState<MessageDispatchLog[]>([]);
  const [scope, setScope] = useState<'account' | 'global'>('account');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [perPage, setPerPage] = useState(15);
  const [search, setSearch] = useState('');
  const [status, setStatus] = useState<MessageDispatchStatus | ''>('');
  const [source, setSource] = useState<MessageDispatchSource | ''>('');
  // Group Messaging Phase 5.
  const [recipientType, setRecipientType] = useState<MessageDispatchRecipientType | ''>('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [viewingId, setViewingId] = useState<number | null>(null);
  // "Resend" action (owner request 2026-10-05).
  const [resendingId, setResendingId] = useState<number | null>(null);
  const [resendNotice, setResendNotice] = useState<{ type: 'success' | 'error'; text: string } | null>(null);

  const filters: MessageDispatchLogFilters = useMemo(
    () => ({ search, status, source, recipient_type: recipientType, from, to }),
    [search, status, source, recipientType, from, to],
  );

  const hasActiveFilters =
    search !== '' || status !== '' || source !== '' || recipientType !== '' || from !== '' || to !== '';
  const clearFilters = () => {
    setSearch('');
    setStatus('');
    setSource('');
    setRecipientType('');
    setFrom('');
    setTo('');
  };

  const load = useCallback(
    async (pageToLoad: number) => {
      setIsLoading(true);
      setError(null);
      try {
        const res = await messageLogsService.list(pageToLoad, perPage, filters);
        setLogs(res.data);
        setScope(res.scope);
        setPage(res.current_page);
        setLastPage(res.last_page);
        setTotal(res.total);
      } catch (err) {
        setError(extractMessage(err, 'Failed to load the message logs.'));
      } finally {
        setIsLoading(false);
      }
    },
    [perPage, filters],
  );

  useEffect(() => {
    void load(1);
  }, [load]);

  const handleResend = async (id: number) => {
    setResendingId(id);
    setResendNotice(null);
    try {
      const res = await messageLogsService.resend(id);
      setResendNotice({ type: 'success', text: res.message || 'Message resent.' });
      void load(page);
    } catch (err) {
      setResendNotice({ type: 'error', text: extractMessage(err, 'Could not resend this message.') });
    } finally {
      setResendingId(null);
    }
  };

  const showClientColumn = scope === 'global';

  return (
    <PageShell maxWidthClassName="max-w-full">
      <PageHeader
        icon={ClipboardList}
        title="Message Logs"
        subtitle="Every outbound WhatsApp send attempt, across Send Notification, Send Template, Chatbot and Journey Builder — web and Developer API alike."
        actions={
          <div className="flex items-center gap-2">
            {/* 2026-12-02 - the list as CSV / Excel, with the filters on screen. */}
            <ExportMenu path="/message-logs/export" params={filters} />
            <button
              onClick={() => void load(page)}
              className="rounded-lg border border-slate-300 bg-white p-2 text-slate-600 hover:bg-slate-50"
              aria-label="Refresh"
              title="Refresh"
            >
              <RefreshCw className="h-4 w-4" />
            </button>
          </div>
        }
      />

      <ApiKeySetupBanner />

      <div className="flex flex-wrap items-center gap-3">
        <SearchInput value={search} onChange={setSearch} placeholder="Search by phone, template, or group name…" />
        <StatusFilterSelect
          value={status}
          onChange={(v) => setStatus(v as MessageDispatchStatus | '')}
          options={STATUS_OPTIONS}
          allLabel="All statuses"
        />
        <StatusFilterSelect
          value={source}
          onChange={(v) => setSource(v as MessageDispatchSource | '')}
          options={SOURCE_OPTIONS}
          allLabel="All sources"
        />
        {/* Group Messaging Phase 5. */}
        <StatusFilterSelect
          value={recipientType}
          onChange={(v) => setRecipientType(v as MessageDispatchRecipientType | '')}
          options={RECIPIENT_TYPE_OPTIONS}
          allLabel="All types"
        />
        <div className="flex items-center gap-2">
          <input
            type="date"
            value={from}
            onChange={(e) => setFrom(e.target.value)}
            className={`${filterInputClass} w-40`}
            aria-label="From date"
          />
          <span className="text-sm text-slate-400">to</span>
          <input
            type="date"
            value={to}
            onChange={(e) => setTo(e.target.value)}
            className={`${filterInputClass} w-40`}
            aria-label="To date"
          />
        </div>
        <ClearFiltersButton active={hasActiveFilters} onClear={clearFilters} />
      </div>

      {error && (
        <DismissibleAlert className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{error}</DismissibleAlert>
      )}

      {resendNotice && (
        <DismissibleAlert
          className={
            resendNotice.type === 'success'
              ? 'rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700'
              : 'rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700'
          }
        >
          {resendNotice.text}
        </DismissibleAlert>
      )}

      <TableCard>
        <table className="w-full min-w-[900px] divide-y divide-slate-200 text-sm">
          <thead className="bg-slate-50">
            <tr className="text-left text-xs font-medium uppercase tracking-wide text-slate-500">
              {showClientColumn && <th className="px-4 py-3">Client</th>}
              <th className="px-4 py-3">Recipient Phone / Group Name</th>
              <th className="px-4 py-3">Source</th>
              <th className="px-4 py-3">Template / Message</th>
              <th className="px-4 py-3">Media Attachment</th>
              <th className="px-4 py-3">Status</th>
              <th className="px-4 py-3">Timestamp</th>
              <th className="px-4 py-3 text-right">Action</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {isLoading ? (
              <TableSkeletonRows columns={showClientColumn ? 8 : 7} />
            ) : logs.length === 0 ? (
              <tr>
                <td colSpan={showClientColumn ? 8 : 7} className="px-4 py-10 text-center text-slate-400">
                  No message dispatch attempts recorded for these filters.
                </td>
              </tr>
            ) : (
              logs.map((log) => (
                <tr key={log.id} className="hover:bg-slate-50">
                  {showClientColumn && (
                    <td className="px-4 py-3 text-slate-600">{log.account?.company_name ?? '—'}</td>
                  )}
                  <td className="px-4 py-3">
                    {log.recipient_type === 'group' ? (
                      <div className="flex items-center gap-1.5">
                        <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-800 ring-1 ring-inset ring-emerald-600/20">
                          <Users className="h-3 w-3" />
                          Group
                        </span>
                        <span className="truncate text-xs font-semibold text-slate-800">
                          {log.group_name ?? '—'} ({log.recipient_count})
                        </span>
                      </div>
                    ) : (
                      <span className="font-mono text-xs text-slate-700">{log.recipient_phone}</span>
                    )}
                  </td>
                  <td className="px-4 py-3">
                    <span
                      className={`inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset ${SOURCE_BADGE[log.source].className}`}
                    >
                      {SOURCE_BADGE[log.source].label}
                    </span>
                  </td>
                  <td className="px-4 py-3 max-w-xs">
                    {log.template_name && (
                      <div className="truncate text-xs font-semibold text-slate-800">{log.template_name}</div>
                    )}
                    <div className="truncate text-xs text-slate-500">{log.message_preview ?? '—'}</div>
                  </td>
                  <td className="px-4 py-3 text-slate-600">{log.has_media ? 'Yes' : 'No'}</td>
                  <td className="px-4 py-3">
                    <span
                      className={`inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium capitalize ring-1 ring-inset ${STATUS_BADGE[log.status]}`}
                      title={log.status === 'failed' ? (log.error_reason ?? undefined) : undefined}
                    >
                      {log.status}
                    </span>
                  </td>
                  <td className="px-4 py-3 text-slate-600">{formatDateTime(log.created_at)}</td>
                  <td className="px-4 py-3 text-right">
                    <div className="flex items-center justify-end gap-2">
                      <button
                        type="button"
                        onClick={() => setViewingId(log.id)}
                        aria-label={`View message ${log.id}`}
                        className="inline-flex items-center gap-1 rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                      >
                        <Eye className="h-3.5 w-3.5" />
                        View
                      </button>
                      {/* "Resend" action (owner request 2026-10-05): only for a failed, non-group-aggregate row — mirrors resend()'s own backend guard. */}
                      {log.status === 'failed' && log.recipient_type !== 'group' && (
                        <button
                          type="button"
                          onClick={() => void handleResend(log.id)}
                          disabled={resendingId === log.id}
                          aria-label={`Resend message ${log.id}`}
                          className="inline-flex items-center gap-1 rounded-lg border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-800 hover:bg-emerald-100 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                          <Send className="h-3.5 w-3.5" />
                          {resendingId === log.id ? 'Resending…' : 'Resend'}
                        </button>
                      )}
                    </div>
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
        <Pagination
          page={page}
          lastPage={lastPage}
          total={total}
          perPage={perPage}
          onPageChange={(p) => void load(p)}
          onPerPageChange={(pp) => setPerPage(pp)}
        />
      </TableCard>
      {viewingId !== null && <MessageLogDetailModal logId={viewingId} onClose={() => setViewingId(null)} />}
    </PageShell>
  );
}
