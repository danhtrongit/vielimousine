import { beforeEach, describe, expect, it, vi } from 'vitest';

const { send, refreshSession, auth, issue } = vi.hoisted(() => ({
  send: vi.fn(),
  refreshSession: vi.fn(),
  issue: vi.fn(),
  auth: { accessToken: 'dash', expiresAt: 0, user: { display_name: 'QA' } },
}));
vi.mock('@/stores/auth.store', () => ({ useAuthStore: () => auth }));
vi.mock('@/api/client', () => ({ refreshSession }));
vi.mock('@/api/docs.api', async () => {
  const { openApiFixture } = await import('@/services/api-docs/openapi.fixture');
  return { docsApi: { openapi: vi.fn().mockResolvedValue(openApiFixture) } };
});
vi.mock('@/services/api-docs/consoleClient', async (original) => ({
  ...(await original<typeof import('@/services/api-docs/consoleClient')>()),
  sendConsoleRequest: send,
  externalTokenApi: { issue, refresh: vi.fn(), revoke: vi.fn() },
}));

import { createApiDocsSession } from './useApiDocsSession';

const response = { status: 200, headers: [], ok: true };
const request = { method: 'GET' as const, path: '/orders', headers: {}, body: null };

async function setup() {
  const session = createApiDocsSession();
  await session.loadSpec();
  const op = (id: string) => session.reference.value!.operations.find((o) => o.id === id)!;
  return { session, op };
}

describe('useApiDocsSession', () => {
  beforeEach(() => {
    send.mockReset().mockResolvedValue(response);
    refreshSession.mockReset().mockResolvedValue(undefined);
    issue.mockReset();
    auth.expiresAt = Date.now() + 600_000;
  });

  it('uses the dashboard token only in session mode', async () => {
    const { session, op } = await setup();
    await session.send(op('listOrders'), request);
    expect(send.mock.calls[0][1]).toEqual({ kind: 'bearer', token: 'dash' });
    session.credential.mode = 'apiKey';
    session.credential.apiKey = 'vie_x';
    await session.send(op('listOrders'), request);
    expect(send.mock.calls[1][1]).toEqual({ kind: 'apiKey', key: 'vie_x' });
    expect(refreshSession).not.toHaveBeenCalled();
  });

  it('sends no credential to a public endpoint, whatever is selected', async () => {
    const { session, op } = await setup();
    session.credential.mode = 'apiKey';
    session.credential.apiKey = 'vie_x';
    await session.send(op('login'), request);
    expect(send.mock.calls[0][1]).toEqual({ kind: 'none' });
  });

  it('refreshes a dashboard token that is about to expire, and reports a dead session inline', async () => {
    const { session, op } = await setup();
    auth.expiresAt = Date.now() + 1000;
    await session.send(op('listOrders'), request);
    expect(refreshSession).toHaveBeenCalledTimes(1);
    refreshSession.mockRejectedValue(new Error('401'));
    await session.send(op('listOrders'), request);
    expect(send).toHaveBeenCalledTimes(1);
    expect(session.runs.get('listOrders')?.status).toBe('error');
  });

  it('files a late response under the endpoint that sent it', async () => {
    const { session, op } = await setup();
    let resolve!: (v: unknown) => void;
    send.mockReturnValueOnce(new Promise((r) => { resolve = r; }));
    const slow = session.send(op('listOrders'), request);
    await session.send(op('getCustomer'), request);
    resolve({ ...response, status: 201 });
    await slow;
    expect(session.runs.get('getCustomer')?.response?.status).toBe(200);
    expect(session.runs.get('listOrders')?.response?.status).toBe(201);
  });

  it('forgets every secret on destroy, including tokens that arrive afterwards', async () => {
    const { session } = await setup();
    session.credential.apiKey = 'vie_x';
    let resolve!: (v: unknown) => void;
    issue.mockReturnValueOnce(new Promise((r) => { resolve = r; }));
    const pending = session.issueTokens('u', 'p');
    session.destroy();
    resolve({ access_token: 'a', refresh_token: 'r', expires_in: 900 });
    await pending;
    expect(session.credential).toMatchObject({ apiKey: '', tokens: null, mode: 'session' });
    expect(session.runs.size).toBe(0);
    expect(JSON.stringify({ ...localStorage, ...sessionStorage })).not.toContain('vie_x');
  });

  it('turns Retry-After on a 429 into a wait', async () => {
    const { session, op } = await setup();
    send.mockResolvedValue({ status: 429, headers: [['Retry-After', '20']], ok: false });
    await session.send(op('listOrders'), request);
    const wait = session.runs.get('listOrders')!.retryAt! - Date.now();
    expect(wait).toBeGreaterThan(18_000);
    expect(wait).toBeLessThanOrEqual(20_000);
  });
});
