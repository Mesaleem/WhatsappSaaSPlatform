import { describe, expect, it, vi, beforeEach } from 'vitest';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { io } from 'socket.io-client';
import whatsappService from '../../services/whatsappService';

vi.mock('socket.io-client', () => ({
  io: vi.fn(() => ({ on: vi.fn(), connect: vi.fn(), disconnect: vi.fn(), connected: false })),
}));
vi.mock('../../services/whatsappService', () => ({
  default: { startSession: vi.fn(() => Promise.resolve({})) },
}));

import QRScannerModal from './QRScannerModal';
import { AUTH_TOKEN_KEY } from '../../core/api/axiosInstance';

function openPhoneTab() {
  fireEvent.click(screen.getByRole('tab', { name: /phone number/i }));
  return screen.getByRole('textbox') as HTMLInputElement;
}

function receive(event: string, data: unknown) {
  const socket = vi.mocked(io).mock.results.at(-1)!.value;
  const handler = socket.on.mock.calls.find(([name]: [string]) => name === event)[1];
  act(() => handler(data));
}

describe('QRScannerModal phone number', () => {
  beforeEach(() => localStorage.setItem(AUTH_TOKEN_KEY, 'token'));

  it('receives both the QR and a phone pairing code on the selected slot', async () => {
    render(<QRScannerModal accountId={17} numberId={10} onClose={() => {}} onConnected={() => {}} />);
    expect(io).toHaveBeenLastCalledWith(expect.any(String), expect.objectContaining({
      auth: { accountId: 17, sessionId: 10, token: 'token' },
      transports: ['websocket', 'polling'], tryAllTransports: true,
    }));
    receive('connection:update', { status: 'connecting', qr: 'data:image/png;base64,YWJj' });
    expect(screen.getByAltText('WhatsApp pairing QR code')).toHaveAttribute('src', 'data:image/png;base64,YWJj');
    fireEvent.change(openPhoneTab(), { target: { value: '919876543210' } });
    fireEvent.click(screen.getByRole('button', { name: 'Get pairing code' }));
    expect(whatsappService.startSession).toHaveBeenLastCalledWith(17, '919876543210', 10);
    receive('connection:update', { status: 'connecting', pairing_code: 'ABCD1234' });
    expect(await screen.findByText('ABCD-1234')).toBeTruthy();
  });

  it('ignores old slot codes even when a fresh event arrives before its HTTP response', async () => {
    render(<QRScannerModal accountId={17} numberId={10} onClose={() => {}} onConnected={() => {}} />);
    receive('connection:update', { status: 'connecting', pairing_code: 'OLD10000', pairing_request_id: 'old' });
    fireEvent.change(openPhoneTab(), { target: { value: '919876543210' } });
    const response = { message: 'Session starting.', pairing_request_id: 'current' };
    vi.mocked(whatsappService.startSession).mockResolvedValueOnce(response);
    fireEvent.click(screen.getByRole('button', { name: 'Get pairing code' }));
    receive('connection:update', { status: 'connecting', pairing_code: 'GOOD1234', pairing_request_id: 'current' });
    receive('connection:update', { status: 'connecting', pairing_code: 'OLD10000', pairing_request_id: 'old' });
    expect(await screen.findByText('GOOD-1234')).toBeTruthy();
    expect(screen.getByRole('button', { name: /New code in/ })).toBeDisabled();
    expect(screen.getByText(/ending in 3210/)).toBeTruthy();
    receive('connection:update', { status: 'connecting', pairing_code: 'OLD10000', pairing_request_id: 'old' });
    expect(screen.queryByText('OLD1-0000')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Use a different number' }));
    receive('connection:update', { status: 'connecting', pairing_code: 'GOOD1234', pairing_request_id: 'current' });
    expect(screen.queryByText('GOOD-1234')).toBeNull();
  });

  it('opens a fresh socket when retrying a failed connection', () => {
    render(<QRScannerModal accountId={17} numberId={10} onClose={() => {}} onConnected={() => {}} />);
    const previous = vi.mocked(io).mock.results.at(-1)!.value;
    receive('connect_error', new Error('forbidden'));
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    expect(previous.disconnect).toHaveBeenCalled();
    expect(vi.mocked(io).mock.results.at(-1)!.value).not.toBe(previous);
    receive('connection:update', { status: 'connecting', qr: 'data:image/png;base64,YWJj' });
    expect(screen.getByAltText('WhatsApp pairing QR code')).toBeTruthy();
  });

  it('pre-fills the number saved on the slot and keeps it editable', () => {
    render(<QRScannerModal accountId={1} numberId={1} suggestedPhone="917718967080" onClose={() => {}} onConnected={() => {}} />);
    const input = openPhoneTab();
    expect(input.value).toBe('917718967080');
    expect(input.readOnly).toBe(false);
    fireEvent.change(input, { target: { value: '918928100010' } });
    expect(input.value).toBe('918928100010');
  });

  it('starts empty when the slot has no number', () => {
    render(<QRScannerModal accountId={1} numberId={1} onClose={() => {}} onConnected={() => {}} />);
    expect(openPhoneTab().value).toBe('');
  });
});
