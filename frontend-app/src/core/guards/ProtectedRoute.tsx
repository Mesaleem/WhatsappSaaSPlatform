import { Navigate, useLocation } from 'react-router-dom';
import type { ReactNode } from 'react';
import { useAuth } from '../context/AuthContext';
import { useEffectiveHasModule } from '../hooks/useEffectiveHasModule';
import type { AccountModule } from '../../types/account';

interface ProtectedRouteProps {
  children: ReactNode;
  /** Require this permission (checked against the user's flattened permission list). */
  permission?: string;
  /**
   * Require this exact role name (e.g. "Super Admin"). Like `permission`
   * and `module` above, THIS BYPASSES FOR SUPER ADMIN — kept for any
   * future route that wants "this role, or Super Admin acting on its
   * behalf." Use `strictRole` below instead for a route that must be
   * genuinely unreachable by Super Admin.
   */
  role?: string;
  /**
   * Super Admin / Client Admin RBAC boundary refactor — require this
   * EXACT role name and, unlike `role` above, does NOT bypass for Super
   * Admin. Some surfaces (the /team/permissions Granular Permission
   * Matrix) must be truly unreachable by Super Admin, not just absent
   * from the sidebar, per that refactor's spec: "Hide/Remove the
   * Granular Permission Matrix screen from the Super Admin view
   * completely."
   */
  strictRole?: string;
  /**
   * Route Guard Protection — require this Account::MODULES slug to be
   * enabled for the current tenant account (see AuthContext::hasModule).
   * Mirrors AppLayout's `requiresModule` nav-item guard so a disabled
   * module can never be reached by typing its URL directly, even by a
   * role that still holds the matching `permission`. Always passes for
   * Super Admin.
   */
  module?: AccountModule;
  /**
   * Phase 6 CRM Task 8 — require this capability slug to be granted in the
   * user's /auth/me `capabilities` map (AccessControlService::capabilityMap:
   * the account's plan entitlements, Super Admin bypass). Reads the
   * existing map; it is not a new entitlement. UX only — the route's API
   * calls are refused by capability.guard regardless. When the map is
   * absent (an older /auth/me), no denial is invented, the same rule
   * journey/nodeEntitlement.ts uses; the backend still decides.
   */
  capability?: string;
  /**
   * Phase 10 Task 3 — admit a user holding ANY of these permissions (the
   * backend's `permission:a|b` route middleware). Super Admin bypasses, as
   * with `permission`.
   */
  anyPermission?: string[];
}

/**
 * Wraps a route element and enforces, in order:
 *  1. Authentication (redirect -> /login, preserving intended destination)
 *  2. Optional permission / role requirement (redirect -> /unauthorized)
 *
 * Read-Only Subscription Expired Mode: this guard NO LONGER redirects an
 * expired/suspended account to /subscription-expired — every route stays
 * reachable in read-only form (see AuthContext::isReadOnly(), which
 * individual pages use to disable their own mutation controls, and
 * SubscriptionGuardMiddleware, which enforces the same split server-side
 * for POST/PUT/PATCH/DELETE). There is deliberately no `isReadOnly()`
 * check anywhere in this file — a full-screen route lock is exactly the
 * behavior this mode replaces, so this guard's only remaining job is
 * authentication and permission/role gating.
 */
export function ProtectedRoute({ children, permission, role, strictRole, module, capability, anyPermission }: ProtectedRouteProps) {
  const { isAuthenticated, isLoading, user, hasPermission, hasRole, isSuperAdmin } = useAuth();
  // Tenant-aware: respects a Super Admin/Agent's currently selected
  // client instead of always the caller's own account — see this hook's
  // own docblock for why AuthContext.hasModule() alone isn't right here.
  const hasModule = useEffectiveHasModule();
  const location = useLocation();

  if (isLoading) {
    return (
      <div className="flex h-screen w-full items-center justify-center bg-slate-50">
        <div className="h-8 w-8 animate-spin rounded-full border-2 border-slate-300 border-t-emerald-600" />
      </div>
    );
  }

  if (!isAuthenticated || !user) {
    // A visitor opening the site root sees the public website, not the login form.
    if (location.pathname === '/') return <Navigate to="/home" replace />;
    return <Navigate to="/login" state={{ from: location }} replace />;
  }

  const superAdmin = isSuperAdmin();

  if (permission && !superAdmin && !hasPermission(permission)) {
    return <Navigate to="/unauthorized" replace />;
  }

  if (anyPermission && !superAdmin && !anyPermission.some((p) => hasPermission(p))) {
    return <Navigate to="/unauthorized" replace />;
  }

  if (role && !superAdmin && !hasRole(role)) {
    return <Navigate to="/unauthorized" replace />;
  }

  if (strictRole && !hasRole(strictRole)) {
    return <Navigate to="/unauthorized" replace />;
  }

  // 2026-12-02 (owner): a Free Trial client opening a feature its trial does not include goes to Billing to
  // upgrade, instead of an "unauthorized" page.
  const onTrial = !superAdmin && Boolean(user.account?.on_trial);

  if (module && !hasModule(module)) {
    if (onTrial) return <Navigate to={`/billing?upgrade=${encodeURIComponent(location.pathname)}`} replace />;
    return <Navigate to="/unauthorized" state={{ reason: 'module' }} replace />;
  }

  if (capability && !superAdmin && user.capabilities && !user.capabilities[capability]) {
    if (onTrial) return <Navigate to={`/billing?upgrade=${encodeURIComponent(location.pathname)}`} replace />;
    return <Navigate to="/unauthorized" state={{ reason: 'capability' }} replace />;
  }

  return <>{children}</>;
}
