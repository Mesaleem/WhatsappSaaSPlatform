import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi, type Mock } from 'vitest';

import MetaEmbeddedSignupCard from './MetaEmbeddedSignupCard';
import whatsappService from '../../services/whatsappService';

vi.mock('../../services/whatsappService', () => ({
  default: {
    getMetaAppCredentials: vi.fn(), saveMetaAppCredentials: vi.fn(), startMetaOAuth: vi.fn(), exchangeMetaOAuthCode: vi.fn(),
    metaLoginAccounts: vi.fn(), metaLoginConnect: vi.fn(),
  },
}));

vi.mock('../../utils/facebookSdk', () => ({
  loadFacebookSdk: vi.fn(() => Promise.resolve()),
  waitForEmbeddedSignupMessage: vi.fn(),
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

describe('login mode (2026-10-20: before Meta approves the platform as a Tech Provider)', () => {
  it('logs in with Facebook, lists the shared numbers and saves the chosen one', async () => {
    const user = userEvent.setup();
    const onConnected = vi.fn();
    creds.mockResolvedValue({ ...notSetUp, configured: true, platform_app: true, mode: 'login', meta_app_id: '1' });
    (whatsappService.startMetaOAuth as Mock).mockResolvedValue({ mode: 'login', meta_app_id: '1', scope: 'whatsapp_business_management,whatsapp_business_messaging' });
    const login = vi.fn((cb: (r: { authResponse: { accessToken: string } }) => void, _options: Record<string, unknown>) => cb({ authResponse: { accessToken: 'short-token' } }));
    window.FB = { init: vi.fn(), login: login as never };
    (whatsappService.metaLoginAccounts as Mock).mockResolvedValue({
      nonce: 'n'.repeat(40),
      accounts: [{ waba_id: '5001', name: 'WA Saas', numbers: [{ phone_number_id: '7001', display_phone_number: '+1 555 143 5658', verified_name: 'Test Number' }] }],
    });
    (whatsappService.metaLoginConnect as Mock).mockResolvedValue({ message: 'WhatsApp connected.' });

    render(
      <MemoryRouter>
        <MetaEmbeddedSignupCard onConnected={onConnected} />
      </MemoryRouter>,
    );
    expect(await screen.findByText(/choose your number/i)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: /connect with facebook/i }));

    expect(login.mock.calls[0][1]).toMatchObject({ scope: 'whatsapp_business_management,whatsapp_business_messaging' });
    expect(whatsappService.metaLoginAccounts).toHaveBeenCalledWith('short-token');
    expect(await screen.findByTestId('meta-number-picker')).toBeInTheDocument();
    expect((screen.getByRole('radio', { name: /\+1 555 143 5658/ }) as HTMLInputElement).checked).toBe(true);

    await user.click(screen.getByRole('button', { name: /connect this number/i }));
    await waitFor(() => expect(whatsappService.metaLoginConnect).toHaveBeenCalledWith({ nonce: 'n'.repeat(40), waba_id: '5001', phone_number_id: '7001' }));
    expect(onConnected).toHaveBeenCalled();
    expect(whatsappService.exchangeMetaOAuthCode).not.toHaveBeenCalled();
  });

  it('closing the Facebook window ends the spinner with a message', async () => {
    const user = userEvent.setup();
    creds.mockResolvedValue({ ...notSetUp, configured: true, platform_app: true, mode: 'login', meta_app_id: '1' });
    (whatsappService.startMetaOAuth as Mock).mockResolvedValue({ mode: 'login', meta_app_id: '1', scope: 'x' });
    window.FB = { init: vi.fn(), login: ((cb: (r: { authResponse: null }) => void) => cb({ authResponse: null })) as never };

    renderCard();
    await user.click(await screen.findByRole('button', { name: /connect with facebook/i }));

    expect(await screen.findByText(/closed before it finished/i)).toBeInTheDocument();
    expect((screen.getByRole('button', { name: /connect with facebook/i }) as HTMLButtonElement).disabled).toBe(false);
  });
});
