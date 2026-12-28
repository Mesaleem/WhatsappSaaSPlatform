import { useCallback, useEffect, useRef, useState } from 'react';
import { AlertCircle, Camera, CheckCircle2, Loader2, MessageSquare, Settings2, X, XCircle } from 'lucide-react';
import { useAuth } from '../../core/context/AuthContext';
import { useTenant } from '../../core/context/TenantContext';
import { SelectClientNotice } from '../../components/common/ActionGate';
import { useClientGate } from '../../components/common/actionGateHooks';
import leadsService from '../../services/leadsService';
import LeadFollowUp, { FollowUpHistory, useCanFollowUp, type FollowUpDraft } from './LeadFollowUp';
import { Link } from 'react-router-dom';
import { TableCard } from '../../components/common/Card';
import { ClearFiltersButton, Pagination, SearchInput } from '../../components/common/DataTableControls';
import { extractErrorMessage } from '../../utils/apiError';
import { indigo } from '../../theme/signalIndigo';
import type { Lead, LeadDetail, LeadPlatform } from '../../types/leads';
import DismissibleAlert from '../../components/common/DismissibleAlert';
import { ExportMenu } from '../../components/common/ImportExport';

const PLATFORM_ICON: Record<LeadPlatform, typeof MessageSquare> = {
  facebook: MessageSquare,
  instagram: Camera,
};

function formatDate(value: string | null): string {
  if (!value) return '—';
  return new Date(value).toLocaleString();
}

/** Delivery status badge for one of the two independent WhatsApp sends Phase 2's Instant Lead Bridge makes. */
function DeliveryStatus({ sentAt, error }: { sentAt: string | null; error: string | null }) {
  if (sentAt) {
    return (
      <span className="inline-flex items-center gap-1 text-xs font-medium text-emerald-600" title={formatDate(sentAt)}>
        <CheckCircle2 className="h-3.5 w-3.5" />
        Sent
      </span>
    );
  }
  if (error) {
    return (
      <span className="inline-flex items-center gap-1 text-xs font-medium text-red-600" title={error}>
        <XCircle className="h-3.5 w-3.5" />
        Failed
      </span>
    );
  }
  return <span className="text-xs text-slate-400">Pending</span>;
}

function LeadDetailModal({ leadId, onClose, changed }: { leadId: number; onClose: () => void; changed: () => void }) {
  const { hasPermission, isSuperAdmin } = useAuth();
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState('');
  const retry = async (target: 'owner' | 'welcome') => {
    if (busy || !window.confirm(target === 'owner' ? 'Retry the alert to the current client WhatsApp number? Check WhatsApp first to avoid duplicate messages.' :
      'Retry the welcome message to this customer? Confirm they agreed to WhatsApp contact and did not already receive it.')) return;
    setBusy(true); setNotice('');
    try {
      const fresh = await leadsService.retry(leadId, target);
      setLead(fresh);
      setNotice((target === 'owner' ? fresh.tenant_notified_at : fresh.lead_welcomed_at) ? 'Message sent.' : 'Send failed. Review the reason below.');
    } catch (e) { setNotice(extractErrorMessage(e, 'Send unconfirmed. Reopen the lead and verify WhatsApp.')); }
    finally { setBusy(false); changed(); }
  };
  const [lead, setLead] = useState<LeadDetail | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    setIsLoading(true);
    setError(null);
    leadsService
      .get(leadId)
      .then((data) => {
        if (!cancelled) setLead(data);
      })
      .catch((err: unknown) => {
        if (!cancelled) setError(extractErrorMessage(err, 'Failed to load this lead.'));
      })
      .finally(() => {
        if (!cancelled) setIsLoading(false);
      });
    return () => {
      cancelled = true;
    };
  }, [leadId]);

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
      <div className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl">
        <div className="flex items-center justify-between">
          <h2 className="font-display text-base font-bold" style={{ color: indigo.ink }}>
            Lead Details
          </h2>
          <button onClick={onClose} className="rounded-md p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600" aria-label="Close">
            <X className="h-5 w-5" />
          </button>
        </div>

        <div className="mt-4">
          {isLoading ? (
            <div className="flex items-center justify-center py-10">
              <Loader2 className="h-5 w-5 animate-spin" style={{ color: indigo.muted }} />
            </div>
          ) : error ? (
            <DismissibleAlert className="flex items-start gap-2 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
              <AlertCircle className="mt-0.5 h-4 w-4 flex-shrink-0" />
              {error}
            </DismissibleAlert>
          ) : lead ? (
            <div className="space-y-3 text-sm">
              <div>
                <span className="font-medium text-slate-700">Name: </span>
                {lead.lead_name ?? '—'}
              </div>
              <div>
                <span className="font-medium text-slate-700">Phone: </span>
                {lead.lead_phone ?? '—'}
              </div>
              <div>
                <span className="font-medium text-slate-700">Email: </span>
                {lead.lead_email ?? '—'}
              </div>
              <div className="break-words">
                <span className="font-medium text-slate-700">Ad name at launch: </span>
                {lead.ad_name ?? 'Unavailable'}
              </div>
              {lead.campaign_name && <div className="break-words">
                <span className="font-medium text-slate-700">Campaign: </span>
                {lead.campaign_name}
              </div>}
              <div>
                <span className="font-medium text-slate-700">Form ID: </span>
                {lead.form_id ?? '—'}
              </div>
              <div>
                <span className="font-medium text-slate-700">Ad ID: </span>
                {lead.ad_id ?? '—'}
              </div>
              {notice && <p role="status">{notice}</p>}
              {([['owner', 'Owner alert', lead.tenant_notify_error, lead.tenant_notified_at],
                ['welcome', 'Customer welcome', lead.lead_welcome_error, lead.lead_welcomed_at]] as const).map(([target, label, problem, sent]) =>
                problem && !sent ? <div key={target} className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs">
                  <strong>{label}</strong><p className="my-1 break-words">{problem}</p>
                  {!problem.startsWith('Send unconfirmed') && (isSuperAdmin() || hasPermission?.('send-messages')) &&
                    <button type="button" disabled={busy} className="font-semibold text-emerald-800 underline" onClick={() => retry(target)}>Retry {label.toLowerCase()}</button>}
                </div> : null)}
              {lead.raw_field_data && Object.keys(lead.raw_field_data).length > 0 && (
                <div>
                  <p className="mb-1 font-medium text-slate-700">Full form submission</p>
                  <pre className="max-h-48 overflow-auto rounded-lg bg-slate-50 p-3 text-xs text-slate-700">
                    {JSON.stringify(lead.raw_field_data, null, 2)}
                  </pre>
                </div>
              )}
            </div>
          ) : null}
        </div>
      </div>
    </div>
  );
}

export default function LeadsPage() {
  const { selectedAccountId } = useTenant();
  return <TenantLeads key={selectedAccountId ?? 'own'} />;
}

function TenantLeads() {
  const requestNumber = useRef(0);
  const { user, isSuperAdmin, hasPermission } = useAuth();
  const [campaign, setCampaign] = useState('');
  const [choices, setChoices] = useState<{ id: number; name: string; meta_ad_id: string }[]>([]);
  const { selectedAccountId } = useTenant();
  const superAdmin = isSuperAdmin();
  // Owner request (2026-09-30): with its own Platform account a Super Admin needs no client here.
  const noTenantSelected = superAdmin && selectedAccountId === null && !user?.platform_crm_account;
  const canManageLeads = superAdmin || (hasPermission?.('manage-crm') && hasPermission('view-all-crm')
    && (!user?.capabilities || user.capabilities.crm));
  const { openPicker, picker } = useClientGate({ platformFallback: true });

  const [leads, setLeads] = useState<Lead[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [pageError, setPageError] = useState<string | null>(null);
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [perPage, setPerPage] = useState(15);
  const [detailId, setDetailId] = useState<number | null>(null);
  const canFollowUp = useCanFollowUp();
  const [selection, setSelection] = useState<number[]>([]);
  const [allMatching, setAllMatching] = useState(false);
  const [followUp, setFollowUp] = useState<FollowUpDraft | null>(null);
  const clearSelection = () => { setSelection([]); setAllMatching(false); };
  useEffect(clearSelection, [search, campaign]);

  const loadLeads = useCallback(() => {
    const current = ++requestNumber.current;
    if (noTenantSelected) {
      setLeads([]);
      setIsLoading(false);
      return;
    }

    setIsLoading(true);
    setPageError(null);
    leadsService
      .list({ page, per_page: perPage, search: search.trim() || undefined, campaign_id: campaign ? Number(campaign) : undefined })
      .then((res) => {
        if (current !== requestNumber.current) return;
        setChoices(res.campaigns ?? []);
        setLeads(res.data);
        setLastPage(res.last_page);
        setTotal(res.total);
      })
      .catch((err: unknown) => { if (current === requestNumber.current) setPageError(extractErrorMessage(err, 'Failed to load leads.')); })
      .finally(() => { if (current === requestNumber.current) setIsLoading(false); });
  }, [noTenantSelected, page, perPage, search, campaign]);

  useEffect(() => {
    loadLeads();
  }, [loadLeads, selectedAccountId]);

  // Debounced search — resets to page 1 whenever the search text settles.
  useEffect(() => {
    const timer = setTimeout(() => setPage(1), 300);
    return () => clearTimeout(timer);
  }, [search]);

  return (
    <div className="p-6">
      <div className="w-full">
        <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
          <div>
            <h1 className="font-display text-lg font-bold" style={{ color: indigo.ink }}>Instant Lead CRM</h1>
            <p className="mt-1 text-sm" style={{ color: indigo.muted }}>
              Facebook and Instagram form leads. Open a lead to check WhatsApp delivery and see why a message failed.
            </p>
          </div>
          {!noTenantSelected && canManageLeads && (
            <Link to="/crm/lead-settings" className="inline-flex min-h-10 items-center gap-2 rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-800 focus-visible:ring-2 focus-visible:ring-emerald-600 focus-visible:ring-offset-2">
              <Settings2 className="h-4 w-4" aria-hidden="true" /> Lead assignment &amp; alerts
            </Link>
          )}
        </div>

        {picker}
        {noTenantSelected ? (
          <SelectClientNotice message="Leads belong to a client. Select one to view their leads." onSelect={() => openPicker('view leads')} />
        ) : (
          <>
            <div className="mb-4 flex flex-wrap items-center gap-3">
              <SearchInput value={search} onChange={setSearch} placeholder="Search leads, campaign, ad ID…" />
              <select className="max-w-xs rounded-lg border border-slate-200 bg-white p-2 text-sm" aria-label="Filter by campaign" value={campaign}
                onChange={e => { setCampaign(e.target.value); setPage(1); }}>
                <option value="">All campaigns</option>
                {choices.map(c => <option key={c.id} value={c.id}>{c.name} · {c.meta_ad_id}</option>)}
              </select>
              <ClearFiltersButton active={!!search || !!campaign} onClear={() => { setSearch(''); setCampaign(''); setPage(1); }} />
              {/* 2026-12-02 (owner request) — every lead matching the search, as CSV / Excel. */}
              <div className="ml-auto">
                <ExportMenu path="/social/leads/export" params={{ search: search.trim(), campaign_id: campaign || undefined }} />
              </div>
            </div>

            {canFollowUp && <FollowUpHistory />}
            {canFollowUp && total > 0 && (
              <div className="mb-3 flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 bg-white p-3 text-sm">
                <label className="flex items-center gap-2 font-medium">
                  <input type="checkbox" checked={allMatching} onChange={e => { setAllMatching(e.target.checked); setSelection([]); }}
                    className="h-4 w-4 accent-emerald-700" />
                  Select all {total} matching leads
                </label>
                <span className="text-xs text-slate-600">Across all pages. Only opted-in, unconverted contacts will receive a message.</span>
                <button type="button" disabled={isLoading || !!pageError || (!allMatching && !selection.length)}
                  className="ml-auto inline-flex items-center gap-2 rounded-lg bg-emerald-700 px-4 py-2 font-semibold text-white disabled:bg-slate-300"
                  onClick={() => setFollowUp({ audience: { ...(allMatching ? { audience: 'all' as const } : { audience: 'selected' as const, ids: selection }),
                    search: search.trim() || undefined, campaign_id: campaign ? Number(campaign) : undefined } })}>
                  <MessageSquare className="h-4 w-4" /> Review WhatsApp follow-up ({allMatching ? total : selection.length})
                </button>
              </div>
            )}
            {pageError && (
              <DismissibleAlert className="mb-4 flex items-start gap-2 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                <AlertCircle className="mt-0.5 h-4 w-4 flex-shrink-0" />
                {pageError}
              </DismissibleAlert>
            )}

            <TableCard>
              <table className="min-w-full divide-y divide-slate-200 text-sm">
                <thead className="bg-slate-50">
                  <tr>
                    <th className="px-4 py-3 text-left font-medium text-slate-600">Lead</th>
                    <th className="px-4 py-3 text-left font-medium text-slate-600">Phone</th>
                    <th className="px-4 py-3 text-left font-medium text-slate-600">Source</th>
                    <th className="px-4 py-3 text-left font-medium text-slate-600" title="Original ad name in WapHub">Ad name</th>
                    <th className="px-4 py-3 text-left font-medium text-slate-600">Owner WhatsApp alert</th>
                    <th className="px-4 py-3 text-left font-medium text-slate-600">Customer WhatsApp welcome</th>
                    <th className="px-4 py-3 text-left font-medium text-slate-600">Received</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {isLoading ? (
                    <tr>
                      <td colSpan={7} className="px-4 py-10 text-center">
                        <Loader2 className="mx-auto h-5 w-5 animate-spin" style={{ color: indigo.muted }} />
                      </td>
                    </tr>
                  ) : leads.length === 0 ? (
                    <tr>
                      <td colSpan={7} className="px-4 py-10 text-center text-sm text-slate-500">
                        No leads received yet.
                      </td>
                    </tr>
                  ) : (
                    leads.map((lead) => {
                      const Icon = PLATFORM_ICON[lead.platform];
                      return (
                        <tr
                          key={lead.id}
                          className="cursor-pointer hover:bg-slate-50"
                          onClick={() => setDetailId(lead.id)}
                        >
                          <td className="px-4 py-3">
                            <div className="flex items-center gap-2">
                              {canFollowUp && <input type="checkbox" className="h-4 w-4 shrink-0 accent-emerald-700"
                                aria-label={'Select ' + (lead.lead_name || lead.id)} onClick={e => e.stopPropagation()}
                                checked={allMatching || selection.includes(lead.id)} disabled={allMatching || !lead.lead_phone}
                                onChange={() => setSelection(ids => ids.includes(lead.id) ? ids.filter(id => id !== lead.id) : [...ids, lead.id])} />}
                              <Icon className="h-3.5 w-3.5 flex-shrink-0" style={{ color: indigo.muted }} />
                              <div>
                                <p className="font-medium text-slate-900">{lead.lead_name ?? 'Unknown'}</p>
                                <p className="text-xs" style={{ color: indigo.muted }}>
                                  {lead.lead_email ?? '—'}
                                </p>
                              </div>
                            </div>
                          </td>
                          <td className="px-4 py-3 text-slate-700">{lead.lead_phone ?? '—'}</td>
                          <td className="px-4 py-3 capitalize text-slate-700">{lead.platform}</td>
                          <td className="min-w-48 max-w-xs px-4 py-3">
                            {lead.ad_name && <p className="break-words font-medium text-slate-900">{lead.ad_name}</p>}
                            <p className="break-all text-xs text-slate-500">
                              {lead.ad_id ? 'Ad ID ' + lead.ad_id : 'Ad ID unavailable'}
                            </p>
                          </td>
                          <td className="px-4 py-3">
                            <DeliveryStatus sentAt={lead.tenant_notified_at} error={lead.tenant_notify_error} />
                          </td>
                          <td className="px-4 py-3">
                            <DeliveryStatus sentAt={lead.lead_welcomed_at} error={lead.lead_welcome_error} />
                          </td>
                          <td className="px-4 py-3 text-slate-500">{formatDate(lead.created_at)}</td>
                        </tr>
                      );
                    })
                  )}
                </tbody>
              </table>
            </TableCard>

            <Pagination
              page={page}
              lastPage={lastPage}
              total={total}
              perPage={perPage}
              onPageChange={setPage}
              onPerPageChange={(pp) => {
                setPerPage(pp);
                setPage(1);
              }}
            />
          </>
        )}
      </div>

      {detailId !== null && <LeadDetailModal leadId={detailId} onClose={() => setDetailId(null)} changed={loadLeads} />}
      {canFollowUp && followUp && <LeadFollowUp draft={followUp} close={() => { setFollowUp(null); clearSelection(); }} />}
    </div>
  );
}
