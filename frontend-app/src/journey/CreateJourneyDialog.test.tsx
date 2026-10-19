import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { describe, expect, it, vi } from 'vitest';

import CreateJourneyDialog, { type JourneyPreset } from './CreateJourneyDialog';
import { JOURNEY_TEMPLATES, withConsent } from './journeyTemplates';
import { nonExecutableNodeTypes } from './nodeRegistry';

vi.mock('../services/senderNumberService', () => ({
  default: { list: () => Promise.resolve([{ id: 3, phone_number: '919876543210', is_default: true }, { id: 4, phone_number: '919812345678', is_default: false }]) },
}));

describe('CreateJourneyDialog', () => {
  it('asks name, channels, purpose and consent, then starts from a template', async () => {
    const onCreate = vi.fn<(p: JourneyPreset) => void>();
    render(<MemoryRouter><CreateJourneyDialog onClose={() => {}} onCreate={onCreate} /></MemoryRouter>);

    fireEvent.change(screen.getByLabelText(/Journey name/), { target: { value: 'Lead bot' } });
    await waitFor(() => expect(screen.getByRole('button', { name: /919876543210 · default/ }).getAttribute('aria-pressed')).toBe('true'));
    fireEvent.click(screen.getByRole('button', { name: /919812345678/ }));
    fireEvent.click(screen.getByRole('button', { name: /Marketing & Promotions/ }));
    fireEvent.click(screen.getByRole('checkbox'));
    fireEvent.click(screen.getByRole('button', { name: /Continue/ }));

    fireEvent.click(await screen.findByRole('button', { name: /Lead capture/ }));

    const preset = onCreate.mock.calls[0][0];
    expect(preset.name).toBe('Lead bot');
    expect(preset.channelIds).toEqual([3, 4]);
    expect(preset.graph.meta).toEqual({ description: undefined, purposes: ['marketing'], needs_consent: true, template: 'lead_capture' });
    const consent = preset.graph.nodes.find((n) => n.type === 'reply_button');
    expect(String((consent?.data as { body: string }).body)).toContain('marketing & promotions');
    expect(preset.graph.nodes.some((n) => n.type === 'save_lead')).toBe(true);
  });

  it('needs a name and at least one channel before continuing (like Connexxa)', async () => {
    render(<MemoryRouter><CreateJourneyDialog onClose={() => {}} onCreate={() => {}} /></MemoryRouter>);
    const cont = () => (screen.getByRole('button', { name: /Continue/ }) as HTMLButtonElement).disabled;
    expect(cont()).toBe(true);
    fireEvent.change(screen.getByLabelText(/Journey name/), { target: { value: 'X' } });
    await waitFor(() => expect(cont()).toBe(false)); // the default number is ticked
    fireEvent.click(screen.getByRole('button', { name: /919876543210 · default/ }));
    expect(cont()).toBe(true);
    expect(screen.getByText('Choose at least one channel.')).toBeTruthy();
  });
});

describe('journey templates', () => {
  it('every template starts at a Start node and only links nodes it has', () => {
    for (const t of JOURNEY_TEMPLATES) {
      const g = t.build();
      const ids = new Set(g.nodes.map((n) => n.id));
      expect(g.nodes.filter((n) => n.type === 'trigger'), t.id).toHaveLength(1);
      for (const e of g.edges) expect(ids.has(e.source) && ids.has(e.target), `${t.id}: ${e.source}->${e.target}`).toBe(true);
    }
  });

  it('every template uses only nodes the runtime can run, so it can be published', () => {
    for (const t of JOURNEY_TEMPLATES) {
      expect(nonExecutableNodeTypes(withConsent(t.build(), ['Customer Support']).nodes), t.id).toEqual([]);
    }
  });

  it('consent sits between Start and the journey: Yes continues, No ends politely', () => {
    const base = JOURNEY_TEMPLATES.find((t) => t.id === 'support_handover')!.build();
    const firstTarget = base.edges.find((e) => e.source === base.nodes[0].id)!.target;
    const g = withConsent(base, ['Customer Support']);
    const consent = g.nodes.find((n) => n.type === 'reply_button')!;

    expect(g.edges.find((e) => e.source === base.nodes[0].id)!.target).toBe(consent.id);
    expect(g.edges.find((e) => e.source === consent.id && e.sourceHandle === 'button_1')!.target).toBe(firstTarget);
    const no = g.edges.find((e) => e.source === consent.id && e.sourceHandle === 'button_2')!;
    expect(g.nodes.find((n) => n.id === no.target)!.type).toBe('message');
  });
});
