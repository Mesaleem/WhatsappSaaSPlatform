import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi, type Mock } from 'vitest';

import axiosInstance from '../../core/api/axiosInstance';
import { ExportMenu, ImportModal } from './ImportExport';

vi.mock('../../core/api/axiosInstance', () => ({ default: { get: vi.fn(), post: vi.fn() } }));

describe('Import / Export (2026-12-02)', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    URL.createObjectURL = vi.fn(() => 'blob:x');
    URL.revokeObjectURL = vi.fn();
  });

  it('exports CSV or Excel with the filters on screen, dropping empty ones', async () => {
    (axiosInstance.get as Mock).mockResolvedValue({ data: new Blob(['a']), headers: { 'content-disposition': 'attachment; filename="logs-2026-12-02.csv"' } });
    const user = userEvent.setup();
    render(<ExportMenu path="/message-logs/export" params={{ status: 'failed', search: '', from: undefined }} />);

    await user.click(screen.getByRole('button', { name: /Export/ }));
    await user.click(screen.getByRole('menuitem', { name: /Excel/ }));

    await waitFor(() => expect(axiosInstance.get).toHaveBeenCalled());
    expect((axiosInstance.get as Mock).mock.calls[0]).toEqual(['/message-logs/export', { params: { status: 'failed', format: 'xlsx' }, responseType: 'blob' }]);
  });

  it('shows the server message when an export is refused', async () => {
    (axiosInstance.get as Mock).mockRejectedValue({ response: { status: 403, data: new Blob([JSON.stringify({ message: 'Not allowed.' })]) } });
    const user = userEvent.setup();
    render(<ExportMenu path="/x/export" />);
    await user.click(screen.getByRole('button', { name: /Export/ }));
    await user.click(screen.getByRole('menuitem', { name: /CSV/ }));
    expect(await screen.findByRole('alert')).toHaveProperty('textContent', 'Not allowed.');
  });

  it('import: marks required columns, offers the sample, uploads and lists bad rows', async () => {
    (axiosInstance.get as Mock).mockResolvedValue({ data: new Blob(['a']), headers: {} });
    (axiosInstance.post as Mock).mockResolvedValue({ data: { message: '1 added, 1 skipped.', created: 1, failed: 1, errors: [{ line: 3, message: 'Bad phone.' }] } });
    const onDone = vi.fn();
    const user = userEvent.setup();
    render(
      <ImportModal
        title="Import contacts"
        intro="Fill the sample."
        columns={[['phone_number', 'Number', true], ['name', 'Name']]}
        templatePath="/groups/contacts/import-template"
        templateName="sample"
        importPath="/groups/4/contacts/import"
        onDone={onDone}
        onCancel={vi.fn()}
      />,
    );

    expect(screen.getByText('phone_number').closest('td')?.textContent).toBe('phone_number *');
    expect(screen.getByText('name').closest('td')?.textContent).toBe('name');

    await user.click(screen.getByRole('button', { name: /Sample CSV/ }));
    expect((axiosInstance.get as Mock).mock.calls[0][0]).toBe('/groups/contacts/import-template');
    expect((axiosInstance.get as Mock).mock.calls[0][1].params).toEqual({ format: 'csv' });

    await user.upload(screen.getByLabelText('Import file'), new File(['phone\n1'], 'c.csv', { type: 'text/csv' }));
    await user.click(screen.getByRole('button', { name: 'Import' }));

    expect(await screen.findByText('Bad phone.')).toBeTruthy();
    expect((axiosInstance.post as Mock).mock.calls[0][0]).toBe('/groups/4/contacts/import');
    expect(onDone).not.toHaveBeenCalled(); // a row failed: the list stays open for the user to read
    await user.click(screen.getByRole('button', { name: 'Done' }));
    expect(onDone).toHaveBeenCalledWith('1 added, 1 skipped.');
  });
});
