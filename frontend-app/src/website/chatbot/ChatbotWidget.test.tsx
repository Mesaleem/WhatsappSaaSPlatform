import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import ChatbotWidget from './ChatbotWidget';

const assistant = vi.fn();

vi.mock('../../services/publicSiteService', () => ({
  default: { assistant: (...args: unknown[]) => assistant(...args) },
}));
vi.mock('../../services/supportService', () => ({ default: {} }));
vi.mock('../../core/context/AuthContext', () => ({ useAuth: () => ({ isAuthenticated: false, user: null }) }));
vi.mock('../SiteContentContext', () => ({
  useSiteContent: () => ({ content: { brand: { name: 'WapHub', signup_enabled: true }, features: { modules: [] }, faq: { items: [] }, about: {}, home: {}, pricing: {} } }),
}));
vi.mock('../siteData', () => ({
  cachedPlans: () => ({
    data: [{ key: 'meta_pro', label: 'Meta Pro', total_amount: '2999.00', price: '2999.00', duration_days: 30, engine_type: 'meta', billing_model: 'wallet', features: [] }],
  }),
  loadPlans: () => new Promise(() => undefined),
}));

const ask = (text: string) => {
  fireEvent.change(screen.getByLabelText('Your question'), { target: { value: text } });
  fireEvent.click(screen.getByRole('button', { name: 'Send' }));
};

describe('ChatbotWidget AI fallback', () => {
  beforeEach(() => {
    assistant.mockReset();
    sessionStorage.clear();
  });

  it('asks the AI when its own knowledge has no answer, with the plan it suggests', async () => {
    assistant.mockResolvedValue({ answer: 'Haan, Meta Pro mein Instagram DMs bhi aate hain.', plan_key: 'meta_pro', action: 'none' });
    render(<MemoryRouter><ChatbotWidget /></MemoryRouter>);
    fireEvent.click(screen.getByRole('button', { name: /Chat with/ }));

    ask('qwerty zxcvb lorem');

    expect(await screen.findByText('Haan, Meta Pro mein Instagram DMs bhi aate hain.')).toBeTruthy();
    expect(assistant).toHaveBeenCalledWith('qwerty zxcvb lorem', expect.any(Array));
    expect(screen.getByRole('link', { name: /Start with Meta Pro/ }).getAttribute('href')).toBe('/signup?plan=meta_pro');
  });

  it('shows its menu when the AI is off', async () => {
    assistant.mockResolvedValue(null);
    render(<MemoryRouter><ChatbotWidget /></MemoryRouter>);
    fireEvent.click(screen.getByRole('button', { name: /Chat with/ }));

    ask('qwerty zxcvb lorem');

    await waitFor(() => expect(screen.getByText(/not sure I understood/)).toBeTruthy());
  });
});
