import { useCallback, useEffect, useMemo, useState } from 'react';
import { AlertCircle, Download, Loader2 } from 'lucide-react';
import { Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { useAuth } from '../../core/context/AuthContext';
import { useTenant } from '../../core/context/TenantContext';
import { SelectClientNotice } from '../../components/common/ActionGate';
import { useClientGate } from '../../components/common/actionGateHooks';
import reportsService from '../../services/reportsService';
import { TableCard, inputClass } from '../../components/common/Card';
import { extractErrorMessage } from '../../utils/apiError';
import { indigo } from '../../theme/signalIndigo';
import type { SocialReportSummary } from '../../types/reports';
import { formatAdMoney } from '../../types/ads';
import DismissibleAlert from '../../components/common/DismissibleAlert';

function currentMonthValue(): string {
  const now = new Date();
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
}

function formatMoney(value: number): string {
  return formatAdMoney(value);
}

function KpiCard({ label, value, sub }: { label: string; value: string; sub?: string }) {
  return (
    <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
      <p className="text-xs font-medium uppercase tracking-wide" style={{ color: indigo.muted }}>
        {label}
      </p>
      <p className="mt-2 text-2xl font-semibold" style={{ color: indigo.ink }}>
        {value}
      </p>
      {sub && (
        <p className="mt-1 text-xs" style={{ color: indigo.muted }}>
          {sub}
        </p>
      )}
    </div>
  );
}

/**
 * Social Media Marketing & Meta Ads Automation Expansion — Final Phase.
 * White-Label Automated PDF Reporting: monthly metric charts fed by
 * GET /api/social/reports/summary, plus a 1-click PDF download hitting
 * GET /api/social/reports/generate (tenant branding — company name, logo,
 * accent color — is attached server-side by SimplePdfWriter::renderBrandedReport()).
 */
export default function SocialReportsPage() {
  const { user, isSuperAdmin } = useAuth();
  const { selectedAccountId } = useTenant();
  const superAdmin = isSuperAdmin();
  // Owner request (2026-09-30): with its own Platform account a Super Admin needs no client here.
  const noTenantSelected = superAdmin && selectedAccountId === null && !user?.platform_crm_account;
  const { openPicker, picker } = useClientGate({ platformFallback: true });

  const [month, setMonth] = useState(currentMonthValue());
  const [summary, setSummary] = useState<SocialReportSummary | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [pageError, setPageError] = useState<string | null>(null);
  const [isDownloading, setIsDownloading] = useState(false);
  const [downloadError, setDownloadError] = useState<string | null>(null);

  const loadSummary = useCallback(() => {
    if (noTenantSelected) {
      setSummary(null);
      setIsLoading(false);
      return;
    }

    setIsLoading(true);
    setPageError(null);
    // 2026-10-19: never keep the previous client's / month's figures while (or after failing) loading.
    setSummary(null);
    reportsService
      .getSummary({ month })
      .then((data) => setSummary(data))
      .catch((err: unknown) => setPageError(extractErrorMessage(err, 'Failed to load the report.')))
      .finally(() => setIsLoading(false));
  }, [noTenantSelected, month]);

  useEffect(() => {
    loadSummary();
  }, [loadSummary, selectedAccountId]);

  const handleDownload = () => {
    setDownloadError(null);
    setIsDownloading(true);
    reportsService
      .downloadPdf({ month })
      .catch((err: unknown) => setDownloadError(err instanceof Error ? err.message : 'Could not download the PDF.'))
      .finally(() => setIsDownloading(false));
  };

  const chartData = useMemo(
    () =>
      (summary?.daily_series ?? []).map((point) => ({
        date: point.date.slice(5),
        Spend: point.spend,
        Leads: point.leads,
      })),
    [summary],
  );

  return (
    <div className="p-6">
      <div className="w-full">
        <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
          <div>
            <h1 className="font-display text-lg font-bold" style={{ color: indigo.ink }}>
              Social Reports
            </h1>
            <p className="mt-1 text-sm" style={{ color: indigo.muted }}>
              White-label monthly performance report — branded with your company name, logo, and accent color.
            </p>
          </div>
          {!noTenantSelected && (
            <div className="flex items-center gap-2">
              <input
                type="month"
                value={month}
                onChange={(e) => setMonth(e.target.value)}
                className={`${inputClass} mt-0 w-auto`}
              />
              <button
                type="button"
                onClick={handleDownload}
                disabled={isDownloading || isLoading}
                className="flex items-center gap-2 rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60"
              >
                {isDownloading ? <Loader2 className="h-4 w-4 animate-spin" /> : <Download className="h-4 w-4" />}
                Download PDF
              </button>
            </div>
          )}
        </div>

        {picker}
        {noTenantSelected ? (
          <SelectClientNotice message="Reports belong to a client. Select one to view their report." onSelect={() => openPicker('view the report')} />
        ) : !isSuperAdmin() && user?.capabilities && user.capabilities.ads !== true ? (
          // QA fixes (2026-10-14): this report is about Meta ad results — a plan without ads
          // saw only empty spend / CPL figures. Post performance lives in Social Analytics.
          <div className="rounded-xl border border-slate-200 bg-white p-5 text-sm text-slate-600" data-testid="reports-no-ads">
            This monthly report covers Meta ad spend, leads and cost per lead, and your plan does not include Meta Ads.
            See how your posts perform in Social Analytics, or upgrade to Meta Pro for ads.
          </div>
        ) : (
          <>
            {downloadError && (
              <DismissibleAlert className="mb-4 flex items-start gap-2 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                <AlertCircle className="mt-0.5 h-4 w-4 flex-shrink-0" />
                {downloadError}
              </DismissibleAlert>
            )}
            {pageError && (
              <DismissibleAlert className="mb-4 flex items-start gap-2 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                <AlertCircle className="mt-0.5 h-4 w-4 flex-shrink-0" />
                {pageError}
              </DismissibleAlert>
            )}

            {/* 2026-10-19: a refused / failed load shows only the reason — no ₹0 / 0 cards that look like real figures. */}
            {!pageError && (
            <>
            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
              <KpiCard label="Total Ad Spend" value={isLoading ? '…' : formatMoney(summary?.total_ad_spend ?? 0)} />
              <KpiCard
                label="Total Leads Generated"
                value={isLoading ? '…' : String(summary?.total_leads_generated ?? 0)}
                sub="Instant Lead Bridge"
              />
              <KpiCard
                label="Meta-Attributed Leads"
                value={isLoading ? '…' : String(summary?.meta_attributed_leads ?? 0)}
                sub="Launched campaigns"
              />
              <KpiCard
                label="Average CPL"
                value={isLoading ? '…' : summary?.average_cpl !== null && summary?.average_cpl !== undefined ? formatMoney(summary.average_cpl) : 'N/A'}
              />
              <KpiCard
                label="Combined Social Reach"
                value={isLoading ? '…' : (summary?.combined_impressions ?? 0).toLocaleString()}
                sub="Ad impressions"
              />
            </div>

            <div className="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
              <p className="text-sm font-medium" style={{ color: indigo.ink }}>
                Daily Spend &amp; Leads — {summary?.period.label ?? ''}
              </p>
              <div className="mt-4 h-72">
                {isLoading ? (
                  <div className="flex h-full items-center justify-center">
                    <Loader2 className="h-5 w-5 animate-spin" style={{ color: indigo.muted }} />
                  </div>
                ) : chartData.length === 0 ? (
                  <div className="flex h-full items-center justify-center text-sm" style={{ color: indigo.muted }}>
                    No ad activity recorded for this period yet.
                  </div>
                ) : (
                  <ResponsiveContainer width="100%" height="100%">
                    <AreaChart data={chartData}>
                      <defs>
                        <linearGradient id="reportSpend" x1="0" y1="0" x2="0" y2="1">
                          <stop offset="5%" stopColor="#059669" stopOpacity={0.35} />
                          <stop offset="95%" stopColor="#059669" stopOpacity={0} />
                        </linearGradient>
                        <linearGradient id="reportLeads" x1="0" y1="0" x2="0" y2="1">
                          <stop offset="5%" stopColor="#10b981" stopOpacity={0.3} />
                          <stop offset="95%" stopColor="#10b981" stopOpacity={0} />
                        </linearGradient>
                      </defs>
                      <CartesianGrid strokeDasharray="3 3" stroke="#e2e8f0" vertical={false} />
                      <XAxis dataKey="date" tick={{ fontSize: 12, fill: '#64748b' }} axisLine={false} tickLine={false} />
                      <YAxis allowDecimals={false} tick={{ fontSize: 12, fill: '#64748b' }} axisLine={false} tickLine={false} />
                      <Tooltip />
                      <Area type="monotone" dataKey="Spend" stroke="#059669" strokeWidth={2.5} fill="url(#reportSpend)" dot={false} />
                      <Area type="monotone" dataKey="Leads" stroke="#10b981" strokeWidth={2} fill="url(#reportLeads)" dot={false} />
                    </AreaChart>
                  </ResponsiveContainer>
                )}
              </div>
            </div>

            <div className="mt-4">
              <p className="mb-2 text-sm font-medium" style={{ color: indigo.ink }}>
                Top Performing Ad Campaigns
              </p>
              <TableCard>
                <table className="min-w-full divide-y divide-slate-200 text-sm">
                  <thead className="bg-slate-50">
                    <tr>
                      <th className="px-4 py-3 text-left font-medium text-slate-600">Campaign</th>
                      <th className="px-4 py-3 text-left font-medium text-slate-600">Spend</th>
                      <th className="px-4 py-3 text-left font-medium text-slate-600">Leads</th>
                      <th className="px-4 py-3 text-left font-medium text-slate-600">CPL</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {isLoading ? (
                      <tr>
                        <td colSpan={4} className="px-4 py-10 text-center">
                          <Loader2 className="mx-auto h-5 w-5 animate-spin" style={{ color: indigo.muted }} />
                        </td>
                      </tr>
                    ) : (summary?.top_campaigns.length ?? 0) === 0 ? (
                      <tr>
                        <td colSpan={4} className="px-4 py-10 text-center text-sm text-slate-500">
                          No campaign activity recorded for this period yet.
                        </td>
                      </tr>
                    ) : (
                      summary?.top_campaigns.map((campaign, i) => (
                        <tr key={i}>
                          <td className="px-4 py-3 font-medium text-slate-900">{campaign.name}</td>
                          <td className="px-4 py-3 text-slate-700">{formatMoney(campaign.spend)}</td>
                          <td className="px-4 py-3 text-slate-700">{campaign.leads}</td>
                          <td className="px-4 py-3 text-slate-700">{campaign.cpl !== null ? formatMoney(campaign.cpl) : 'N/A'}</td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </TableCard>
            </div>
            </>
            )}
          </>
        )}
      </div>
    </div>
  );
}
