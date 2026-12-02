import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { Loader2, Lock, Pencil, Plus, RotateCcw, ShieldCheck, Trash2, Users, XCircle } from 'lucide-react';
import { PageHeader, PageShell } from '../../components/common/PageShell';
import ConfirmModal from '../../components/common/ConfirmModal';
import DismissibleAlert from '../../components/common/DismissibleAlert';
import { inputClass } from '../../components/common/Card';
import teamService from '../../services/teamService';
import { describeApiError } from '../../utils/apiError';
import type { AccessRolesResponse, ClientRole, RoleMatrixModule } from '../../types/team';

/**
 * 2026-12-02 (owner request) - Team → Roles. A client makes its own roles and ticks, per module, what the role
 * may do (View / Create / Edit / Delete). People get access only through their role; the server enforces the
 * ticks on every request. Built-in roles (Admin, User, Sales, Social marketer) can be changed for this client's
 * own team only ("Customised"), and reset to the default; Admin always keeps Team users & roles.
 */

const ACTION_ORDER = ['view', 'create', 'update', 'delete'] as const;
const ACTION_HEAD: Record<(typeof ACTION_ORDER)[number], string> = { view: 'View', create: 'Create', update: 'Edit', delete: 'Delete' };

function groupModules(modules: RoleMatrixModule[]) {
  const groups: Array<{ group: string; modules: RoleMatrixModule[] }> = [];
  modules.forEach((m) => {
    const g = groups.find((x) => x.group === m.group);
    if (g) g.modules.push(m);
    else groups.push({ group: m.group, modules: [m] });
  });
  return groups;
}

/** The read-only or editable View / Create / Edit / Delete grid. */
export function PermissionMatrixGrid({ modules, value, onChange, grantable, readOnly }: {
  modules: RoleMatrixModule[];
  value: string[];
  onChange?: (next: string[]) => void;
  grantable?: string[];
  readOnly?: boolean;
}) {
  const has = (p: string) => value.includes(p);
  const canTick = (p: string) => !readOnly && (!grantable || grantable.includes(p));

  const toggle = (module: string, action: string) => {
    if (!onChange) return;
    const p = `${module}.${action}`;
    let next = has(p) ? value.filter((x) => x !== p) : [...value, p];
    if (action === 'view' && has(p)) {
      // No view → nothing else in that module.
      next = next.filter((x) => !x.startsWith(`${module}.`));
    } else if (action !== 'view' && !has(p) && !next.includes(`${module}.view`)) {
      next.push(`${module}.view`); // acting on a module needs seeing it
    }
    onChange(next);
  };

  const toggleRow = (m: RoleMatrixModule) => {
    if (!onChange) return;
    const all = m.actions.map((a) => `${m.key}.${a.key}`).filter(canTick);
    const full = all.every(has);
    onChange(full ? value.filter((x) => !x.startsWith(`${m.key}.`)) : Array.from(new Set([...value, ...all])));
  };

  return (
    <div className="overflow-x-auto rounded-lg border border-slate-200">
      <table className="w-full min-w-[560px] text-sm">
        <thead className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
          <tr>
            <th className="px-3 py-2 text-left font-semibold">Module</th>
            {ACTION_ORDER.map((a) => (
              <th key={a} className="w-20 px-2 py-2 text-center font-semibold">{ACTION_HEAD[a]}</th>
            ))}
          </tr>
        </thead>
        <tbody>
          {groupModules(modules).map(({ group, modules: rows }) => (
            <FragmentRows key={group} group={group}>
              {rows.map((m) => (
                <tr key={m.key} className="border-t border-slate-100">
                  <td className="px-3 py-2 text-slate-800">
                    {readOnly ? m.label : (
                      <button type="button" onClick={() => toggleRow(m)} className="text-left hover:text-emerald-700" title="Tick / untick the whole row">
                        {m.label}
                      </button>
                    )}
                  </td>
                  {ACTION_ORDER.map((a) => {
                    const action = m.actions.find((x) => x.key === a);
                    if (!action) return <td key={a} className="px-2 py-2 text-center text-slate-300">—</td>;
                    const p = `${m.key}.${a}`;
                    return (
                      <td key={a} className="px-2 py-2 text-center">
                        <input
                          type="checkbox"
                          checked={has(p)}
                          disabled={!canTick(p)}
                          onChange={() => toggle(m.key, a)}
                          aria-label={`${m.label}: ${action.label}`}
                          title={action.label}
                          className="h-4 w-4 rounded border-slate-300 text-emerald-700 focus:ring-emerald-500 disabled:opacity-50"
                        />
                      </td>
                    );
                  })}
                </tr>
              ))}
            </FragmentRows>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function FragmentRows({ group, children }: { group: string; children: React.ReactNode }) {
  return (
    <>
      <tr className="bg-slate-50/60">
        <td colSpan={5} className="px-3 pt-3 pb-1 text-[11px] font-semibold uppercase tracking-wide text-slate-500">{group}</td>
      </tr>
      {children}
    </>
  );
}

/** Admin's Team users & roles ticks: always on (the server adds them too). */
const lockedTeam = (data: AccessRolesResponse) =>
  (data.modules.find((m) => m.key === 'team')?.actions ?? []).map((a) => `team.${a.key}`);

function RoleEditor({ data, role, onClose, onSaved }: {
  data: AccessRolesResponse;
  role: ClientRole | null;
  onClose: () => void;
  onSaved: (message: string) => void;
}) {
  const builtIn = role?.built_in_name ?? null;
  const isAdmin = builtIn === 'admin';
  const [label, setLabel] = useState(role?.label ?? '');
  const [description, setDescription] = useState(role?.description ?? '');
  const [permissions, setPermissions] = useState<string[]>(role?.permissions ?? []);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (!label.trim()) return setError('Give the role a name.');
    if (permissions.length === 0) return setError('Tick at least one thing this role can do.');
    setBusy(true);
    setError(null);
    const payload = { label: label.trim(), description: description.trim() || null, permissions };
    (builtIn ? teamService.updateBuiltInRole(builtIn, permissions) : role ? teamService.updateRole(role.id, payload) : teamService.createRole(payload))
      .then((res) => onSaved(res.message))
      .catch((err: unknown) => setError(describeApiError(err, 'The role could not be saved.').message))
      .finally(() => setBusy(false));
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
      <form onSubmit={submit} className="max-h-[92vh] w-full max-w-3xl overflow-y-auto rounded-xl bg-white p-6 shadow-xl" data-testid="role-editor">
        <div className="flex items-center justify-between">
          <h3 className="text-base font-semibold text-slate-900">{builtIn ? `Edit built-in role: ${role?.label}` : role ? `Edit role: ${role.label}` : 'New role'}</h3>
          <button type="button" onClick={onClose} disabled={busy} className="text-slate-400 hover:text-slate-600" aria-label="Close">
            <XCircle className="h-5 w-5" />
          </button>
        </div>
        {builtIn && (
          <p className="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-800">
            This changes {role?.label} for your team only, for everyone who has it. You can reset it to the default any time.
            {isAdmin && ' Admin always keeps Team users & roles, so you cannot lock yourself out of this page.'}
          </p>
        )}
        <div className={`mt-4 grid gap-3 sm:grid-cols-2 ${builtIn ? 'hidden' : ''}`}>
          <label className="block text-sm font-medium text-slate-700">
            Role name <span className="text-red-500">*</span>
            <input value={label} onChange={(e) => setLabel(e.target.value)} maxLength={60} aria-required="true" aria-label="Role name" placeholder="e.g. Telecaller, Accountant" className={`${inputClass} mt-1`} />
          </label>
          <label className="block text-sm font-medium text-slate-700">
            Description
            <input value={description} onChange={(e) => setDescription(e.target.value)} maxLength={255} aria-label="Description" placeholder="What this person does" className={`${inputClass} mt-1`} />
          </label>
        </div>
        <p className="mt-4 text-sm font-medium text-slate-700">
          What this role can do <span className="text-red-500">*</span>
        </p>
        <p className="mb-2 text-xs text-slate-500">Only modules in your plan are listed. Click a module name to tick its whole row.</p>
        <PermissionMatrixGrid
          modules={data.modules}
          value={permissions}
          onChange={(next) => setPermissions(isAdmin ? Array.from(new Set([...next, ...lockedTeam(data)])) : next)}
          grantable={isAdmin ? data.can_grant.filter((p) => !p.startsWith('team.')) : data.can_grant}
        />
        {error && <p className="mt-3 text-sm text-red-600" role="alert">{error}</p>}
        <div className="mt-5 flex justify-end gap-2">
          <button type="button" onClick={onClose} disabled={busy} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Cancel</button>
          <button type="submit" disabled={busy} className="flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60">
            {busy && <Loader2 className="h-4 w-4 animate-spin" />}
            {role ? 'Save role' : 'Create role'}
          </button>
        </div>
      </form>
    </div>
  );
}

export default function RolesPage() {
  const [data, setData] = useState<AccessRolesResponse | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [editing, setEditing] = useState<ClientRole | 'new' | null>(null);
  const [viewing, setViewing] = useState<ClientRole | null>(null);
  const [deleting, setDeleting] = useState<ClientRole | null>(null);
  const [resetting, setResetting] = useState<ClientRole | null>(null);
  const [busy, setBusy] = useState(false);

  const load = useCallback(() => {
    setError(null);
    teamService.accessRoles().then(setData).catch((err: unknown) => setError(describeApiError(err, 'Could not load the roles.').message));
  }, []);
  useEffect(load, [load]);

  const moduleLabel = useMemo(() => new Map((data?.modules ?? []).map((m) => [m.key, m.label])), [data]);
  const summary = (r: ClientRole) => {
    const mods = Array.from(new Set(r.permissions.map((p) => p.split('.')[0])));
    return mods.length === 0 ? 'No access' : mods.map((m) => moduleLabel.get(m) ?? m).join(', ');
  };

  const confirmDelete = () => {
    if (!deleting) return;
    setBusy(true);
    teamService.deleteRole(deleting.id)
      .then((res) => { setNotice(res.message); setDeleting(null); load(); })
      .catch((err: unknown) => { setError(describeApiError(err, 'The role could not be deleted.').message); setDeleting(null); })
      .finally(() => setBusy(false));
  };

  const confirmReset = () => {
    if (!resetting?.built_in_name) return;
    setBusy(true);
    teamService.resetBuiltInRole(resetting.built_in_name)
      .then((res) => { setNotice(res.message); setResetting(null); load(); })
      .catch((err: unknown) => { setError(describeApiError(err, 'The role could not be reset.').message); setResetting(null); })
      .finally(() => setBusy(false));
  };

  const atLimit = data ? data.roles.length >= data.max_roles : false;

  return (
    <PageShell>
      <PageHeader
        icon={ShieldCheck}
        title="Roles & permissions"
        subtitle="Make a role for each kind of work, tick what it can do, then give people a role on Team Users. Access is by role only."
        backTo="/users"
        actions={
          <button type="button" onClick={() => setEditing('new')} disabled={!data || atLimit} className="flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60" title={atLimit ? `Up to ${data?.max_roles} roles` : undefined}>
            <Plus className="h-4 w-4" /> New role
          </button>
        }
      />

      {error && <DismissibleAlert className="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</DismissibleAlert>}
      {notice && <DismissibleAlert className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">{notice}</DismissibleAlert>}

      {!data && !error && <p className="flex items-center gap-2 text-sm text-slate-500"><Loader2 className="h-4 w-4 animate-spin" /> Loading roles…</p>}

      {data && (
        <>
          <section className="rounded-xl border border-slate-200 bg-white">
            <div className="flex items-center justify-between border-b border-slate-100 px-5 py-3">
              <h2 className="text-sm font-semibold text-slate-900">Your roles</h2>
              <span className="text-xs text-slate-500">{data.roles.length} / {data.max_roles}</span>
            </div>
            {data.roles.length === 0 ? (
              <p className="px-5 py-8 text-center text-sm text-slate-500">No roles yet. Click “New role” to make one — for example a Telecaller who can view and add leads but not delete them.</p>
            ) : (
              <ul className="divide-y divide-slate-100" data-testid="client-roles">
                {data.roles.map((r) => (
                  <li key={r.id} className="flex flex-wrap items-center gap-3 px-5 py-3">
                    <div className="min-w-0 flex-1">
                      <p className="text-sm font-semibold text-slate-900">{r.label}</p>
                      <p className="truncate text-xs text-slate-500">{r.description ? `${r.description} · ` : ''}{summary(r)}</p>
                    </div>
                    <span className="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600"><Users className="h-3 w-3" /> {r.users_count}</span>
                    <button type="button" onClick={() => setEditing(r)} className="inline-flex items-center gap-1 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50" aria-label={`Edit ${r.label}`}>
                      <Pencil className="h-3.5 w-3.5" /> Edit
                    </button>
                    <button type="button" onClick={() => setDeleting(r)} disabled={r.users_count > 0} title={r.users_count > 0 ? 'Give these people another role first' : 'Delete role'} className="inline-flex items-center gap-1 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs font-medium text-red-600 hover:bg-red-50 disabled:opacity-40" aria-label={`Delete ${r.label}`}>
                      <Trash2 className="h-3.5 w-3.5" /> Delete
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </section>

          <section className="rounded-xl border border-slate-200 bg-white">
            <div className="border-b border-slate-100 px-5 py-3">
              <h2 className="text-sm font-semibold text-slate-900">Built-in roles</h2>
              <p className="text-xs text-slate-500">Changing one here changes it for your team only. Reset brings back the default.</p>
            </div>
            <ul className="divide-y divide-slate-100" data-testid="built-in-roles">
              {data.built_in.map((r) => (
                <li key={r.id} className="flex flex-wrap items-center gap-3 px-5 py-3">
                  <Lock className="h-4 w-4 text-slate-400" />
                  <div className="min-w-0 flex-1">
                    <p className="flex items-center gap-2 text-sm font-semibold text-slate-900">
                      {r.label}
                      {r.customized && <span className="rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-medium text-amber-800">Customised</span>}
                    </p>
                    <p className="truncate text-xs text-slate-500">{summary(r)}</p>
                  </div>
                  <span className="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600"><Users className="h-3 w-3" /> {r.users_count}</span>
                  {r.editable ? (
                    <button type="button" onClick={() => setEditing(r)} className="inline-flex items-center gap-1 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50" aria-label={`Edit ${r.label}`}>
                      <Pencil className="h-3.5 w-3.5" /> Edit
                    </button>
                  ) : (
                    <button type="button" onClick={() => setViewing(r)} className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50">View</button>
                  )}
                  {r.editable && r.customized && (
                    <button type="button" onClick={() => setResetting(r)} className="inline-flex items-center gap-1 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50" aria-label={`Reset ${r.label}`}>
                      <RotateCcw className="h-3.5 w-3.5" /> Reset
                    </button>
                  )}
                </li>
              ))}
            </ul>
          </section>
          <p className="text-xs text-slate-500">
            Give a role to a person on <Link to="/users" className="font-medium text-emerald-700 hover:underline">Team Users</Link>.
          </p>
        </>
      )}

      {data && editing && (
        <RoleEditor
          data={data}
          role={editing === 'new' ? null : editing}
          onClose={() => setEditing(null)}
          onSaved={(message) => { setEditing(null); setNotice(message); load(); }}
        />
      )}
      {data && viewing && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
          <div className="max-h-[92vh] w-full max-w-3xl overflow-y-auto rounded-xl bg-white p-6 shadow-xl">
            <div className="mb-3 flex items-center justify-between">
              <h3 className="text-base font-semibold text-slate-900">{viewing.label} (built-in)</h3>
              <button type="button" onClick={() => setViewing(null)} className="text-slate-400 hover:text-slate-600" aria-label="Close"><XCircle className="h-5 w-5" /></button>
            </div>
            <PermissionMatrixGrid modules={data.modules} value={viewing.permissions} readOnly />
          </div>
        </div>
      )}
      {resetting && (
        <ConfirmModal
          title="Reset role?"
          message={<>Put <strong>{resetting.label}</strong> back to the default permissions for everyone in your team who has it?</>}
          confirmLabel="Reset"
          isLoading={busy}
          onConfirm={confirmReset}
          onCancel={() => setResetting(null)}
        />
      )}
      {deleting && (
        <ConfirmModal
          title="Delete role?"
          message={<>Delete the role <strong>{deleting.label}</strong>? This cannot be undone.</>}
          confirmLabel="Delete"
          isLoading={busy}
          onConfirm={confirmDelete}
          onCancel={() => setDeleting(null)}
        />
      )}
    </PageShell>
  );
}
