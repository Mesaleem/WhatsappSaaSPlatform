import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { mock, test } from 'node:test';

// Exercise the real socket lifecycle without contacting WhatsApp or storage.
const sockets = [];
const profile = ['Mac OS', 'Chrome', 'test'];
mock.module('@whiskeysockets/baileys', { namedExports: {
  Browsers: { macOS: () => profile },
  DisconnectReason: {},
  fetchLatestBaileysVersion: async () => ({ version: [1, 2, 3] }),
  makeWASocket: ({ browser }) => {
    const socket = {
      browser, ev: new EventEmitter(), ws: { isOpen: true }, end: mock.fn(),
      requestPairingCode: mock.fn(async () => 'TEST1234'),
      update(event) { return this.ev.listeners('connection.update')[0](event); },
    };
    sockets.push(socket);
    return socket;
  },
} });
mock.module('../src/services/authStore.js', { namedExports: {
  loadAuthState: async () => ({ state: { creds: { registered: false } }, saveCreds: async () => {} }),
  drainAuthState: async () => {}, clearAuthState: async () => {}, listPairedAccountIds: async () => [],
} });
const { startSession, getPairingState } = await import('../src/services/sessionManager.js');
const phone = { accountId: 17, slotBased: true, phoneNumber: '15550001001', pairingRequestId: 'first' };

test('a fast phone submit supersedes QR and waits for WhatsApp readiness', async () => {
  const emit = mock.fn();
  await Promise.all([
    startSession(10, emit, { accountId: 17, slotBased: true }),
    startSession(10, emit, phone),
  ]);
  const [qr, current] = sockets;
  assert.equal(qr.browser[0], 'WapHub');
  assert.equal(qr.end.mock.callCount(), 1);
  assert.deepEqual(current.browser, profile);
  await current.update({ connection: 'connecting' });
  assert.equal(current.requestPairingCode.mock.callCount(), 0);
  await current.update({ qr: 'ready' });
  await current.update({ qr: 'rotated' });
  assert.equal(current.requestPairingCode.mock.callCount(), 1);
  assert.deepEqual(current.requestPairingCode.mock.calls[0].arguments, [phone.phoneNumber]);
  assert.deepEqual(getPairingState(10), { pairing_code: 'TEST1234', pairing_request_id: 'first' });
  assert.equal(emit.mock.calls.at(-1).arguments[1].pairing_request_id, 'first');
  await startSession(10, emit, { ...phone, pairingRequestId: 'repeat' });
  assert.equal(getPairingState(10).pairing_request_id, 'repeat');
  assert.equal(current.end.mock.callCount(), 0);
});

test('a code returned after changing the phone cannot overwrite the new request', async () => {
  const emit = mock.fn();
  await startSession(11, emit, phone);
  const old = sockets.at(-1);
  let release;
  old.requestPairingCode = () => new Promise(resolve => { release = resolve; });
  const pending = old.update({ qr: 'ready' });
  await startSession(11, emit, { ...phone, phoneNumber: '15550001002', pairingRequestId: 'second' });
  await sockets.at(-1).update({ qr: 'ready' });
  release('OLDX0000');
  await pending;
  assert.deepEqual(getPairingState(11), { pairing_code: 'TEST1234', pairing_request_id: 'second' });
  assert.equal(emit.mock.calls.some(call => call.arguments[1].pairing_code === 'OLDX0000'), false);
});
