import { afterEach, describe, expect, it, vi } from 'vitest';
import type { InternalAxiosRequestConfig } from 'axios';

import axiosInstance from './axiosInstance';

describe('network blip retry (2026-10-19)', () => {
  afterEach(() => vi.restoreAllMocks());

  it('retries a GET that never reached the server, then succeeds', async () => {
    let calls = 0;
    const adapter = vi.fn(async (config: InternalAxiosRequestConfig) => {
      calls++;
      if (calls === 1) {
        const err = Object.assign(new Error('Network Error'), { config, code: 'ERR_NETWORK', isAxiosError: true, response: undefined });
        throw err;
      }
      return { data: { ok: true }, status: 200, statusText: 'OK', headers: {}, config };
    });

    const res = await axiosInstance.get('/ping', { adapter });
    expect(res.data).toEqual({ ok: true });
    expect(calls).toBe(2);
  });

  it('never retries a POST', async () => {
    let calls = 0;
    const adapter = vi.fn(async (config: InternalAxiosRequestConfig) => {
      calls++;
      throw Object.assign(new Error('Network Error'), { config, code: 'ERR_NETWORK', isAxiosError: true, response: undefined });
    });

    await expect(axiosInstance.post('/send', {}, { adapter })).rejects.toBeTruthy();
    expect(calls).toBe(1);
  });
});
