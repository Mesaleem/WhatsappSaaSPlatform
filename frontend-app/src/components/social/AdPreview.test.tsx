import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import AdPreview from './AdPreview';

const base = { businessName: 'Acme', headline: 'Diwali offer', primaryText: 'Buy now', ctaLabel: 'Send Message', mediaUrl: null, mediaType: null, isSponsored: true };

describe('AdPreview — WhatsApp chat tab (2026-10-19)', () => {
  it('shows the greeting and the pre-filled customer message of a click-to-WhatsApp ad', () => {
    render(<AdPreview {...base} whatsappChat={{ greeting: 'Hi! How can we help?', autofill: 'I would like to know more.' }} />);

    fireEvent.click(screen.getByRole('button', { name: 'WhatsApp' }));

    const chat = screen.getByTestId('ad-preview-whatsapp');
    expect(chat.textContent).toContain('Hi! How can we help?');
    expect(chat.textContent).toContain('I would like to know more.');
    expect(chat.textContent).toContain('From your ad: Diwali offer');
  });

  it('has no WhatsApp tab for other ads', () => {
    render(<AdPreview {...base} />);
    expect(screen.queryByRole('button', { name: 'WhatsApp' })).toBeNull();
  });
});
