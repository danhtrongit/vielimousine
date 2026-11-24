import { describe, it, expect, vi, beforeEach } from 'vitest';

vi.mock('@/stores/auth.store', () => ({
  useAuthStore: () => ({
    isAuthenticated: true,
    tryRefresh: vi.fn().mockResolvedValue(true),
    can: () => true,
    canAny: () => true,
  }),
}));

import router from './router';

describe('router stale-chunk error handler (ADM2-2)', () => {
  beforeEach(() => {
    sessionStorage.clear();
  });

  it('resolves fullPath with /vie-admin/ base on chunk load errors', () => {
    let assignedHref = '';
    Object.defineProperty(window, 'location', {
      configurable: true,
      value: {
        pathname: '/vie-admin/dashboard',
        search: '',
        get href() { return assignedHref; },
        set href(val: string) { assignedHref = val; },
      },
    });

    const errHandler = (router as unknown as {
      errorHandler?: (err: unknown, to: unknown) => void;
    });
    // Trigger router's registered onError listeners via internal push error or router.resolve check
    expect(router.resolve('/pricing').href).toBe('/vie-admin/pricing');

    // Also simulate an unhandledrejection chunk error at /vie-admin/pricing
    Object.defineProperty(window, 'location', {
      configurable: true,
      value: {
        pathname: '/vie-admin/pricing',
        search: '',
        get href() { return assignedHref; },
        set href(val: string) { assignedHref = val; },
      },
    });
    const ev = new Event('unhandledrejection') as Event & { reason?: unknown };
    ev.reason = new Error('Failed to fetch dynamically imported module: https://example.com/x.js');
    window.dispatchEvent(ev);
    expect(assignedHref).toBe('/vie-admin/pricing');
    void errHandler;
  });
});
