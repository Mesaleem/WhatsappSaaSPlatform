import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import ManageVariablesModal from './ManageVariablesModal';

const globals = vi.hoisted(() => ({
  list: vi.fn().mockResolvedValue([{ id: 1, name: 'support_phone', data_type: 'string', default_value: '+91 98765 43210' }]),
  save: vi.fn().mockResolvedValue([]),
}));
vi.mock('../services/journeyGlobalVariableService', () => ({ default: globals }));

describe('ManageVariablesModal — global variables', () => {
  it('lists the account globals, adds a typed one and saves them with the journey', async () => {
    const onSave = vi.fn();
    render(<ManageVariablesModal initialVariables={[]} onSave={onSave} onClose={() => {}} />);

    expect(await screen.findByText('support_phone')).toBeTruthy();
    fireEvent.change(screen.getByDisplayValue('Local Variable'), { target: { value: 'global' } });
    fireEvent.change(screen.getByPlaceholderText('Enter a Variable Name'), { target: { value: 'launch_date' } });
    fireEvent.change(screen.getByDisplayValue('String'), { target: { value: 'date' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(globals.save).toHaveBeenCalledWith([
      { id: 1, name: 'support_phone', data_type: 'string', default_value: '+91 98765 43210' },
      { name: 'launch_date', data_type: 'date', default_value: null },
    ]));
    expect(onSave).toHaveBeenCalledWith([]);
  });
});
