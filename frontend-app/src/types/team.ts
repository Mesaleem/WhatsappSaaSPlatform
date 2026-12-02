/**
 * UI overhaul — Team Users page type definitions. Mirrors
 * TeamController's JSON shape.
 */

import type { Role } from './auth';

export interface TeamUser {
  id: number;
  account_id: number;
  name: string;
  email: string;
  phone_number: string | null;
  is_active: boolean;
  /** Only id/name are selected server-side. Multi-Role Assignment — already a full array (unaffected by that refactor; only the WRITE side, role_name -> role_names, changed). */
  roles: Array<Pick<Role, 'id' | 'name'> & { label?: string | null; account_id?: number | null }>;
  created_at: string;
  /**
   * Super Admin Multi-Tenant Scoping: present ONLY in the cross-tenant
   * ('global') response — TeamController::index() eager-loads
   * account:id,company_name only on that branch, so the tenant-scoped
   * response never carries this field.
   */
  account?: { id: number; company_name: string } | null;
}

/** GET /api/team/users response. 'account' = one tenant (unchanged shape); 'global' = every tenant, Super Admin only (see TeamController::index()). */
export type TeamUsersScope = 'account' | 'global';

/**
 * POST /api/team/users. Multi-Role Assignment — role_name (string)
 * replaced with role_names (string[], min 1); TeamController::store()
 * already passes this straight to Spatie's assignRole(), which accepts
 * an array natively.
 */
export interface InviteTeamUserPayload {
  name: string;
  email: string;
  phone_number?: string | null;
  password: string;
  role_names: string[];
}

/** PATCH /api/team/users/{id} — Client Management & Team Users refactor: Edit User (no password/is_active). Multi-Role Assignment — see InviteTeamUserPayload. */
export interface UpdateTeamUserPayload {
  name: string;
  email: string;
  phone_number?: string | null;
  role_names: string[];
}

export interface AssignableRole {
  id: number;
  name: string;
  /** 2026-12-02 - what people see (a client role's own name). */
  label?: string;
  description?: string | null;
  /** A role this client made itself (Team → Roles); given on its own. */
  is_custom?: boolean;
}

/** 2026-12-02 - Team → Roles: the View / Create / Edit / Delete matrix. */
export interface RoleMatrixModule {
  key: string;
  label: string;
  group: string;
  actions: Array<{ key: 'view' | 'create' | 'update' | 'delete'; label: string }>;
}

export interface ClientRole {
  id: number;
  name: string;
  label: string;
  description: string | null;
  is_custom: boolean;
  /** "lead_crm.view", ... */
  permissions: string[];
  users_count: number;
  /** Built-in roles only: the role's name ("admin"), whether this client changed it, whether the caller may. */
  built_in_name?: string;
  customized?: boolean;
  editable?: boolean;
}

export interface AccessRolesResponse {
  modules: RoleMatrixModule[];
  roles: ClientRole[];
  built_in: ClientRole[];
  /** The ticks the signed-in person may hand out. */
  can_grant: string[];
  max_roles: number;
}

export interface ClientRolePayload {
  label: string;
  description?: string | null;
  permissions: string[];
}
