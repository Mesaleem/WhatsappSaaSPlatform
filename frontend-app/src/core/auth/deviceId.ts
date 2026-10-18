/**
 * This browser's device id (2026-10-18). A web page cannot read a computer's MAC address, so a
 * device is "this browser profile": a random id kept in localStorage for good (logout keeps it).
 * Sent with every login, so logging in again from the same browser replaces its own old session
 * instead of counting as one more device against the device limit.
 */
const KEY = 'waphub_device_id';

function newId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}-${Math.random().toString(36).slice(2, 12)}`;
}

export function deviceId(): string | undefined {
  try {
    let id = localStorage.getItem(KEY);
    if (!id || !/^[A-Za-z0-9-]{8,64}$/.test(id)) {
      id = newId();
      localStorage.setItem(KEY, id);
    }
    return id;
  } catch {
    // Storage blocked (private mode): the login still works, it just counts as its own device.
    return undefined;
  }
}
