import { render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi, type Mock } from 'vitest';

import MetaEmbeddedSignupCard from './MetaEmbeddedSignupCard';
import whatsappService from '../../services/whatsappService';

vi.mock('../../services/whatsappService', () => ({
  default: { getMetaAppCredentials: vi.fn(), saveMetaAppCredentials: vi.fn(), startMetaOAuth: vi.fn(), exchangeMetaOAuthCode: vi.fn() },
}));

let superAdmin = false;
vi.mock('../../core/context/AuthContext', () => ({
  useAuth: () => ({ hasRole: (r: string) => r === 'admin', isSuperAdmin: () => superAdmin }),
}));

const creds = whatsappService.getMetaAppCredentials as Mock;
const notSetUp = { configured: false, own_app: false, platform_app: false, meta_app_id: null, meta_config_id: null };

function renderCard() {
  return render(
    <MemoryRouter>
      <MetaEmbeddedSignupCard />
    </MemoryRouter>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  superAdmin = false;
});

describe('MetaEmbeddedSignupCard (2026-10-19: a client only connects with Facebook)', () => {
  it('a client sees a plain message and Contact support — no own-app or technical options', async () => {
    creds.mockResolvedValue(notSetUp);
    renderCard();

    expect(await screen.findByText(/our team has to finish a one-time setup/i)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: /contact support/i })).toHaveAttribute('href', '/support');
    expect(screen.queryByRole('button', { name: /use your own meta app/i })).not.toBeInTheDocument();
    expect((screen.getByRole('button', { name: /connect with facebook/i }) as HTMLButtonElement).disabled).toBe(true);
  });

  it('once the platform app is set up, the client just clicks Connect with Facebook', async () => {
    creds.mockResolvedValue({ ...notSetUp, configured: true, platform_app: true, meta_app_id: '1', meta_config_id: '2' });
    renderCard();

    const button = (await screen.findByRole('button', { name: /connect with facebook/i })) as HTMLButtonElement;
    expect(button.disabled).toBe(false);
    expect(screen.queryByRole('link', { name: /contact support/i })).not.toBeInTheDocument();
  });

  it('the Super Admin still gets the own-app option and the setup hint', async () => {
    superAdmin = true;
    creds.mockResolvedValue(notSetUp);
    renderCard();

    expect(await screen.findByRole('button', { name: /use your own meta app/i })).toBeInTheDocument();
    expect(screen.getByText(/Admin → Social settings/)).toBeInTheDocument();
  });
});
