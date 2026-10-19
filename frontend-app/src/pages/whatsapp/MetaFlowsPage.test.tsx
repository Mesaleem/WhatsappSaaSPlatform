import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import MetaFlowsPage from './MetaFlowsPage';

const svc = vi.hoisted(() => ({
  list: vi.fn(),
  show: vi.fn(),
  create: vi.fn(),
  update: vi.fn(),
  remove: vi.fn(),
  sync: vi.fn(),
  publish: vi.fn(),
  preview: vi.fn(),
  clone: vi.fn(),
  generate: vi.fn(),
}));
vi.mock('../../services/metaFlowService', () => ({ default: svc }));

const json = {
  version: '6.3',
  screens: [
    {
      id: 'TICKET',
      title: 'Raise a ticket',
      terminal: true,
      layout: {
        type: 'SingleColumnLayout',
        children: [
          {
            type: 'Form',
            name: 'form',
            children: [
              { type: 'TextInput', name: 'full_name', label: 'Full name', required: true },
              { type: 'Dropdown', name: 'issue', label: 'Issue', 'data-source': [{ id: 'billing', title: 'Billing' }] },
              { type: 'Footer', label: 'Submit ticket', 'on-click-action': { name: 'complete', payload: {} } },
            ],
          },
        ],
      },
    },
  ],
};

const saved = (over: Record<string, unknown> = {}) => ({
  id: 5, name: 'Support ticket', categories: ['CUSTOMER_SUPPORT'], status: 'draft', meta_flow_id: null, first_screen: 'TICKET', endpoint_uri: null,
  screens: ['TICKET'], local_errors: [], meta_validation_errors: null, synced_at: null, published_at: null, updated_at: '2026-10-18T10:00:00Z', flow_json: json, ...over,
});

describe('MetaFlowsPage', () => {
  beforeEach(() => {
    Object.values(svc).forEach((f) => f.mockReset());
    svc.list.mockResolvedValue({ data: [], categories: [], blank: { version: '6.3', screens: [] }, meta_connected: true });
  });

  it('drafts a flow with AI from a starter idea, previews it, and saves it', async () => {
    svc.generate.mockResolvedValue({ name: 'Support ticket', category: 'CUSTOMER_SUPPORT', flow_json: json, errors: [], provider: 'openai' });
    svc.create.mockResolvedValue({ message: 'Flow saved as a draft.', data: saved() });
    render(<MetaFlowsPage />);

    fireEvent.click(await screen.findByRole('button', { name: /Create flow/ }));
    fireEvent.click(screen.getByRole('button', { name: /Customer support ticket/ }));
    fireEvent.click(screen.getByRole('button', { name: /Generate with AI/ }));

    await waitFor(() => expect(svc.generate).toHaveBeenCalledWith(expect.stringContaining('customer support ticket'), 'CUSTOMER_SUPPORT', undefined));
    // The phone preview draws the generated screen.
    expect(await screen.findByText('Raise a ticket')).toBeTruthy();
    expect(screen.getByText('Submit ticket')).toBeTruthy();

    fireEvent.click(screen.getByRole('button', { name: /Save draft/ }));
    await waitFor(() => expect(svc.create).toHaveBeenCalledWith({ name: 'Support ticket', categories: ['CUSTOMER_SUPPORT'], flow_json: json }));
    expect(await screen.findByText('Flow saved as a draft.')).toBeTruthy();
    expect(screen.getByRole('button', { name: /Send to Meta/ })).toBeTruthy();
  });

  it("shows Meta's validation problems after sending, and keeps Publish off until they are fixed", async () => {
    svc.list.mockResolvedValue({ data: [saved()], categories: [], blank: {}, meta_connected: true });
    svc.show.mockResolvedValue(saved());
    svc.sync.mockResolvedValue({ message: 'Sent to Meta. Meta found 1 problem(s) to fix.', data: saved({ meta_flow_id: '9001', meta_validation_errors: ['FLOW_JSON_ERROR: Property "foo" is not allowed.'] }) });
    render(<MetaFlowsPage />);

    fireEvent.click(await screen.findByText('Support ticket'));
    fireEvent.click(await screen.findByRole('button', { name: /Send to Meta/ }));

    expect(await screen.findByText(/Property "foo" is not allowed/)).toBeTruthy();
    expect((screen.getByRole('button', { name: /Publish/ }) as HTMLButtonElement).disabled).toBe(true);
  });

  it('shows a published flow read-only with how to use it in a journey', async () => {
    svc.list.mockResolvedValue({ data: [saved({ status: 'published', meta_flow_id: '9001' })], categories: [], blank: {}, meta_connected: true });
    svc.show.mockResolvedValue(saved({ status: 'published', meta_flow_id: '9001', meta_validation_errors: [] }));
    render(<MetaFlowsPage />);

    fireEvent.click(await screen.findByText('Support ticket'));
    expect(await screen.findByText(/Meta does not allow changes/)).toBeTruthy();
    expect(screen.queryByRole('button', { name: /Save draft/ })).toBeNull();
    expect(screen.getByRole('button', { name: /Copy/ })).toBeTruthy();
  });
});
