import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import {
  AlertCircle,
  Building2,
  CheckCircle2,
  Eye,
  EyeOff,
  Globe2,
  ImageIcon,
  IndianRupee,
  Loader2,
  QrCode,
  RefreshCw,
  ShieldCheck,
  UserPlus,
  X,
} from 'lucide-react';
import accountService from '../../services/accountService';
import ModulePermissionMatrix from './ModulePermissionMatrix';
import { useAuth } from '../../core/context/AuthContext';
import {
  ACCOUNT_MODULES,
  ACCOUNT_MODULE_LABELS,
  CORE_COMMON_MODULES,
  describePlanLimit,
  MANUAL_PAYMENT_METHODS,
  MANUAL_PAYMENT_METHOD_LABELS,
  MODULE_ASSIGNMENTS,
  MODULE_ASSIGNMENT_LABELS,
  SOCIAL_SUITE_MODULES,
  WHATSAPP_SUITE_MODULES,
  type Account,
  type AccountModule,
  type AccountStatus,
  type AccountType,
  type ClientPlanOption,
  type CreateAccountPayload,
  type ManualPaymentMethod,
  type ModuleAssignment,
  type PlanLimits,
  type UpdateAccountPayload,
} from '../../types/account';
import type { BillingModel, EngineType, PaymentMode, UpdateSubscriptionPayload } from '../../types/subscription';
import { extractErrorMessage } from '../../utils/apiError';
import DismissibleAlert from '../common/DismissibleAlert';

interface CreateAccountModalProps {
  /** null = create mode. A populated Account = edit mode. */
  account: Account | null;
  onClose: () => void;
  onSaved: () => void;
}

const inputClass =
  'mt-1.5 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 shadow-sm outline-none transition focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100';

function toDateInputValue(iso: string | null | undefined): string {
  return iso ? iso.slice(0, 10) : '';
}

/**
 * Corrected Unified Client & Admin User Creation — Section 2's
 * Auto-Generate option. 12 chars, guarantees at least one of each
 * character class so it always clears AccountController::store()'s
 * 'min:8' rule with room to spare.
 */
/** A mobile number: digits with optional +, spaces, brackets or dashes (same rule as the API). */
const PHONE_RE = /^\+?[0-9 ()-]{8,20}$/;

/** What the plan gives in messages -- the same wording as the plan cards / Compare plans (2026-10-18). */
function planMessagesLabel(plan: ClientPlanOption): string {
  const sends = plan.capabilities.some((c) => c.slug === 'whatsapp_send');
  if (plan.engine_type === 'none') return 'No WhatsApp';
  // 2026-12-02 — Education sends parent alerts on its QR number; it is not "CRM documents only".
  if (!sends && plan.capabilities.some((c) => c.slug === 'industry_education')) return 'WhatsApp alerts to parents';
  if (!sends && plan.capabilities.some((c) => c.slug === 'ads')) return 'Ads leads (no bulk messages)';
  if (!sends) return 'CRM documents only';
  if (plan.billing_model === 'wallet') return 'Pay per message (wallet)';
  if (plan.billing_model === 'unlimited' || plan.total_allocated_messages === null) return 'Unlimited messages';
  return `${plan.total_allocated_messages.toLocaleString('en-IN')} messages`;
}

/** The paid add-ons the plan can take: native groups on a QR number (unless included), extra numbers on any WhatsApp plan. */
function planAddOns(plan: ClientPlanOption): string[] {
  if (plan.engine_type === 'none') return [];
  const groupsIncluded = plan.capabilities.some((c) => c.slug === 'whatsapp_groups');
  return [...(plan.engine_type === 'qr' && !groupsIncluded ? ['Native WhatsApp groups'] : []), 'Extra WhatsApp numbers'];
}

function generatePassword(): string {
  const upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
  const lower = 'abcdefghijkmnopqrstuvwxyz';
  const digits = '23456789';
  const symbols = '!@#$%^&*';
  const all = upper + lower + digits + symbols;
  const pick = (set: string) => set[Math.floor(Math.random() * set.length)];
  const required = [pick(upper), pick(lower), pick(digits), pick(symbols)];
  const rest = Array.from({ length: 8 }, () => pick(all));
  return [...required, ...rest].sort(() => Math.random() - 0.5).join('');
}

export default function CreateAccountModal({ account, onClose, onSaved }: CreateAccountModalProps) {
  const isEditMode = account !== null;
  const sub = account?.current_subscription ?? null;
  const { user, isSuperAdmin, hasModule } = useAuth();
  const superAdmin = isSuperAdmin();
  // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 2/3) — true only
  // for a real Agent viewer managing one of their own Sub-Clients (never
  // Super Admin, and never an Agent's own account since Agents don't
  // reach this modal in edit mode against themselves — the "Manage
  // Clients"/"My Clients" list only ever opens it against a Sub-Client
  // row). Drives both the "Inherited limit" notice and which module
  // checkboxes below are delegable.
  const isAgentViewer = !superAdmin && user?.account?.account_type === 'agent';
  /**
   * Requirement 2 (Agent Module Delegation UI Matrix): a module is
   * delegable to a Sub-Client only if the viewer already has it
   * themselves. Reuses AuthContext's own hasModule() rather than
   * duplicating its effective_modules logic — hasModule() already
   * returns true unconditionally for Super Admin, so this is a no-op
   * (every module stays delegable) for every caller except a real Agent
   * viewer, exactly matching this requirement's scope.
   */
  const canDelegateModule = (module: AccountModule) => hasModule(module);

  // Section 1 — Company & Admin
  const [companyName, setCompanyName] = useState(account?.company_name ?? '');
  const [primaryPhone, setPrimaryPhone] = useState(account?.primary_phone ?? '');
  // White-Label Automated PDF Reporting — Final Phase (edit mode only; see Section 2.5 below).
  const [logoUrl, setLogoUrl] = useState(account?.logo_url ?? '');
  const [brandAccentColor, setBrandAccentColor] = useState(account?.brand_accent_color ?? '');
  const [status, setStatus] = useState<AccountStatus>(account?.status ?? 'active');
  // Super Admin Client Provisioning refactor — Section 1 additions.
  const [moduleAssignment, setModuleAssignment] = useState<ModuleAssignment>(account?.module_assignment ?? 'both');
  const [maxUsersLimit, setMaxUsersLimit] = useState(
    account?.max_users_limit != null ? String(account.max_users_limit) : '',
  );
  // 3-Tier Hierarchy & Agent-Client Scope Engine (Phase 3 UI, widened by
  // Existing-Account Conversion) — Super Admin only, both modes now:
  // create seeds 'client' (this table's own pre-Phase-1 default, so
  // everything this modal creates keeps behaving exactly as before
  // unless a Super Admin deliberately picks 'agent'); edit seeds the
  // account's own current_type/agent_id so the selector reflects reality
  // and only submits a change when the Super Admin actually picks a
  // different value (see handleSubmit below).
  const [accountType, setAccountType] = useState<'agent' | 'client'>(
    isEditMode ? (account?.account_type === 'agent' ? 'agent' : 'client') : 'client',
  );
  const [parentAgentId, setParentAgentId] = useState<string>(
    isEditMode && account?.agent_id != null ? String(account.agent_id) : '',
  );
  const [agents, setAgents] = useState<Account[]>([]);
  const [agentsError, setAgentsError] = useState<string | null>(null);
  // Section 2 — Primary Client Admin Credentials (create mode only).
  const [adminName, setAdminName] = useState('');
  const [adminEmail, setAdminEmail] = useState('');
  const [adminPhone, setAdminPhone] = useState('');
  const [adminPassword, setAdminPassword] = useState('');
  const [showAdminPassword, setShowAdminPassword] = useState(false);

  // Section 3 — Subscription & Engine Config
  const [engineType, setEngineType] = useState<EngineType>(sub?.engine_type ?? 'qr');
  const [billingModel, setBillingModel] = useState<BillingModel>(sub?.billing_model ?? 'flat_quota');
  const [ratePerMessage, setRatePerMessage] = useState(sub?.rate_per_message ?? '');
  const [totalAllocated, setTotalAllocated] = useState(
    sub?.total_allocated_messages != null ? String(sub.total_allocated_messages) : '',
  );
  const [pricePaid, setPricePaid] = useState(sub?.price_paid ?? '');
  const [paymentMode, setPaymentMode] = useState<PaymentMode>(sub?.payment_mode ?? 'cash');
  const [startsAt, setStartsAt] = useState(toDateInputValue(sub?.starts_at) || toDateInputValue(new Date().toISOString()));
  const [expiresAt, setExpiresAt] = useState(toDateInputValue(sub?.expires_at));

  // Per-Message Wallet Auto-Calc, disclosed: Total Allocated Messages is
  // no longer something an admin types for 'per_message' — it's always
  // floor(Price Paid / Rate), recalculated live as either input changes,
  // and the field itself renders read-only below (see the JSX further
  // down) so the two numbers can never disagree the way they could
  // before this fix. Rounds DOWN, same rationale as the backend's
  // identical computation in AccountController::store()/
  // updateSubscription(): the client is never granted more messages than
  // what was actually paid for. Does nothing for 'flat_quota' (no rate to
  // derive from — stays manually entered) or 'unlimited' (no quota at all).
  useEffect(() => {
    if (billingModel !== 'per_message') return;
    const price = Number(pricePaid);
    const rate = Number(ratePerMessage);
    if (!pricePaid || !ratePerMessage || !Number.isFinite(price) || !Number.isFinite(rate) || rate <= 0) {
      setTotalAllocated('');
      return;
    }
    setTotalAllocated(String(Math.floor(price / rate)));
  }, [billingModel, pricePaid, ratePerMessage]);

  const [isSubmitting, setIsSubmitting] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  // "Module & Feature Access" — reorganized into Core Common + WhatsApp
  // Suite + Social Suite (see types/account.ts). Runs in BOTH modes now:
  //  - Edit mode: unchanged pre-existing behavior — every change fires
  //    an immediate PATCH via accountService.updatePermissions()
  //    ("dynamically start/stop"), independent of this form's own Save
  //    Changes submit cycle.
  //  - Create mode (NEW): purely local state, no PATCH calls — the
  //    final array rides on CreateAccountPayload.allowed_modules at
  //    submit time, seeded to CORE_COMMON_MODULES so exactly the 4 core
  //    items are pre-checked and nothing else, per spec.
  const [allowedModules, setAllowedModules] = useState<AccountModule[] | null>(
    isEditMode ? (account?.allowed_modules ?? null) : [...CORE_COMMON_MODULES],
  );
  const [modulesBusy, setModulesBusy] = useState<AccountModule | null>(null);
  const [modulesBulkBusy, setModulesBulkBusy] = useState(false);
  const [modulesError, setModulesError] = useState<string | null>(null);
  const [modulesSaved, setModulesSaved] = useState(false);

  // Plan-based provisioning (Create only). Picking a plan gives the client that
  // plan as a paid, offline-recorded invoice: terms, features and menu modules
  // come from the plan. "Custom" (Super Admin only) keeps the manual terms below.
  const [planOptions, setPlanOptions] = useState<ClientPlanOption[] | null>(null);
  const [planKey, setPlanKey] = useState<string>('');
  const [planTotal, setPlanTotal] = useState('');
  const [payMethod, setPayMethod] = useState<ManualPaymentMethod>('cash');
  const [txnId, setTxnId] = useState('');
  const [plansError, setPlansError] = useState<string | null>(null);
  const planMode = !isEditMode && planKey !== 'custom';
  // Edit mode (2026-12-02): a client can be moved onto a plan from here. '' = keep the current plan.
  const canChangePlan = isEditMode && account?.account_type === 'client';
  const editPlanChange = canChangePlan && planKey !== '';
  const [changeStartsAt, setChangeStartsAt] = useState(() => new Date().toISOString().slice(0, 10));
  const selectedPlan = planOptions?.find((p) => p.key === planKey) ?? null;
  // Plan restructure (2026-10-15): a client on a plan gets its menu from the plan — no
  // module checklist. The checklist stays only for Custom (manual terms), agents and
  // clients that have not bought a plan yet.
  const planDecidesModules = planMode || (isEditMode && account?.account_type === 'client' && account?.modules_from_plan === true);

  const [planEffectiveModules, setPlanEffectiveModules] = useState<AccountModule[]>(account?.effective_modules ?? []);

  /** Edit mode: drop explicit switch-offs so the client gets every module of its plan. */
  const clearSwitchOffs = async () => {
    if (!account) return;
    setModulesBulkBusy(true);
    setModulesError(null);
    try {
      const updated = await accountService.updatePermissions(account.id, { allowed_modules: null });
      setAllowedModules(updated.allowed_modules);
      if (updated.effective_modules) setPlanEffectiveModules(updated.effective_modules);
    } catch (err) {
      setModulesError(extractErrorMessage(err, 'Could not update modules.'));
    } finally {
      setModulesBulkBusy(false);
    }
  };

  const applyPlan = (key: string, options: ClientPlanOption[] | null = planOptions) => {
    setPlanKey(key);
    const plan = options?.find((p) => p.key === key);
    if (plan) {
      setPlanTotal(String(plan.total_amount));
      // Edit mode keeps the client's module state: the plan change itself sets the menu server-side.
      if (!isEditMode) setAllowedModules([...plan.modules]);
    }
  };

  useEffect(() => {
    if (isEditMode) {
      if (!canChangePlan) return;
      accountService
        .planOptions()
        .then((res) => setPlanOptions(res.data))
        .catch((err) => {
          setPlansError(extractErrorMessage(err, 'Could not load plans.'));
          setPlanOptions([]);
        });
      return;
    }
    accountService
      .planOptions()
      .then((res) => {
        setPlanOptions(res.data);
        if (res.data.length > 0) applyPlan(res.data[0].key, res.data);
        else setPlanKey(superAdmin ? 'custom' : '');
      })
      .catch((err) => {
        setPlansError(extractErrorMessage(err, 'Could not load plans.'));
        setPlanOptions([]);
        if (superAdmin) setPlanKey('custom');
      });
    // Loaded once when the Create form opens.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isEditMode]);

  /** The plan term's end date for the summary, from the chosen start date. */
  const planEndsOn = (() => {
    const planStart = isEditMode ? changeStartsAt : startsAt;
    if (!selectedPlan || !planStart) return null;
    const d = new Date(planStart);
    d.setDate(d.getDate() + selectedPlan.duration_days);
    return d.toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
  })();

  useEffect(() => {
    // Existing-Account Conversion widened this to edit mode too — the
    // "Parent Agent" dropdown now also renders there (a Client being
    // reassigned, or shown while it's currently an Agent, though the
    // dropdown itself only applies to the 'client' branch below).
    if (!superAdmin) return;
    let cancelled = false;
    accountService
      .listAgents()
      .then((data) => {
        if (!cancelled) setAgents(data);
      })
      .catch(() => {
        // The "Parent Agent" dropdown then stays empty; say why instead of showing nothing.
        if (!cancelled) setAgentsError('Could not load the agent list. Refresh the page and try again.');
      });
    return () => {
      cancelled = true;
    };
  }, [superAdmin]);

  const validate = (): string | null => {
    if (!companyName.trim()) return 'Company name is required.';
    // 2026-12-02 (owner): a phone number is required — lead alerts and notices go to it.
    if (!PHONE_RE.test(primaryPhone.trim())) return 'Enter a valid primary phone number.';
    if (isEditMode && brandAccentColor.trim() && !/^[0-9a-fA-F]{6}$/.test(brandAccentColor.trim())) {
      return 'Brand Accent Color must be a 6-digit hex code (e.g. 4F46E5), without the #.';
    }
    if (maxUsersLimit.trim() && (!/^\d+$/.test(maxUsersLimit.trim()) || Number(maxUsersLimit) < 1)) {
      return 'Max Users Limit must be a whole number of at least 1 (leave blank for unlimited).';
    }
    if (!isEditMode) {
      if (!adminName.trim()) return 'Admin name is required.';
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(adminEmail)) return 'Enter a valid admin email.';
      if (!PHONE_RE.test(adminPhone.trim())) return 'Enter a valid phone number for the admin.';
      if (adminPassword.length < 8) return 'Admin password must be at least 8 characters.';
    }
    if (planMode) {
      if (!selectedPlan) return 'Choose a plan for this client.';
      if (planTotal === '' || Number(planTotal) < 0) return 'Enter the amount paid.';
      if (!startsAt) return 'Choose when the plan starts.';
      return null;
    }
    if (editPlanChange) {
      if (!selectedPlan) return 'Choose a plan for this client.';
      if (superAdmin && (planTotal === '' || Number(planTotal) < 0)) return 'Enter the amount paid.';
      if (!changeStartsAt) return 'Choose when the plan starts.';
      // The plan decides the subscription: the manual term editor below is not saved.
      return null;
    }
    if (billingModel === 'per_message' && (!ratePerMessage || Number(ratePerMessage) <= 0)) {
      return 'Enter a per-message rate greater than 0.';
    }
    if (pricePaid === '' || Number(pricePaid) < 0) return 'Enter a valid price paid.';
    if (billingModel !== 'unlimited' && (!totalAllocated || Number(totalAllocated) <= 0)) {
      // Per-Message Wallet Auto-Calc, disclosed: for per_message this can
      // only be empty/0 because Price Paid and/or Rate aren't valid yet
      // (the field itself is no longer hand-typed — see the useEffect
      // above) — checked AFTER the Price Paid check right above so that
      // case surfaces the actually-missing input instead of a generic
      // "enter the total" message pointing at a field the admin can't edit.
      return billingModel === 'per_message'
        ? 'Enter a valid Price Paid and Custom Rate so the message quota can be calculated.'
        : 'Enter the total allocated messages.';
    }
    if (!startsAt || !expiresAt) return 'Starts At and Expires At are both required.';
    if (new Date(expiresAt) <= new Date(startsAt)) return 'Expires At must be after Starts At.';
    return null;
  };

  const handleSubmit = async (event: FormEvent) => {
    event.preventDefault();
    const validationError = validate();
    if (validationError) {
      setFormError(validationError);
      return;
    }
    setFormError(null);
    setIsSubmitting(true);

    try {
      if (isEditMode && account) {
        const accountPayload: UpdateAccountPayload = {
          company_name: companyName.trim(),
          primary_phone: primaryPhone.trim() || null,
          status,
          logo_url: logoUrl.trim() || null,
          brand_accent_color: brandAccentColor.trim() || null,
          // Seats are a Super Admin decision (QA fixes, 2026-10-14); an agent's client follows its plan.
          ...(superAdmin && !planDecidesModules ? { max_users_limit: maxUsersLimit.trim() ? Number(maxUsersLimit) : null } : {}),
          ...(planDecidesModules ? {} : { module_assignment: moduleAssignment }),
          // Existing-Account Conversion — Super Admin only (the fields
          // are simply absent from the rendered form otherwise, so
          // accountType/parentAgentId stay at their seeded initial
          // values below and this is a same-value, effectively-no-op
          // send). account_type === 'agent' always drops agent_id;
          // AccountController::update() force-clears it server-side
          // regardless, but sending null here too keeps the payload
          // honest about what's actually about to happen.
          ...(superAdmin
            ? {
                account_type: accountType,
                agent_id: accountType === 'client' && parentAgentId ? Number(parentAgentId) : null,
              }
            : {}),
        };
        const subscriptionPayload: UpdateSubscriptionPayload = {
          engine_type: engineType,
          billing_model: billingModel,
          rate_per_message: billingModel === 'per_message' ? Number(ratePerMessage) : null,
          total_allocated_messages: billingModel === 'unlimited' ? null : Number(totalAllocated),
          price_paid: Number(pricePaid),
          payment_mode: paymentMode,
          starts_at: startsAt,
          expires_at: expiresAt,
        };
        if (editPlanChange && selectedPlan) {
          // A new plan replaces the subscription terms, so the manual term editor is not sent.
          await accountService.update(account.id, accountPayload);
          await accountService.changePlan(account.id, {
            plan_key: selectedPlan.key,
            ...(superAdmin ? { plan_total: Number(planTotal) } : {}),
            payment_method: payMethod,
            transaction_id: txnId.trim() || undefined,
            starts_at: changeStartsAt,
          });
        } else {
          // The subscription editor is Super Admin only (QA fixes, 2026-10-14): an
          // agent's client changes its term through Billing (renew / upgrade).
          await Promise.all([
            accountService.update(account.id, accountPayload),
            ...(superAdmin ? [accountService.updateSubscription(account.id, subscriptionPayload)] : []),
          ]);
        }
      } else {
        const payload: CreateAccountPayload = {
          company_name: companyName.trim(),
          primary_phone: primaryPhone.trim() || undefined,
          status,
          max_users_limit: superAdmin && !planMode && maxUsersLimit.trim() ? Number(maxUsersLimit) : undefined,
          module_assignment: planMode ? undefined : moduleAssignment,
          // 3-Tier Hierarchy (Phase 3 UI) — Super Admin only; see the
          // accountType/parentAgentId state declarations above.
          account_type: superAdmin ? accountType : undefined,
          agent_id: superAdmin && accountType === 'client' && parentAgentId ? Number(parentAgentId) : undefined,
          // "Module & Feature Access" now renders during Create too —
          // whatever Core Common / suite selection the Super Admin left
          // it in (default: the 4 Core Common items) ships with the
          // account atomically instead of requiring a follow-up PATCH.
          allowed_modules: allowedModules ?? undefined,
          admin_name: adminName.trim(),
          admin_email: adminEmail.trim(),
          admin_phone: adminPhone.trim() || undefined,
          admin_password: adminPassword,
          ...(planMode && selectedPlan
            ? {
                plan_key: selectedPlan.key,
                ...(superAdmin ? { plan_total: Number(planTotal) } : {}),
                payment_method: payMethod,
                transaction_id: txnId.trim() || undefined,
                starts_at: startsAt,
              }
            : {
                engine_type: engineType,
                billing_model: billingModel,
                rate_per_message: billingModel === 'per_message' ? Number(ratePerMessage) : undefined,
                total_allocated_messages: billingModel === 'unlimited' ? undefined : Number(totalAllocated),
                price_paid: Number(pricePaid),
                payment_mode: paymentMode,
                starts_at: startsAt,
                expires_at: expiresAt,
              }),
        };
        await accountService.create(payload);
      }
      onSaved();
    } catch (err) {
      setFormError(extractErrorMessage(err, 'Failed to save the account. Please check the form and try again.'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const isModuleEnabled = (module: AccountModule) => allowedModules === null || allowedModules.includes(module);

  /**
   * Commits a computed next `allowed_modules` array. Edit mode fires the
   * existing immediate PATCH ("dynamically start/stop"); create mode is
   * purely local (no account id exists yet to PATCH against) — the
   * array rides on CreateAccountPayload.allowed_modules at submit.
   */
  const commitModules = async (next: AccountModule[]) => {
    if (isEditMode && account) {
      setModulesError(null);
      setModulesSaved(false);
      try {
        const updated = await accountService.updatePermissions(account.id, { allowed_modules: next });
        setAllowedModules(updated.allowed_modules);
        setModulesSaved(true);
      } catch (err) {
        setModulesError(extractErrorMessage(err, 'Could not update this module. Please try again.'));
      }
      return;
    }
    setAllowedModules(next);
  };

  const toggleModule = async (module: AccountModule) => {
    // null ("all enabled") expands to the full list on first toggle, so
    // unchecking one module never silently re-enables the rest.
    const current = allowedModules ?? [...ACCOUNT_MODULES];
    const next = current.includes(module) ? current.filter((m) => m !== module) : [...current, module];
    setModulesBusy(module);
    await commitModules(next);
    setModulesBusy(null);
  };

  /**
   * Master Category checkbox for a suite (WhatsApp / Social). The
   * master's own checked/indeterminate state is DERIVED in
   * ModulePermissionMatrix.tsx's CategoryBox (checked = every child
   * enabled, indeterminate = some-but-not-all) rather than stored
   * separately, so it can never drift out of sync with the individual
   * rows — per spec: "Unchecking any child
   * route sets the Master Header to unchecked/indeterminate state."
   * This handler only ever adds/removes the specific slugs in
   * `suiteModules`, exactly like toggleModule does for one slug — every
   * other slug (the other suite, Core Common, or an unmanaged slug like
   * 'notifications'/'developer_api') is left untouched.
   */
  const toggleSuite = async (suiteModules: AccountModule[], enableAll: boolean) => {
    const current = allowedModules ?? [...ACCOUNT_MODULES];
    const next = enableAll
      ? [...new Set([...current, ...suiteModules])]
      : current.filter((m) => !suiteModules.includes(m));
    setModulesBulkBusy(true);
    await commitModules(next);
    setModulesBulkBusy(false);
  };

  const MANAGED_CHECKLIST_MODULES: AccountModule[] = [...CORE_COMMON_MODULES, ...WHATSAPP_SUITE_MODULES, ...SOCIAL_SUITE_MODULES];

  /**
   * Quick Plan preset buttons (top of modal). Each preset is an
   * absolute assignment of the MANAGED slugs (Core Common + both
   * suites) — not an incremental toggle — so it always includes Core
   * Common (Core Common can never be fully cleared by a preset) and
   * explicitly clears whichever suite it doesn't name, rather than
   * leaving previously-checked rows in an inconsistent state. Any slug
   * this checklist doesn't manage ('notifications', 'developer_api') is
   * preserved exactly as-is, same as toggleModule/toggleSuite.
   */
  const applyPreset = async (modules: AccountModule[]) => {
    const current = allowedModules ?? [...ACCOUNT_MODULES];
    const unmanaged = current.filter((m) => !MANAGED_CHECKLIST_MODULES.includes(m));
    const next = [...new Set([...unmanaged, ...modules])];
    setModulesBulkBusy(true);
    await commitModules(next);
    setModulesBulkBusy(false);
  };

  const applyWhatsappPlan = () => applyPreset([...CORE_COMMON_MODULES, ...WHATSAPP_SUITE_MODULES]);
  const applySocialPlan = () => applyPreset([...CORE_COMMON_MODULES, ...SOCIAL_SUITE_MODULES]);
  const applyFullEnterprisePlan = () => applyPreset(MANAGED_CHECKLIST_MODULES);

  /**
   * [Bug fix, disclosed]: the Quick Plan preset buttons' "selected" blue
   * highlight was previously a class hardcoded onto the Full Enterprise
   * Plan button in JSX, unconditionally, regardless of which preset (if
   * any) actually matched the current module selection — clicking
   * WhatsApp Plan or Social Media Plan correctly called applyPreset()
   * and correctly updated allowedModules/the checkboxes below (verified
   * by reading commitModules()/isModuleEnabled()), but the highlight
   * itself was never wired to any state, so it visually never moved off
   * Full Enterprise Plan. isPresetActive() below does an EXACT match — a
   * preset's own managed modules must all be enabled AND every other
   * managed module (i.e. the suite it doesn't include) must be disabled
   * — so a custom/mixed selection that happens to be a superset of one
   * preset is correctly shown as unhighlighted (none of the three) here,
   * not misattributed to that preset.
   */
  const isPresetActive = (presetModules: AccountModule[]) =>
    MANAGED_CHECKLIST_MODULES.every((module) =>
      presetModules.includes(module) ? isModuleEnabled(module) : !isModuleEnabled(module),
    );

  const isWhatsappPlanActive = isPresetActive([...CORE_COMMON_MODULES, ...WHATSAPP_SUITE_MODULES]);
  const isSocialPlanActive = isPresetActive([...CORE_COMMON_MODULES, ...SOCIAL_SUITE_MODULES]);
  const isFullEnterprisePlanActive = isPresetActive(MANAGED_CHECKLIST_MODULES);

  const PRESET_BUTTON_ACTIVE_CLASS =
    'rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-800 transition hover:bg-emerald-100 disabled:opacity-60';
  const PRESET_BUTTON_INACTIVE_CLASS =
    'rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700 transition hover:bg-slate-50 disabled:opacity-60';

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
      <div className="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-xl bg-white shadow-xl">
        <div className="flex items-center justify-between border-b border-slate-200 px-6 py-4">
          <h2 className="text-lg font-semibold text-slate-900">
            {isEditMode ? `Edit ${account?.company_name}` : 'Create New Client & Admin'}
          </h2>
          <button
            onClick={onClose}
            className="rounded-md p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600"
            aria-label="Close"
          >
            <X className="h-5 w-5" />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="space-y-8 px-6 py-6" noValidate>
          {formError && (
            <DismissibleAlert
              role="alert"
              className="flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"
            >
              <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" />
              <span>{formError}</span>
            </DismissibleAlert>
          )}

          {/* Section 1 — Client Organization Details (Account model; no password field lives here — see AccountController::store()'s docblock and this refactor's audit report). */}
          <section>
            <div className="flex items-center gap-2 text-sm font-semibold text-slate-900">
              <Building2 className="h-4 w-4 text-emerald-700" />
              Client Organization Details
            </div>
            <div className="mt-4 grid grid-cols-1 items-start gap-4 sm:grid-cols-2">
              <Field label="Organization Name" required>
                <input
                  value={companyName}
                  onChange={(e) => setCompanyName(e.target.value)}
                  className={inputClass}
                  placeholder="Acme Textiles Pvt. Ltd."
                />
              </Field>
              <Field label="Primary Phone" required hint="Lead alerts and notices go to this number.">
                <input
                  value={primaryPhone}
                  onChange={(e) => setPrimaryPhone(e.target.value)}
                  className={inputClass}
                  placeholder="+91 98765 43210"
                  type="tel"
                  aria-label="Primary Phone"
                />
              </Field>
              {/* 2026-12-02 — Status, Account Type and Parent Agent share one row (no half-empty rows). */}
              <div className={`grid grid-cols-1 items-start gap-4 sm:col-span-2 ${superAdmin ? (accountType === 'client' ? 'sm:grid-cols-3' : 'sm:grid-cols-2') : 'sm:grid-cols-2'}`}>
              <Field label="Status">
                <select value={status} onChange={(e) => setStatus(e.target.value as AccountStatus)} className={inputClass}>
                  <option value="active">Active</option>
                  <option value="suspended">Suspended</option>
                  <option value="expired">Expired</option>
                </select>
              </Field>
              {/* 3-Tier Hierarchy & Agent-Client Scope Engine — Existing-
                  Account Conversion widened this from create-mode-only to
                  both modes: AccountController::update() now accepts
                  account_type/agent_id too (Super-Admin-only, same as
                  create). */}
              {superAdmin && (
                <>
                  <Field
                    label="Account Type"
                    hint={
                      isEditMode
                        ? accountType === 'agent'
                          ? 'Can go back to Client only once it has no sub-clients.'
                          : 'Agent = a reseller with its own sub-clients.'
                        : 'Agent = a reseller with its own sub-clients.'
                    }
                  >
                    <select
                      value={accountType}
                      onChange={(e) => {
                        const next = e.target.value as AccountType;
                        setAccountType(next === 'agent' ? 'agent' : 'client');
                        if (isEditMode) {
                          // Existing-Account Conversion — edit mode never
                          // touches allowedModules here (that stays
                          // whatever it already was; the Reseller Default
                          // Module Preset below is create-mode only, since
                          // an existing account already has a real,
                          // possibly deliberately-customized checklist
                          // that converting its type shouldn't clobber).
                          if (next === 'agent') setParentAgentId('');
                          return;
                        }
                        if (next === 'agent') {
                          setParentAgentId('');
                          // Reseller Default Module Preset — an Agent
                          // needs working WhatsApp features itself before
                          // it can delegate any of them down to a
                          // Sub-Client (RouteMasterController::tree()'s
                          // is_agent_assignable filtering intersects
                          // against THIS account's own effectiveModules()),
                          // so default a new Agent to Core Common +
                          // WhatsApp Suite instead of leaving it at the
                          // Client-only 4-module bare minimum. Local state
                          // only (commitModules no-ops to setAllowedModules
                          // in create mode) — Super Admin can still edit
                          // every checkbox before submitting.
                          setAllowedModules([...CORE_COMMON_MODULES, ...WHATSAPP_SUITE_MODULES]);
                        } else {
                          setAllowedModules([...CORE_COMMON_MODULES]);
                        }
                      }}
                      className={inputClass}
                    >
                      <option value="client">Client</option>
                      <option value="agent">Agent (Reseller)</option>
                    </select>
                  </Field>
                  {accountType === 'client' && (
                    <Field label="Parent Agent" hint="Leave empty for a direct client.">
                      <select
                        value={parentAgentId}
                        onChange={(e) => setParentAgentId(e.target.value)}
                        className={inputClass}
                      >
                        <option value="">None (direct client)</option>
                        {agents
                          // Existing-Account Conversion — an account being
                          // demoted from Agent to Client can't be its own
                          // parent; it may still appear in this fetched
                          // list (it WAS an Agent when listAgents() ran).
                          .filter((agent) => !isEditMode || agent.id !== account?.id)
                          .map((agent) => (
                            <option key={agent.id} value={agent.id}>
                              {agent.company_name}
                            </option>
                          ))}
                      </select>
                      {agentsError && <p className="mt-1 text-xs text-red-600">{agentsError}</p>}
                    </Field>
                  )}
                </>
              )}
              </div>
              {/* 2026-10-18: a client on a plan gets its Dashboard widgets and seats from the plan -- not asked. */}
              {!planDecidesModules && (
              <Field label="Module Assignment" required hint="Which widget set this client's Dashboard shows.">
                <select
                  value={moduleAssignment}
                  onChange={(e) => setModuleAssignment(e.target.value as ModuleAssignment)}
                  className={inputClass}
                >
                  {MODULE_ASSIGNMENTS.map((m) => (
                    <option key={m} value={m}>
                      {MODULE_ASSIGNMENT_LABELS[m]}
                    </option>
                  ))}
                </select>
              </Field>
              )}
              {superAdmin && !planDecidesModules && (
                <Field label="Max Users Limit" hint="Total users allowed on this account, owner included. Leave blank to follow the plan.">
                  <input
                    type="number"
                    min="1"
                    value={maxUsersLimit}
                    onChange={(e) => setMaxUsersLimit(e.target.value)}
                    className={inputClass}
                    placeholder="From the plan"
                  />
                </Field>
              )}
            </div>
          </section>

          {/* Section 2 — Primary Client Admin Credentials (User model; create mode only — see the !isEditMode note below). */}
          {!isEditMode ? (
            <section>
              <div className="flex items-center gap-2 text-sm font-semibold text-slate-900">
                <UserPlus className="h-4 w-4 text-emerald-700" />
                Primary Client Admin Credentials
              </div>
              <div className="mt-4 grid grid-cols-1 items-start gap-4 sm:grid-cols-2">
                <Field label="Full Name" required>
                  <input
                    value={adminName}
                    onChange={(e) => setAdminName(e.target.value)}
                    className={inputClass}
                    placeholder="Jane Doe"
                  />
                </Field>
                <Field label="Official Email" required>
                  <input
                    type="email"
                    value={adminEmail}
                    onChange={(e) => setAdminEmail(e.target.value)}
                    className={inputClass}
                    placeholder="jane@acme.com"
                  />
                </Field>
                <Field label="Phone Number" required>
                  <input
                    value={adminPhone}
                    onChange={(e) => setAdminPhone(e.target.value)}
                    className={inputClass}
                    placeholder="+91 98765 43210"
                    type="tel"
                    aria-label="Admin Phone Number"
                  />
                </Field>
                <Field label="Password" required hint="At least 8 characters">
                  <div className="mt-1.5 flex gap-2">
                    <div className="relative flex-1">
                      <input
                        type={showAdminPassword ? 'text' : 'password'}
                        value={adminPassword}
                        onChange={(e) => setAdminPassword(e.target.value)}
                        className={`${inputClass} mt-0 pr-9`}
                        placeholder="••••••••"
                      />
                      <button
                        type="button"
                        onClick={() => setShowAdminPassword((v) => !v)}
                        className="absolute inset-y-0 right-0 flex items-center px-2.5 text-slate-400 hover:text-slate-600"
                        aria-label={showAdminPassword ? 'Hide password' : 'Show password'}
                      >
                        {showAdminPassword ? <EyeOff className="h-4 w-4" /> : <Eye className="h-4 w-4" />}
                      </button>
                    </div>
                    <button
                      type="button"
                      onClick={() => {
                        setAdminPassword(generatePassword());
                        setShowAdminPassword(true);
                      }}
                      className="flex items-center gap-1.5 whitespace-nowrap rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                    >
                      <RefreshCw className="h-3.5 w-3.5" />
                      Auto-Generate
                    </button>
                  </div>
                </Field>
              </div>
            </section>
          ) : (
            <p className="flex items-center gap-1.5 text-xs text-slate-400">
              <UserPlus className="h-3.5 w-3.5" />
              Admin user details are set at creation and aren't edited here.
            </p>
          )}

          {/* Section 2.5 — White-Label Branding (Final Phase; edit mode only — SocialReportController attaches these to the PDF report). */}
          {isEditMode && account && (
            <section>
              <div className="flex items-center gap-2 text-sm font-semibold text-slate-900">
                <ImageIcon className="h-4 w-4 text-emerald-700" />
                White-Label Branding
              </div>
              <p className="mt-1 text-xs text-slate-500">
                Applied to this client's monthly Social Report PDF (Company Name is already used from above).
              </p>
              <div className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                <Field label="Logo URL" hint="Publicly reachable image URL — shown as a text line in the PDF for now.">
                  <input
                    value={logoUrl}
                    onChange={(e) => setLogoUrl(e.target.value)}
                    className={inputClass}
                    placeholder="https://cdn.example.com/logo.png"
                  />
                </Field>
                <Field label="Brand Accent Color" hint="6-digit hex, no # (e.g. 4F46E5). Defaults to the platform indigo if left blank.">
                  <input
                    value={brandAccentColor}
                    onChange={(e) => setBrandAccentColor(e.target.value.replace(/^#/, ''))}
                    className={inputClass}
                    placeholder="4F46E5"
                    maxLength={6}
                  />
                </Field>
              </div>
            </section>
          )}

          {/* Section 3 — Subscription & Engine Config */}
          <section>
            <div className="flex items-center gap-2 text-sm font-semibold text-slate-900">
              <IndianRupee className="h-4 w-4 text-emerald-700" />
              Subscription &amp; Engine Config
            </div>

            {(!isEditMode || canChangePlan) && (
              <div className="mt-4 space-y-4">
                <Field
                  label={isEditMode ? 'Change plan' : 'Plan'}
                  required={!isEditMode}
                  hint={
                    isEditMode
                      ? 'Pick a plan to switch this client now: an invoice is issued and recorded as paid, and the plan’s features, term and quota apply at once.'
                      : superAdmin
                        ? 'The client gets this plan exactly as if it had paid for it: invoice, features and term. Choose Custom for special terms.'
                        : 'Your client gets this plan exactly as if it had paid for it: invoice, features and term.'
                  }
                >
                  <select
                    value={planKey}
                    onChange={(e) => applyPlan(e.target.value)}
                    className={inputClass}
                    disabled={planOptions === null}
                    aria-label={isEditMode ? 'Change plan' : 'Plan'}
                  >
                    {planOptions === null && <option value="">Loading plans…</option>}
                    {isEditMode && planOptions !== null && <option value="">Keep current plan</option>}
                    {!isEditMode && planOptions?.length === 0 && !superAdmin && <option value="">No plans available</option>}
                    {planOptions?.map((p) => (
                      <option key={p.key} value={p.key}>
                        {p.label} — ₹{p.total_amount.toLocaleString('en-IN')} / {p.duration_days} days
                      </option>
                    ))}
                    {!isEditMode && superAdmin && <option value="custom">Custom (manual terms, no plan)</option>}
                  </select>
                </Field>
                {plansError && <p className="text-xs text-red-600">{plansError}</p>}

                {(planMode || editPlanChange) && selectedPlan && (
                  <>
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50/60 p-4" data-testid="plan-summary">
                      <div className="flex flex-wrap items-center gap-2 text-sm">
                        <span className="font-semibold text-slate-900">{selectedPlan.label}</span>
                        <span className="rounded-full bg-white px-2 py-0.5 text-xs font-medium text-emerald-800 ring-1 ring-emerald-200">
                          {selectedPlan.engine_type === 'meta' ? 'Meta Cloud API' : selectedPlan.engine_type === 'none' ? 'No WhatsApp' : 'QR (Baileys)'}
                        </span>
                        <span className="rounded-full bg-white px-2 py-0.5 text-xs font-medium text-slate-700 ring-1 ring-slate-200">
                          {planMessagesLabel(selectedPlan)}
                        </span>
                        <span className="rounded-full bg-white px-2 py-0.5 text-xs font-medium text-slate-700 ring-1 ring-slate-200">
                          {selectedPlan.duration_days} days
                        </span>
                      </div>
                      {selectedPlan.capabilities.length > 0 && (
                        <p className="mt-2 text-xs text-slate-600">
                          <span className="font-semibold">Features:</span> {selectedPlan.capabilities.map((c) => c.label).join(', ')}
                        </p>
                      )}
                      {planAddOns(selectedPlan).length > 0 && (
                        <p className="mt-1 text-xs text-slate-600" data-testid="plan-addons">
                          <span className="font-semibold">Add-ons (paid, from Add-ons):</span> {planAddOns(selectedPlan).join(', ')}
                        </p>
                      )}
                      {selectedPlan.limits && (
                        <p className="mt-1 text-xs text-slate-600" data-testid="plan-limits">
                          <span className="font-semibold">Limits:</span>{' '}
                          {(Object.keys(selectedPlan.limits) as (keyof PlanLimits)[])
                            .map((k) => describePlanLimit(k, selectedPlan.limits![k]))
                            .filter(Boolean)
                            .join(' · ') || 'No limits'}
                        </p>
                      )}
                      <p className="mt-1 text-xs text-slate-500">
                        Plan price ₹{selectedPlan.total_amount.toLocaleString('en-IN')}
                        {planEndsOn ? ` · runs until ${planEndsOn}` : ''}
                      </p>
                    </div>

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                      {superAdmin ? (
                        <Field label="Amount paid" required hint="Pre-filled from the plan. Change it for a discount.">
                          <input
                            type="number"
                            step="0.01"
                            min="0"
                            value={planTotal}
                            onChange={(e) => setPlanTotal(e.target.value)}
                            className={inputClass}
                            aria-label="Amount paid"
                          />
                        </Field>
                      ) : (
                        <Field label="Amount to collect" hint="The plan price. Ask the Super Admin for a discount.">
                          <p className="py-2 text-sm font-semibold text-slate-900" aria-label="Amount to collect">
                            ₹{selectedPlan.total_amount.toLocaleString('en-IN')}
                          </p>
                        </Field>
                      )}
                      <Field label="Payment method" required>
                        <select
                          value={payMethod}
                          onChange={(e) => setPayMethod(e.target.value as ManualPaymentMethod)}
                          className={inputClass}
                          aria-label="Payment method"
                        >
                          {MANUAL_PAYMENT_METHODS.map((m) => (
                            <option key={m} value={m}>{MANUAL_PAYMENT_METHOD_LABELS[m]}</option>
                          ))}
                        </select>
                      </Field>
                      <Field label="Receipt / transaction ID" hint="Optional — one is generated when left blank.">
                        <input value={txnId} onChange={(e) => setTxnId(e.target.value)} className={inputClass} placeholder="UPI ref, cheque no., receipt no." aria-label="Receipt / transaction ID" />
                      </Field>
                      <Field label="Plan starts on" required hint="Up to 30 days before or after today.">
                        <input
                          type="date"
                          value={isEditMode ? changeStartsAt : startsAt}
                          onChange={(e) => (isEditMode ? setChangeStartsAt(e.target.value) : setStartsAt(e.target.value))}
                          className={inputClass}
                          aria-label="Plan starts on"
                        />
                      </Field>
                    </div>
                  </>
                )}
              </div>
            )}

            {isEditMode && !superAdmin && !editPlanChange && (
              <p className="mt-3 text-sm text-slate-500" data-testid="subscription-readonly-note">
                The subscription follows the client&apos;s plan. Renew, upgrade or record a payment from Billing.
              </p>
            )}

            {((isEditMode && superAdmin && !editPlanChange) || planKey === 'custom') && (
            <>
            <div className="mt-4">
              <label className="block text-sm font-medium text-slate-700">Engine</label>
              <div className="mt-1.5 grid grid-cols-2 gap-3">
                <EngineOption
                  active={engineType === 'qr'}
                  onClick={() => setEngineType('qr')}
                  icon={<QrCode className="h-4 w-4" />}
                  label="QR (Baileys)"
                  description="Unofficial, browser-session based"
                />
                <EngineOption
                  active={engineType === 'meta'}
                  onClick={() => setEngineType('meta')}
                  icon={<Globe2 className="h-4 w-4" />}
                  label="Meta Cloud API"
                  description="Official WhatsApp Business Platform"
                />
              </div>
            </div>

            <div className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
              <Field label="Billing Model" required>
                <select
                  value={billingModel}
                  onChange={(e) => setBillingModel(e.target.value as BillingModel)}
                  className={inputClass}
                >
                  <option value="flat_quota">Flat Quota</option>
                  <option value="per_message">Per Message Rate</option>
                  <option value="unlimited">Unlimited</option>
                </select>
              </Field>

              {billingModel === 'per_message' && (
                <Field label="Custom Rate (INR / message)" required>
                  <input
                    type="number"
                    step="0.0001"
                    min="0"
                    value={ratePerMessage}
                    onChange={(e) => setRatePerMessage(e.target.value)}
                    className={inputClass}
                    placeholder="0.2000"
                  />
                </Field>
              )}

              {billingModel === 'flat_quota' && (
                <Field label="Total Allocated Messages" required>
                  <input
                    type="number"
                    min="1"
                    value={totalAllocated}
                    onChange={(e) => setTotalAllocated(e.target.value)}
                    className={inputClass}
                    placeholder="5000"
                  />
                </Field>
              )}

              {billingModel === 'per_message' && (
                <Field
                  label="Total Allocated Messages"
                  required
                  hint={
                    ratePerMessage && pricePaid && Number(ratePerMessage) > 0
                      ? `Auto-calculated: ₹${pricePaid} ÷ ₹${ratePerMessage}/msg, rounded down.`
                      : 'Auto-calculated from Price Paid ÷ Custom Rate once both are set.'
                  }
                >
                  <input
                    type="number"
                    value={totalAllocated}
                    readOnly
                    disabled
                    className={`${inputClass} cursor-not-allowed bg-slate-50 text-slate-500`}
                  />
                </Field>
              )}

              <Field label="Price Paid (INR)" required>
                <input
                  type="number"
                  step="0.01"
                  min="0"
                  value={pricePaid}
                  onChange={(e) => setPricePaid(e.target.value)}
                  className={inputClass}
                  placeholder="4999"
                />
              </Field>

              <Field label="Payment Mode" required>
                <select
                  value={paymentMode}
                  onChange={(e) => setPaymentMode(e.target.value as PaymentMode)}
                  className={inputClass}
                >
                  <option value="cash">Cash</option>
                  <option value="razorpay">Razorpay</option>
                  <option value="phonepe">PhonePe</option>
                </select>
              </Field>

              <Field label="Starts At" required>
                <input type="date" value={startsAt} onChange={(e) => setStartsAt(e.target.value)} className={inputClass} />
              </Field>
              <Field label="Expires At" required>
                <input type="date" value={expiresAt} onChange={(e) => setExpiresAt(e.target.value)} className={inputClass} />
              </Field>
            </div>
            </>
            )}
          </section>

          {/* Section 4 — "Module & Feature Access": Core Common baseline +
              WhatsApp Suite + Social Suite, each with a Master Category
              checkbox, plus Quick Plan presets. Renders in BOTH modes now
              (previously edit-mode only) — see commitModules' docblock
              above for how the two modes differ. */}
          {planDecidesModules ? (
            <PlanModulesSection
              modules={planMode ? (selectedPlan?.modules ?? []) : planEffectiveModules}
              switchedOff={isEditMode && allowedModules != null}
              busy={modulesBulkBusy}
              onClearSwitchOffs={() => void clearSwitchOffs()}
              error={modulesError}
            />
          ) : (
          <section>
            <div className="flex items-center gap-2 text-sm font-semibold text-slate-900">
              <ShieldCheck className="h-4 w-4 text-emerald-700" />
              Module &amp; Feature Access
            </div>
            <p className="mt-1 text-xs text-slate-500">
              {isEditMode
                ? 'Start or stop what this client can use. Changes apply immediately.'
                : 'Core features are included for every client. Pick a Quick Plan preset or build a custom mix below.'}
            </p>

            {/* Requirement 2 — Agent Module Delegation UI Matrix. Only
                a real Agent viewer sees this; Super Admin (canDelegateModule
                always true) never does. */}
            {isAgentViewer && (
              <div
                role="note"
                className="mt-3 flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800"
              >
                <AlertCircle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                <span>Inherited limit: You can only grant modules enabled on your own agent plan.</span>
              </div>
            )}

            {modulesError && (
              <DismissibleAlert
                role="alert"
                className="mt-3 flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"
              >
                <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" />
                <span>{modulesError}</span>
              </DismissibleAlert>
            )}

            {/* Quick Plan Preset Buttons */}
            <div className="mt-3 flex flex-wrap items-center gap-2">
              <button
                type="button"
                onClick={() => void applyWhatsappPlan()}
                disabled={modulesBulkBusy}
                className={isWhatsappPlanActive ? PRESET_BUTTON_ACTIVE_CLASS : PRESET_BUTTON_INACTIVE_CLASS}
              >
                WhatsApp Plan
              </button>
              <button
                type="button"
                onClick={() => void applySocialPlan()}
                disabled={modulesBulkBusy}
                className={isSocialPlanActive ? PRESET_BUTTON_ACTIVE_CLASS : PRESET_BUTTON_INACTIVE_CLASS}
              >
                Social Media Plan
              </button>
              <button
                type="button"
                onClick={() => void applyFullEnterprisePlan()}
                disabled={modulesBulkBusy}
                className={isFullEnterprisePlanActive ? PRESET_BUTTON_ACTIVE_CLASS : PRESET_BUTTON_INACTIVE_CLASS}
              >
                Full Enterprise Plan
              </button>
              {modulesBulkBusy && <Loader2 className="h-4 w-4 animate-spin text-slate-400" />}
            </div>

            {/* BUILD: Fully Dynamic Categorized Route Master & Nested
                Permission Matrix UI — replaces the old hardcoded
                "Core Common Features" block + two <SuiteSection/> calls
                (WhatsApp/Social) with one dynamic component driven by
                GET /api/admin/permissions-tree. DISCLOSED UI CHANGE: the
                former Core Common block had no "Select all" checkbox
                (it was the shared baseline, not a toggleable suite);
                every category from the Route Master now gets one,
                per this feature's explicit spec ("render each group...
                with header, category icon, and Select All checkbox").
                See ModulePermissionMatrix.tsx's docblock for the full
                scope boundary. */}
            <ModulePermissionMatrix
              isModuleEnabled={(key) => isModuleEnabled(key as AccountModule)}
              canDelegateModule={(key) => canDelegateModule(key as AccountModule)}
              busyKey={modulesBusy}
              bulkBusy={modulesBulkBusy}
              onToggleModule={(key) => void toggleModule(key as AccountModule)}
              onToggleSuite={(routes, enableAll) =>
                void toggleSuite(
                  (enableAll ? routes.filter((route) => canDelegateModule(route.permission_key as AccountModule)) : routes).map(
                    (route) => route.permission_key as AccountModule,
                  ),
                  enableAll,
                )
              }
            />

            {modulesSaved && !modulesBusy && !modulesBulkBusy && !modulesError && (
              <p className="mt-2 flex items-center gap-1.5 text-xs text-emerald-600">
                <CheckCircle2 className="h-3.5 w-3.5" />
                Saved.
              </p>
            )}
          </section>
          )}

          <div className="flex items-center justify-end gap-3 border-t border-slate-200 pt-4">
            <button
              type="button"
              onClick={onClose}
              className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={isSubmitting}
              className="flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-70"
            >
              {isSubmitting && <Loader2 className="h-4 w-4 animate-spin" />}
              {isEditMode ? 'Save Changes' : 'Create Client'}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}

function Field({
  label,
  required,
  hint,
  children,
}: {
  label: string;
  required?: boolean;
  hint?: string;
  children: ReactNode;
}) {
  return (
    <div>
      <label className="block text-sm font-medium text-slate-700">
        {label} {required && <span className="text-red-500">*</span>}
      </label>
      {children}
      {hint && <p className="mt-1 text-xs text-slate-400">{hint}</p>}
    </div>
  );
}

function EngineOption({
  active,
  onClick,
  icon,
  label,
  description,
}: {
  active: boolean;
  onClick: () => void;
  icon: ReactNode;
  label: string;
  description: string;
}) {
  return (
    <button
      type="button"
      onClick={onClick}
      className={`flex items-start gap-3 rounded-lg border px-3 py-2.5 text-left transition ${
        active ? 'border-emerald-500 bg-emerald-50 ring-1 ring-emerald-500' : 'border-slate-300 hover:bg-slate-50'
      }`}
    >
      <span className={`mt-0.5 ${active ? 'text-emerald-700' : 'text-slate-400'}`}>{icon}</span>
      <span>
        <span className={`block text-sm font-medium ${active ? 'text-emerald-950' : 'text-slate-900'}`}>{label}</span>
        <span className="block text-xs text-slate-500">{description}</span>
      </span>
    </button>
  );
}

/** Read-only list of the menu modules a plan opens (plan restructure, 2026-10-15). */
function PlanModulesSection({
  modules,
  switchedOff,
  busy,
  onClearSwitchOffs,
  error,
}: {
  modules: AccountModule[];
  switchedOff: boolean;
  busy: boolean;
  onClearSwitchOffs: () => void;
  error: string | null;
}) {
  return (
    <section data-testid="plan-modules">
      <div className="flex items-center gap-2 text-sm font-semibold text-slate-900">
        <ShieldCheck className="h-4 w-4 text-emerald-700" />
        Modules from the plan
      </div>
      <p className="mt-1 text-xs text-slate-500">
        The plan decides which features this client gets. Change the plan (or build a custom plan) to change them.
      </p>
      <div className="mt-3 flex flex-wrap gap-1.5">
        {modules.length === 0 ? (
          <span className="text-xs text-slate-400">Choose a plan to see its modules.</span>
        ) : (
          <>
            {modules.map((m) => (
              <span key={m} className="rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-800 ring-1 ring-inset ring-emerald-600/20">
                {/* lead_crm opens the whole CRM (leads, pipeline, quotations, invoices, payments). */}
                {m === 'lead_crm' ? 'CRM' : (ACCOUNT_MODULE_LABELS[m] ?? m)}
              </span>
            ))}
            {/* Every user has Help & Support (raise and follow complaints), whatever the plan (2026-10-18). */}
            <span className="rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-800 ring-1 ring-inset ring-emerald-600/20">Help &amp; Support</span>
          </>
        )}
      </div>
      {switchedOff && (
        <div role="note" className="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
          <span>Some of this plan's modules are switched off for this client (an older module list).</span>
          <button
            type="button"
            onClick={onClearSwitchOffs}
            disabled={busy}
            className="rounded-md border border-amber-300 bg-white px-2.5 py-1 font-medium text-amber-800 hover:bg-amber-100 disabled:opacity-50"
          >
            {busy ? 'Updating…' : 'Give every plan module'}
          </button>
        </div>
      )}
      {error && <p className="mt-2 text-xs text-red-600">{error}</p>}
    </section>
  );
}
