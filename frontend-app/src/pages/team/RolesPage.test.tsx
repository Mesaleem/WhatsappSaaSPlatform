import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi, type Mock } from 'vitest';

import RolesPage from './RolesPage';
import teamService from '../../services/teamService';
import type { AccessRolesResponse } from '../../types/team';

vi.mock('../../services/teamService', () => ({
  default: { accessRoles: vi.fn(), createRole: vi.fn(), updateRole: vi.fn(), deleteRole: vi.fn() },
}));

const data: AccessRolesResponse = {
  modules: [
    { key: 'lead_crm', label: 'CRM — leads', group: 'CRM', actions: [{ key: 'view', label: 'View' }, { key: 'create', label: 'Create' }, { key: 'update', label: 'Edit' }, { key: 'delete', label: 'Delete' }] },
    { key: 'reports', label: 'Social reports', group: 'Social & Ads', actions: [{ key: 'view', label: 'View' }] },
  ],
  roles: [{ id: 7, name: 'acct1-r-x', label: 'Telecaller', description: 'Calls leads', is_custom: true, permissions: ['lead_crm.view', 'lead_crm.create'], users_count: 2 }],
  built_in: [{ id: 2, name: 'admin', label: 'Admin', description: null, is_custom: false, permissions: ['lead_crm.view', 'lead_crm.delete'], users_count: 1 }],
  can_grant: ['lead_crm.view', 'lead_crm.create', 'lead_crm.update', 'lead_crm.delete', 'reports.view'],
  max_roles: 50,
};

const renderPage = () => render(<MemoryRouter><RolesPage /></MemoryRouter>);

describe('Team → Roles (2026-12-02)', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    (teamService.accessRoles as Mock).mockResolvedValue(data);
    (teamService.createRole as Mock).mockResolvedValue({ message: 'Role "Accountant" created.' });
  });

  it('lists the client roles with who has them, and built-in roles read-only', async () => {
    renderPage();
    const list = await screen.findByTestId('client-roles');
    expect(within(list).getByText('Telecaller')).toBeTruthy();
    expect(within(list).getByText(/Calls leads · CRM — leads/)).toBeTruthy();
    // A role people still have cannot be deleted.
    expect((screen.getByRole('button', { name: 'Delete Telecaller' }) as HTMLButtonElement).disabled).toBe(true);
    expect(screen.getByText('Built-in roles')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Edit Admin' })).toBeNull();
  });

  it('creates a role from the matrix; a write tick brings View with it', async () => {
    const user = userEvent.setup();
    renderPage();
    await user.click(await screen.findByRole('button', { name: /New role/ }));
    const editor = screen.getByTestId('role-editor');

    await user.click(within(editor).getByRole('button', { name: 'Create role' }));
    expect(within(editor).getByRole('alert').textContent).toBe('Give the role a name.');

    await user.type(within(editor).getByLabelText('Role name'), 'Accountant');
    await user.click(within(editor).getByRole('button', { name: 'Create role' }));
    expect(within(editor).getByRole('alert').textContent).toBe('Tick at least one thing this role can do.');

    await user.click(within(editor).getByLabelText('CRM — leads: Edit'));
    expect((within(editor).getByLabelText('CRM — leads: View') as HTMLInputElement).checked).toBe(true);
    await user.click(within(editor).getByLabelText('Social reports: View'));
    await user.click(within(editor).getByRole('button', { name: 'Create role' }));

    expect(teamService.createRole).toHaveBeenCalledWith({ label: 'Accountant', description: null, permissions: ['lead_crm.update', 'lead_crm.view', 'reports.view'] });
    expect(await screen.findByText('Role "Accountant" created.')).toBeTruthy();
  });

  it('edits a built-in role for this team only, and resets it', async () => {
    (teamService.accessRoles as Mock).mockResolvedValue({
      ...data,
      modules: [...data.modules, { key: 'team', label: 'Team users & roles', group: 'Account', actions: [{ key: 'view', label: 'View' }, { key: 'update', label: 'Edit' }] }],
      built_in: [{ ...data.built_in[0], permissions: ['lead_crm.view', 'lead_crm.delete', 'team.view', 'team.update'], built_in_name: 'admin', customized: true, editable: true }],
      can_grant: [...data.can_grant, 'team.view', 'team.update'],
    });
    (teamService as unknown as Record<string, Mock>).updateBuiltInRole = vi.fn().mockResolvedValue({ message: 'Admin role saved for your team.' });
    (teamService as unknown as Record<string, Mock>).resetBuiltInRole = vi.fn().mockResolvedValue({ message: 'Admin role is back to the default permissions.' });
    const user = userEvent.setup();
    renderPage();
    const list = await screen.findByTestId('built-in-roles');
    expect(within(list).getByText('Customised')).toBeTruthy();

    await user.click(within(list).getByRole('button', { name: 'Edit Admin' }));
    const editor = screen.getByTestId('role-editor');
    // Admin keeps Team users & roles: locked on.
    expect((within(editor).getByLabelText('Team users & roles: Edit') as HTMLInputElement).disabled).toBe(true);
    await user.click(within(editor).getByLabelText('CRM — leads: Delete'));
    await user.click(within(editor).getByRole('button', { name: 'Save role' }));
    expect((teamService as unknown as Record<string, Mock>).updateBuiltInRole).toHaveBeenCalledWith('admin', ['lead_crm.view', 'team.view', 'team.update']);

    await user.click(await screen.findByRole('button', { name: 'Reset Admin' }));
    await user.click(screen.getByRole('button', { name: 'Reset' }));
    expect((teamService as unknown as Record<string, Mock>).resetBuiltInRole).toHaveBeenCalledWith('admin');
  });

  it('unticking View clears the row; only what the user may give can be ticked', async () => {
    (teamService.accessRoles as Mock).mockResolvedValue({ ...data, can_grant: ['lead_crm.view', 'lead_crm.create'] });
    const user = userEvent.setup();
    renderPage();
    await user.click(await screen.findByRole('button', { name: 'Edit Telecaller' }));
    const editor = screen.getByTestId('role-editor');
    expect((within(editor).getByLabelText('CRM — leads: Delete') as HTMLInputElement).disabled).toBe(true);

    await user.click(within(editor).getByLabelText('CRM — leads: View'));
    expect((within(editor).getByLabelText('CRM — leads: Create') as HTMLInputElement).checked).toBe(false);
  });
});
