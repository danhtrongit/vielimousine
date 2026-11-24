import { describe, it, expect, vi, beforeEach } from 'vitest';
import type { AxiosError, InternalAxiosRequestConfig } from 'axios';

const assignMock = vi.fn();

vi.mock('@/stores/auth.store', () => ({
  useAuthStore: () => ({
    accessToken: null,
    refresh: vi.fn(),
    clear: vi.fn(),
  }),
}));

import { api } from './client';

function getResponseRejectedHandler() {
  const handlers = (api.interceptors.response as unknown as {
    handlers: Array<{ rejected?: (err: AxiosError) => Promise<unknown> }>;
  }).handlers;
  const h = handlers.find((x) => typeof x.rejected === 'function');
  if (!h?.rejected) throw new Error('Response error interceptor not registered');
  return h.rejected;
}

describe('api client 5xx/network interceptor (ADM2-1)', () => {
  beforeEach(() => {
    assignMock.mockReset();
    Object.defineProperty(window, 'location', {
      configurable: true,
      value: {
        pathname: '/vie-admin/settings',
        search: '',
        assign: assignMock,
      },
    });
  });

  it('does NOT redirect to /503 on 500 for non-bootstrap actions like test-email', async () => {
    const onRejected = getResponseRejectedHandler();
    const err = {
      config: { method: 'post', url: '/settings/test-email', headers: {} } as InternalAxiosRequestConfig,
      response: { status: 500, data: { errors: [{ code: 'mail_failed', message: 'SMTP error' }] } },
      message: 'Request failed with status code 500',
    } as unknown as AxiosError;

    await expect(onRejected(err)).rejects.toBe(err);
    expect(assignMock).not.toHaveBeenCalled();
  });

  it('does NOT redirect on 503 for ordinary form saves', async () => {
    const onRejected = getResponseRejectedHandler();
    const err = {
      config: { method: 'put', url: '/hotels/5', headers: {} } as InternalAxiosRequestConfig,
      response: { status: 503 },
      message: 'Service Unavailable',
    } as unknown as AxiosError;

    await expect(onRejected(err)).rejects.toBe(err);
    expect(assignMock).not.toHaveBeenCalled();
  });

  it('redirects to /503 with ?from= on 503 for GET /health bootstrap call', async () => {
    const onRejected = getResponseRejectedHandler();
    const err = {
      config: { method: 'get', url: '/health', headers: {} } as InternalAxiosRequestConfig,
      response: { status: 503 },
      message: 'Service Unavailable',
    } as unknown as AxiosError;

    await expect(onRejected(err)).rejects.toBe(err);
    expect(assignMock).toHaveBeenCalledTimes(1);
    const target = assignMock.mock.calls[0][0] as string;
    expect(target).toContain('/vie-admin/503?');
    expect(target).toContain('from=%2Fvie-admin%2Fsettings');
  });

  it('redirects to /503 on ERR_NETWORK when X-Fatal-On-Down header is set', async () => {
    const onRejected = getResponseRejectedHandler();
    const err = {
      config: {
        method: 'get',
        url: '/orders',
        headers: { 'X-Fatal-On-Down': '1' },
      } as unknown as InternalAxiosRequestConfig,
      code: 'ERR_NETWORK',
      message: 'Network Error',
    } as unknown as AxiosError;

    await expect(onRejected(err)).rejects.toBe(err);
    expect(assignMock).toHaveBeenCalledTimes(1);
    expect(assignMock.mock.calls[0][0]).toContain('/vie-admin/503?');
  });
});
