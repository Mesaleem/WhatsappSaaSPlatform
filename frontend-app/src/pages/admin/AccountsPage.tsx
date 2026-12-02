import { useCallback, useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Gauge, KeyRound, Loader2, Pencil, Plus, Power, PowerOff, RefreshCw, RotateCcw, Timer } from 'lucide-react';
import accountService, { type AgentSummaryResponse } from '../../services/accountService';
import type { Account, AccountStatus } from '../../types/account';
import { useAuth } from '../../core/context/AuthContext';
import type { BillingModel, EngineType } from '../../types/subscription';
import CreateAccountModal from '../../components/admin/CreateAccountModal';
import UpdateQuotaModal from '../../components/admin/UpdateQuotaModal';
import AccountEntitlementsModal from '../../components/admin/AccountEntitlementsModal';
import { TableCard } from '../../components/common/Card';
import { ClearFiltersButton, Pagination, SearchInput, StatusFilterSelect } from '../../components/common/DataTableControls';
import { extractErrorMessage } from '../../utils/apiError';
import { TableSkeletonRows } from '../../components/common/Skeleton';
import ConfirmModal from '../../components/common/ConfirmModal';
import DismissibleAlert from '../../components/common/DismissibleAlert';
import { ExportMenu } from '../../components/common/ImportExport';

const ENGINE_BADGE: Record<EngineType, string> = {
  qr: 'bg-blue-50 text-blue-700 ring-blue-600/20',
  meta: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
  none: 'bg-slate-50 text-slate-600 ring-slate-500/20',
};

const ENGINE_LABEL: Record<EngineType, string> = {
  qr: 'QR',
  meta: 'Meta',
  none: 'No WhatsApp',
};

const STATUS_BADGE: Record<AccountStatus, string> = {
  active: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
  suspended: 'bg-amber-50 text-amber-700 ring-amber-600/20',
  expired: 'bg-red-50 text-red-700 ring-red-600/20',
};

const BILLING_LABEL: Record<BillingModel, string> = {
  flat_quota: 'Flat Quota',
  per_message: 'Per Message',
  unlimited: 'Unlimited',
  wallet: 'Wallet (pay per message)',
};

function formatRate(rate: string | null): string {
  if (rate === null) return '—';
  return `₹${Number(rate).toFixed(2)}/msg`;
}

function formatMoneyNum(amount: number | null): string {
  // spent_amount/remaining_balance come from the API (Subscription accessors); null for non-per_message subscriptions.
  if (amount === null) return '—';
  return `₹${amount.toFixed(2)}`;
}

const STATUS_OPTIONS: { value: AccountStatus; label: string }[] = [
  { value: 'active', label: 'Active' },
  { value: 'suspended', label: 'Suspended' },
  { value: 'expired', label: 'Expired' },
];

export default function AccountsPage() {
  // Super Admin Dashboard Overhaul — "Active Clients" card's
  // click-to-filter (navigates here as /admin/accounts?status=active).
  // Read once on mount only; the dropdown below is the source of truth
  // after that, same as every other filter on this page.
  const [searchParams] = useSearchParams();
  const { user, isSuperAdmin } = useAuth();
  const superAdmin = isSuperAdmin();
  // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 4) — the
  // "Edit Quota" action is Agent-only (see this phase's spec); the
  // only two roles that ever reach this page at all are Super Admin
  // and Agent (AppLayout's superAdminOnly/agentOnly nav gating), so
  // !superAdmin is equivalent here, but checked explicitly for the
  // same defensiveness/clarity precedent CreateAccountModal already
  // set for isAgentViewer.
  const isAgentViewer = !superAdmin && user?.account?.account_type === 'agent';

  const [accounts, setAccounts] = useState<Account[]>([]);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [perPage, setPerPage] = useState(15);
  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState<AccountStatus | ''>(
    (searchParams.get('status') as AccountStatus | null) ?? '',
  );
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  // 3-Tier Hierarchy (Phase 3 UI) — Super Admin's "Filter by Agent"
  // dropdown. Meaningless for an Agent viewer (their own results are
  // already forced server-side to their own Sub-Clients regardless of
  // this — see AccountController::index()), so this stays empty/unused
  // and the dropdown itself is hidden for them (see `superAdmin` below).
  const [agentFilter, setAgentFilter] = useState<number | ''>('');
  const [agents, setAgents] = useState<Account[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [modalState, setModalState] = useState<{ open: boolean; account: Account | null }>({
    open: false,
    account: null,
  });
  // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 4) — separate
  // from `modalState` above (CreateAccountModal) since "Edit Quota"
  // opens a distinct, narrower modal, not the full account editor.
  const [quotaModalAccount, setQuotaModalAccount] = useState<Account | null>(null);
  /*
    Phase 5 Task 8 — the capability entitlement panel. Its own state for
    the same reason the quota modal has its own: a distinct, narrower
    screen, not another tab of the full account editor.
  */
  const [entitlementsAccount, setEntitlementsAccount] = useState<Account | null>(null);
  // Client Management & Account Deactivation Engine — quick-toggle action
  // (Actions column), distinct from the full Edit modal's Status
  // dropdown, mirroring UsersPage.tsx's handleToggle() UX for users.
  const [busyId, setBusyId] = useState<number | null>(null);

  const load = useCallback(
    async (pageToLoad: number) => {
      setIsLoading(true);
      setError(null);
      try {
        const res = await accountService.list({
          page: pageToLoad,
          per_page: perPage,
          search: search || undefined,
          status: statusFilter || undefined,
          from: from || undefined,
          to: to || undefined,
          account_type: 'client',
          agent_id: agentFilter || undefined,
        });
        setAccounts(res.data);
        setPage(res.current_page);
        setLastPage(res.last_page);
        setTotal(res.total);
      } catch {
        setError('Failed to load accounts.');
      } finally {
        setIsLoading(false);
      }
    },
    [perPage, search, statusFilter, from, to, agentFilter],
  );

  useEffect(() => {
    void load(1);
  }, [load]);

  useEffect(() => {
    if (!superAdmin) return;
    let cancelled = false;
    accountService
      .listAgents()
      .then((data) => {
        if (!cancelled) setAgents(data);
      })
      .catch(() => {
        // Non-critical: the "Filter by Agent" dropdown just stays empty.
      });
    return () => {
      cancelled = true;
    };
  }, [superAdmin]);

  const openCreate = () => setModalState({ open: true, account: null });
  const openEdit = (account: Account) => setModalState({ open: true, account });
  const closeModal = () => setModalState({ open: false, account: null });
  const handleSaved = () => {
    closeModal();
    void load(page);
  };

  const openEditQuota = (account: Account) => setQuotaModalAccount(account);
  const closeQuotaModal = () => setQuotaModalAccount(null);
  const handleQuotaSaved = () => {
    closeQuotaModal();
    void load(page);
  };

  const [pendingToggle, setPendingToggle] = useState<Account | null>(null);
  // Super Admin only: free reset of a client's server-IP edit count (shared-hosting IP changes).
  const [pendingIpReset, setPendingIpReset] = useState<Account | null>(null);
  const [ipResetBusy, setIpResetBusy] = useState(false);
  const [notice, setNotice] = useState<string | null>(null);

  const handleToggleStatus = (account: Account) => {
    setPendingToggle(account);
  };

  const confirmIpReset = async () => {
    if (!pendingIpReset) return;
    setIpResetBusy(true);
    setError(null);
    setNotice(null);
    try {
      const result = await accountService.resetIpEditCount(pendingIpReset.id);
      setNotice(`${pendingIpReset.company_name}: ${result.message}`);
      setPendingIpReset(null);
    } catch (err) {
      setError(extractErrorMessage(err, 'Could not reset the IP edit count.'));
      setPendingIpReset(null);
    } finally {
      setIpResetBusy(false);
    }
  };

  const confirmToggleStatus = async () => {
    if (!pendingToggle) return;
    const account = pendingToggle;
    const nextStatus: AccountStatus = account.status === 'active' ? 'suspended' : 'active';
    const verb = nextStatus === 'suspended' ? 'deactivate' : 'reactivate';
    setBusyId(account.id);
    try {
      await accountService.update(account.id, { status: nextStatus });
      await load(page);
      setPendingToggle(null);
    } catch (err) {
      setError(extractErrorMessage(err, `Could not ${verb} this client.`));
      setPendingToggle(null);
    } finally {
      setBusyId(null);
    }
  };

  // Super Admin only: every Agent with its login and client counts (the server refuses anyone else).
  const [summary, setSummary] = useState<AgentSummaryResponse | null>(null);
  useEffect(() => {
    if (!superAdmin) return;
    accountService
      .agentSummary()
      .then(setSummary)
      .catch(() => setSummary(null));
  }, [superAdmin, accounts.length]);

  // The Agent column and the summary are Super Admin views: an Agent never sees who else manages a client.
  const columnCount = superAdmin ? 9 : 8;

  const hasActiveFilters = search !== '' || statusFilter !== '' || from !== '' || to !== '' || agentFilter !== '';
  const clearFilters = () => {
    setSearch('');
    setStatusFilter('');
    setFrom('');
    setTo('');
    setAgentFilter('');
  };

  return (
    <div className="p-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-xl font-semibold text-slate-900">Manage Clients</h1>
          <p className="mt-1 text-sm text-slate-500">
            {total} client{total === 1 ? '' : 's'} provisioned
          </p>
        </div>
        <div className="flex items-center gap-2">
          <button
            onClick={() => void load(page)}
            className="rounded-lg border border-slate-300 bg-white p-2 text-slate-600 hover:bg-slate-50"
            aria-label="Refresh"
            title="Refresh"
          >
            <RefreshCw className="h-4 w-4" />
          </button>
          {/* 2026-12-02 - the client list as CSV / Excel, with the filters on screen. */}
          <ExportMenu
            path="/admin/accounts/export"
            params={{ search, status: statusFilter, from, to, account_type: 'client', agent_id: agentFilter }}
          />
          <button
            onClick={openCreate}
            className="flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700"
          >
            <Plus className="h-4 w-4" />
            New Client
          </button>
        </div>
      </div>

      <div className="mt-4 flex flex-wrap items-center gap-3">
        <SearchInput value={search} onChange={setSearch} placeholder="Search by company or phone…" />
        <StatusFilterSelect
          value={statusFilter}
          onChange={(v) => setStatusFilter(v as AccountStatus | '')}
          options={STATUS_OPTIONS}
          allLabel="All statuses"
        />
        {superAdmin && (
          <select
            value={agentFilter}
            onChange={(e) => setAgentFilter(e.target.value ? Number(e.target.value) : '')}
            className="rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 shadow-sm outline-none transition focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100"
            aria-label="Filter by Agent"
          >
            <option value="">All Agents</option>
            {agents.map((agent) => (
              <option key={agent.id} value={agent.id}>
                {agent.company_name}
              </option>
            ))}
          </select>
        )}
        <div className="flex items-center gap-2">
          <input
            type="date"
            value={from}
            onChange={(e) => setFrom(e.target.value)}
            className="rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 shadow-sm outline-none transition focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100 w-40"
            aria-label="Provisioned from"
          />
          <span className="text-sm text-slate-400">to</span>
          <input
            type="date"
            value={to}
            onChange={(e) => setTo(e.target.value)}
            className="rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 shadow-sm outline-none transition focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100 w-40"
            aria-label="Provisioned to"
          />
        </div>
        <ClearFiltersButton active={hasActiveFilters} onClear={clearFilters} />
      </div>

      {notice && (
        <p className="mt-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{notice}</p>
      )}

      {error && (
        <DismissibleAlert className="mt-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
          {error}
        </DismissibleAlert>
      )}

      {superAdmin && summary && (
        <div className="mt-6">
          <TableCard>
            <div className="px-4 py-3 text-sm font-semibold text-slate-900">Clients per agent</div>
            <table className="w-full min-w-[720px] divide-y divide-slate-200 text-sm">
              <thead className="bg-slate-50">
                <tr className="text-left text-xs font-medium uppercase tracking-wide text-slate-500">
                  <th className="px-4 py-3">Agent</th>
                  <th className="px-4 py-3">Agent login</th>
                  <th className="px-4 py-3 text-right">Clients</th>
                  <th className="px-4 py-3 text-right">Active</th>
                  <th className="px-4 py-3 text-right">Suspended</th>
                  <th className="px-4 py-3 text-right">Expired</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {summary.agents.length === 0 && (
                  <tr>
                    <td colSpan={6} className="px-4 py-6 text-center text-slate-400">No agents yet.</td>
                  </tr>
                )}
                {summary.agents.map((agent) => (
                  <tr
                    key={agent.id}
                    onClick={() => setAgentFilter(agent.id)}
                    className="cursor-pointer hover:bg-slate-50"
                    title="Show this agent's clients"
                  >
                    <td className="px-4 py-3 font-medium text-slate-900">{agent.company_name}</td>
                    <td className="px-4 py-3 text-slate-600">
                      {agent.login ? (
                        <>
                          <div>{agent.login.name}</div>
                          <div className="text-xs text-slate-500">{agent.login.email}</div>
                        </>
                      ) : (
                        <span className="text-slate-400">No login</span>
                      )}
                    </td>
                    <td className="px-4 py-3 text-right font-semibold text-slate-900">{agent.clients.total}</td>
                    <td className="px-4 py-3 text-right text-slate-600">{agent.clients.active}</td>
                    <td className="px-4 py-3 text-right text-slate-600">{agent.clients.suspended}</td>
                    <td className="px-4 py-3 text-right text-slate-600">{agent.clients.expired}</td>
                  </tr>
                ))}
                <tr className="bg-slate-50/60">
                  <td className="px-4 py-3 font-medium text-slate-700" colSpan={2}>Direct clients (no agent)</td>
                  <td className="px-4 py-3 text-right font-semibold text-slate-900">{summary.direct_clients.total}</td>
                  <td className="px-4 py-3 text-right text-slate-600">{summary.direct_clients.active}</td>
                  <td className="px-4 py-3 text-right text-slate-600">{summary.direct_clients.suspended}</td>
                  <td className="px-4 py-3 text-right text-slate-600">{summary.direct_clients.expired}</td>
                </tr>
              </tbody>
            </table>
          </TableCard>
        </div>
      )}

      <div className="mt-6">
      <TableCard>
        <table className="w-full min-w-[960px] divide-y divide-slate-200 text-sm">
          <thead className="bg-slate-50">
            <tr className="text-left text-xs font-medium uppercase tracking-wide text-slate-500">
              <th className="px-4 py-3">Company</th>
              {superAdmin && <th className="px-4 py-3">Agent</th>}
              <th className="px-4 py-3">Owner Phone</th>
              <th className="px-4 py-3">Engine</th>
              <th className="px-4 py-3">Billing Model</th>
              <th className="px-4 py-3">Rate</th>
              <th className="px-4 py-3">Usage</th>
              <th className="px-4 py-3">Status</th>
              <th className="px-4 py-3 text-right">Actions</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {isLoading ? (
              <TableSkeletonRows columns={columnCount} />
            ) : accounts.length === 0 ? (
              <tr>
                <td colSpan={columnCount} className="px-4 py-10 text-center text-slate-400">
                  No clients yet. Click "New Client" to provision one.
                </td>
              </tr>
            ) : (
              accounts.map((account) => {
                const sub = account.current_subscription;
                const used = sub?.used_messages ?? 0;
                const allocated = sub?.total_allocated_messages ?? null;
                const pct = allocated ? Math.min(100, Math.round((used / allocated) * 100)) : 0;

                return (
                  <tr key={account.id} className="hover:bg-slate-50">
                    <td className="px-4 py-3">
                      <div className="font-medium text-slate-900">{account.company_name}</div>
                      {account.owner && (
                        <div className="text-xs text-slate-500">{account.owner.email}</div>
                      )}
                    </td>
                    {superAdmin && (
                      <td className="px-4 py-3 text-slate-600">
                        {account.agent ? account.agent.company_name : <span className="text-slate-400">Direct</span>}
                      </td>
                    )}
                    <td className="px-4 py-3 text-slate-600">{account.primary_phone ?? '—'}</td>
                    <td className="px-4 py-3">
                      {sub ? (
                        <span
                          className={`inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset ${ENGINE_BADGE[sub.engine_type]}`}
                        >
                          {ENGINE_LABEL[sub.engine_type]}
                        </span>
                      ) : (
                        '—'
                      )}
                    </td>
                    <td className="px-4 py-3 text-slate-600">
                      {sub ? BILLING_LABEL[sub.billing_model] : '—'}
                    </td>
                    <td className="px-4 py-3 text-slate-600">
                      {sub && sub.billing_model === 'per_message' ? formatRate(sub.rate_per_message) : '—'}
                    </td>
                    <td className="px-4 py-3">
                      {!sub ? (
                        '—'
                      ) : sub.billing_model === 'unlimited' ? (
                        <span className="text-xs text-slate-500">Unlimited</span>
                      ) : (
                        <div className="w-40">
                          <div className="h-1.5 w-full overflow-hidden rounded-full bg-slate-100">
                            <div
                              className={`h-full rounded-full ${
                                pct >= 100 ? 'bg-red-500' : pct >= 80 ? 'bg-amber-500' : 'bg-emerald-500'
                              }`}
                              style={{ width: `${pct}%` }}
                            />
                          </div>
                          <div className="mt-1 text-xs text-slate-500">
                            {used.toLocaleString()} / {allocated?.toLocaleString() ?? '—'}
                          </div>
                          {sub.billing_model === 'per_message' && sub.rate_per_message !== null && (
                            <div className="mt-1 space-y-0.5 text-xs text-slate-400">
                              <div>Spent: {formatMoneyNum(sub.spent_amount)}</div>
                              <div>Balance: {formatMoneyNum(sub.remaining_balance)}</div>
                            </div>
                          )}
                          {sub.status !== 'active' && (
                            <div className="text-xs font-medium capitalize text-red-600">{sub.status}</div>
                          )}
                        </div>
                      )}
                    </td>
                    <td className="px-4 py-3">
                      <span
                        className={`inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium capitalize ring-1 ring-inset ${STATUS_BADGE[account.status]}`}
                      >
                        {account.status}
                      </span>
                    </td>
                    <td className="px-4 py-3">
                      <div className="flex items-center justify-end gap-2">
                        <button
                          onClick={() => openEdit(account)}
                          className="rounded-md p-1.5 text-slate-500 hover:bg-slate-100 hover:text-slate-700"
                          aria-label="Edit client"
                          title="Edit"
                        >
                          <Pencil className="h-4 w-4" />
                        </button>
                        <button
                          onClick={() => openEdit(account)}
                          className="rounded-md p-1.5 text-slate-500 hover:bg-slate-100 hover:text-slate-700"
                          aria-label="Extend subscription"
                          title="Extend subscription"
                        >
                          <Timer className="h-4 w-4" />
                        </button>
                        <button
                          data-testid={`open-entitlements-${account.id}`}
                          onClick={() => setEntitlementsAccount(account)}
                          className="rounded-md p-1.5 text-slate-500 hover:bg-slate-100 hover:text-slate-700"
                          aria-label="Capabilities"
                          title="Capabilities"
                        >
                          <KeyRound className="h-4 w-4" />
                        </button>
                        {superAdmin && (
                          <button
                            onClick={() => setPendingIpReset(account)}
                            className="rounded-md p-1.5 text-slate-500 hover:bg-slate-100 hover:text-slate-700"
                            aria-label="Reset IP edit count"
                            title="Reset IP edit count (shared hosting)"
                          >
                            <RotateCcw className="h-4 w-4" />
                          </button>
                        )}
                        {isAgentViewer && (
                          <button
                            onClick={() => openEditQuota(account)}
                            className="rounded-md p-1.5 text-slate-500 hover:bg-slate-100 hover:text-slate-700"
                            aria-label="Edit quota"
                            title="Edit Quota"
                          >
                            <Gauge className="h-4 w-4" />
                          </button>
                        )}
                        <button
                          onClick={() => handleToggleStatus(account)}
                          disabled={busyId === account.id}
                          className={`rounded-md p-1.5 hover:bg-slate-100 disabled:opacity-50 ${
                            account.status === 'active' ? 'text-red-500 hover:text-red-600' : 'text-emerald-600 hover:text-emerald-700'
                          }`}
                          aria-label={account.status === 'active' ? 'Deactivate client' : 'Activate client'}
                          title={account.status === 'active' ? 'Deactivate' : 'Activate'}
                        >
                          {busyId === account.id ? (
                            <Loader2 className="h-4 w-4 animate-spin" />
                          ) : account.status === 'active' ? (
                            <PowerOff className="h-4 w-4" />
                          ) : (
                            <Power className="h-4 w-4" />
                          )}
                        </button>
                      </div>
                    </td>
                  </tr>
                );
              })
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
      </div>

      {modalState.open && (
        <CreateAccountModal account={modalState.account} onClose={closeModal} onSaved={handleSaved} />
      )}

      {entitlementsAccount && (
        <AccountEntitlementsModal
          account={entitlementsAccount}
          /* Grant/revoke is Super-Admin-only server-side; an Agent gets the read-only panel. */
          canManage={superAdmin}
          onClose={() => setEntitlementsAccount(null)}
        />
      )}

      {quotaModalAccount && (
        <UpdateQuotaModal account={quotaModalAccount} onClose={closeQuotaModal} onSaved={handleQuotaSaved} />
      )}

      {pendingIpReset && (
        <ConfirmModal
          title="Reset IP edit count?"
          message={`Reset the server-IP edit count for ${pendingIpReset.company_name}? The client gets one free IP change again. Use this only after you confirm the client's host changed their outbound IP.`}
          confirmLabel="Reset count"
          variant="default"
          isLoading={ipResetBusy}
          onConfirm={() => void confirmIpReset()}
          onCancel={() => setPendingIpReset(null)}
        />
      )}

      {pendingToggle && (
        <ConfirmModal
          title={pendingToggle.status === 'active' ? 'Deactivate client' : 'Reactivate client'}
          message={
            pendingToggle.status === 'active'
              ? `Deactivate ${pendingToggle.company_name}? Every user on this client will be instantly blocked from signing in or using the platform until you reactivate it.`
              : `Reactivate ${pendingToggle.company_name}? Its users will be able to sign in again immediately.`
          }
          confirmLabel={pendingToggle.status === 'active' ? 'Deactivate' : 'Reactivate'}
          variant={pendingToggle.status === 'active' ? 'danger' : 'default'}
          isLoading={busyId === pendingToggle.id}
          onConfirm={() => void confirmToggleStatus()}
          onCancel={() => setPendingToggle(null)}
        />
      )}
    </div>
  );
}
