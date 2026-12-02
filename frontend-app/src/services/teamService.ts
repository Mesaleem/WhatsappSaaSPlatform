import axiosInstance from '../core/api/axiosInstance';
import type { AccessRolesResponse, AssignableRole, ClientRole, ClientRolePayload, InviteTeamUserPayload, TeamUser, TeamUsersScope, UpdateTeamUserPayload } from '../types/team';

/**
 * Client-User Mapping — every mutating call below now takes an optional
 * trailing `accountId`. TenantIsolationMiddleware resolves the effective
 * tenant from the request's OWN ?account_id= query param for a Super
 * Admin caller (never from the ambient page-level tenant selector for
 * anyone else — see that middleware's docblock), and axiosInstance's
 * request interceptor already lets a caller-supplied params.account_id
 * override the ambient TenantContext selection for exactly one request
 * (see axiosInstance.ts's own comment anticipating this). So the
 * Create/Edit User modal's own mandatory Client dropdown can target a
 * specific client explicitly, request by request, without needing the
 * user to first change the header's client switcher (and without
 * risking a mismatch between the two). Omit `accountId` to fall back to
 * the ambient selection exactly as before.
 */
function accountParams(accountId?: number) {
  return accountId != null ? { params: { account_id: accountId } } : undefined;
}

const teamService = {
  listUsers() {
    return axiosInstance
      .get<{ data: TeamUser[]; scope: TeamUsersScope }>('/team/users')
      .then((res) => res.data);
  },

  /** One page of the team roster, filtered on the server (2026-12-02: the global roster can be thousands of users). */
  listUsersPage(params: {
    page: number;
    per_page: number;
    search?: string;
    role?: string;
    status?: string;
    client_id?: string;
    from?: string;
    to?: string;
  }) {
    const clean = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v != null));
    return axiosInstance
      .get<{
        data: TeamUser[];
        scope: TeamUsersScope;
        current_page: number;
        last_page: number;
        total: number;
        per_page: number;
        account_total: number | null;
      }>('/team/users', { params: clean })
      .then((res) => res.data);
  },

  inviteUser(payload: InviteTeamUserPayload, accountId?: number) {
    return axiosInstance
      .post<{ message: string; data: TeamUser }>('/team/users', payload, accountParams(accountId))
      .then((res) => res.data);
  },

  updateUser(id: number, payload: UpdateTeamUserPayload, accountId?: number) {
    return axiosInstance
      .patch<{ message: string; data: TeamUser }>(`/team/users/${id}`, payload, accountParams(accountId))
      .then((res) => res.data);
  },

  toggleUser(id: number, accountId?: number) {
    return axiosInstance
      .patch<{ message: string; data: TeamUser }>(`/team/users/${id}/toggle`, undefined, accountParams(accountId))
      .then((res) => res.data);
  },

  removeUser(id: number, accountId?: number) {
    return axiosInstance
      .delete<{ message: string }>(`/team/users/${id}`, accountParams(accountId))
      .then((res) => res.data);
  },

  listAssignableRoles() {
    return axiosInstance.get<{ data: AssignableRole[] }>('/team/roles').then((res) => res.data.data);
  },

  // 2026-12-02 - Team → Roles (access by role only; the per-person permission screen is gone).
  accessRoles() {
    return axiosInstance.get<AccessRolesResponse>('/team/access-roles').then((res) => res.data);
  },
  createRole(payload: ClientRolePayload) {
    return axiosInstance.post<{ message: string; data: ClientRole }>('/team/access-roles', payload).then((res) => res.data);
  },
  updateRole(id: number, payload: ClientRolePayload) {
    return axiosInstance.put<{ message: string; data: ClientRole }>(`/team/access-roles/${id}`, payload).then((res) => res.data);
  },
  deleteRole(id: number) {
    return axiosInstance.delete<{ message: string }>(`/team/access-roles/${id}`).then((res) => res.data);
  },
  /** This client's own version of a built-in role (Admin, User, Sales, Social marketer). */
  updateBuiltInRole(name: string, permissions: string[]) {
    return axiosInstance.put<{ message: string }>(`/team/access-roles/built-in/${encodeURIComponent(name)}`, { permissions }).then((res) => res.data);
  },
  resetBuiltInRole(name: string) {
    return axiosInstance.delete<{ message: string }>(`/team/access-roles/built-in/${encodeURIComponent(name)}`).then((res) => res.data);
  },
};

export default teamService;
