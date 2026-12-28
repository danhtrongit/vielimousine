// @vitest-environment node
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  ConsoleApiError, ConsoleNetworkError, externalTokenApi, filenameFromDisposition, sendConsoleRequest,
} from './consoleClient';
import type { PreparedRequest } from './request';

const fetchMock = vi.fn();
const get: PreparedRequest = { method: 'GET', path: '/orders', headers: { Accept: '*/*' }, body: null };

const reply = (body: BodyInit | null, init: ResponseInit = {}) => new Response(body, init);
const sentHeaders = () => (fetchMock.mock.calls[0][1] as RequestInit).headers as Headers;

describe('console client isolation', () => {
  beforeEach(() => {
    fetchMock.mockReset();
    vi.stubGlobal('fetch', fetchMock);
  });
  afterEach(() => vi.unstubAllGlobals());

  it('never sends cookies and never follows redirects', async () => {
    fetchMock.mockResolvedValue(reply('{}', { headers: { 'content-type': 'application/json' } }));
    await sendConsoleRequest(get, { kind: 'none' });
    expect(fetchMock.mock.calls[0][0]).toBe('/wp-json/vie/v1/orders');
    expect(fetchMock.mock.calls[0][1]).toMatchObject({ credentials: 'omit', redirect: 'manual' });
    expect(sentHeaders().has('authorization')).toBe(false);
    expect(sentHeaders().has('x-api-key')).toBe(false);
  });

  it('sends only the chosen credential', async () => {
    fetchMock.mockImplementation(async () => reply('{}'));
    await sendConsoleRequest(get, { kind: 'apiKey', key: 'vie_test' });
    expect(sentHeaders().get('x-api-key')).toBe('vie_test');
    expect(sentHeaders().has('authorization')).toBe(false);
    fetchMock.mockClear();
    await sendConsoleRequest(get, { kind: 'bearer', token: 'tok' });
    expect(sentHeaders().get('authorization')).toBe('Bearer tok');
    expect(sentHeaders().has('x-api-key')).toBe(false);
  });

  it('ignores credential headers coming from endpoint parameters', async () => {
    fetchMock.mockResolvedValue(reply('{}'));
    await sendConsoleRequest({ ...get, headers: { Authorization: 'Bearer stolen', 'X-Api-Key': 'x' } }, { kind: 'none' });
    expect([...sentHeaders().keys()]).toEqual([]);
  });

  it('returns a 401 as a normal response', async () => {
    fetchMock.mockResolvedValue(reply('{"success":false}', { status: 401, headers: { 'content-type': 'application/json' } }));
    const res = await sendConsoleRequest(get, { kind: 'apiKey', key: 'vie_bad' });
    expect(res).toMatchObject({ ok: false, status: 401, kind: 'json', json: { success: false } });
  });

  it('treats PDF as a file and HTML as text', async () => {
    fetchMock.mockResolvedValueOnce(reply('%PDF', {
      headers: { 'content-type': 'application/pdf', 'content-disposition': 'inline; filename="hoa-don.pdf"' },
    }));
    expect(await sendConsoleRequest(get, { kind: 'none' })).toMatchObject({ kind: 'file', filename: 'hoa-don.pdf' });
    fetchMock.mockResolvedValueOnce(reply('<b>x</b>', { headers: { 'content-type': 'text/html' } }));
    expect(await sendConsoleRequest(get, { kind: 'none' })).toMatchObject({ kind: 'text', text: '<b>x</b>' });
  });

  it('handles an empty response', async () => {
    fetchMock.mockResolvedValue(reply(null, { status: 204 }));
    expect(await sendConsoleRequest(get, { kind: 'none' })).toMatchObject({ kind: 'empty', blob: null });
  });

  it('separates a cancelled request from a network failure', async () => {
    fetchMock.mockRejectedValueOnce(new DOMException('x', 'AbortError'));
    await expect(sendConsoleRequest(get, { kind: 'none' })).rejects.toMatchObject({ aborted: true });
    fetchMock.mockRejectedValueOnce(new TypeError('Failed to fetch'));
    await expect(sendConsoleRequest(get, { kind: 'none' })).rejects.toBeInstanceOf(ConsoleNetworkError);
  });

  it('exposes the server message and Retry-After when a token request is refused', async () => {
    fetchMock.mockResolvedValue(reply(
      JSON.stringify({ success: false, data: null, errors: [{ code: 'rate_limited', field: null, message: 'Chờ chút' }] }),
      { status: 429, headers: { 'content-type': 'application/json', 'retry-after': '30' } },
    ));
    const error = await externalTokenApi.issue('a', 'b').catch((e: unknown) => e);
    expect(error).toBeInstanceOf(ConsoleApiError);
    expect(error).toMatchObject({ status: 429, code: 'rate_limited', retryAfter: 30, message: 'Chờ chút' });
  });
});

describe('filenameFromDisposition', () => {
  it('prefers the encoded name and removes path separators', () => {
    expect(filenameFromDisposition("attachment; filename=\"x.pdf\"; filename*=UTF-8''ho%C3%A1%20%C4%91%C6%A1n.pdf")).toBe('hoá đơn.pdf');
    expect(filenameFromDisposition('attachment; filename="../../a.pdf"')).toBe('.._.._a.pdf');
    expect(filenameFromDisposition(null)).toBeNull();
  });
});
