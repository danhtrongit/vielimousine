import type { ApiError, Envelope } from '@/types/envelope';
import type { ExternalTokens } from '@/types/apiKey';
import type { PreparedRequest } from './request';

/**
 * HTTP client tách biệt cho bảng thử API.
 *
 * Cố ý dùng fetch thay vì axios `api`: interceptor ở đó tự gắn Authorization của phiên quản trị
 * và đăng xuất người dùng khi gặp 401. Tại đây `credentials: 'omit'` bảo đảm cookie không được gửi
 * và Set-Cookie trả về bị bỏ qua, nên thử một thông tin xác thực khác không động đến phiên hiện tại.
 */
export const CONSOLE_BASE_PATH = '/wp-json/vie/v1';

export type ConsoleCredential =
  | { kind: 'none' }
  | { kind: 'bearer'; token: string }
  | { kind: 'apiKey'; key: string };

export interface ConsoleResponse {
  ok: boolean;
  status: number;
  statusText: string;
  durationMs: number;
  size: number;
  headers: Array<[string, string]>;
  contentType: string;
  kind: 'json' | 'text' | 'file' | 'empty';
  /** Nội dung đã định dạng để hiển thị (json/text). */
  text: string;
  json: unknown;
  blob: Blob | null;
  filename: string | null;
}

export class ConsoleNetworkError extends Error {
  constructor(message: string, readonly aborted = false) { super(message); }
}

const CREDENTIAL_HEADERS = new Set(['authorization', 'x-api-key', 'cookie', 'x-wp-nonce']);

function buildHeaders(request: PreparedRequest, credential: ConsoleCredential): Headers {
  const headers = new Headers();
  for (const [name, value] of Object.entries(request.headers)) {
    // Xác thực chỉ đến từ lựa chọn của người dùng, không từ tham số header của endpoint.
    if (!CREDENTIAL_HEADERS.has(name.toLowerCase())) headers.set(name, value);
  }
  if (credential.kind === 'bearer') headers.set('Authorization', `Bearer ${credential.token}`);
  if (credential.kind === 'apiKey') headers.set('X-API-Key', credential.key);
  return headers;
}

export function filenameFromDisposition(value: string | null): string | null {
  if (!value) return null;
  const encoded = /filename\*\s*=\s*(?:UTF-8|utf-8)''([^;]+)/.exec(value)?.[1];
  if (encoded) {
    try { return safeName(decodeURIComponent(encoded.trim())); } catch { /* dùng filename thường */ }
  }
  const plain = /filename\s*=\s*(?:"([^"]*)"|([^;]+))/.exec(value);
  const name = plain?.[1] ?? plain?.[2]?.trim();
  return name ? safeName(name) : null;
}

const safeName = (name: string) => name.replace(/[/\\]/g, '_');

const isJson = (type: string) => /[/+]json\b/i.test(type);
const isText = (type: string) => /^text\/|xml|javascript|x-www-form-urlencoded/i.test(type);

async function describeResponse(res: Response, blob: Blob, durationMs: number): Promise<ConsoleResponse> {
  const contentType = res.headers.get('content-type') ?? '';
  const disposition = res.headers.get('content-disposition');
  const out: ConsoleResponse = {
    ok: res.ok,
    status: res.status,
    statusText: res.statusText,
    durationMs,
    size: blob.size,
    headers: [...res.headers.entries()],
    contentType,
    kind: 'empty',
    text: '',
    json: undefined,
    blob,
    filename: filenameFromDisposition(disposition),
  };
  if (blob.size === 0) return { ...out, blob: null };
  const isAttachment = /^\s*attachment/i.test(disposition ?? '');
  if (isJson(contentType)) {
    const raw = await blob.text();
    try {
      out.json = JSON.parse(raw);
      return { ...out, kind: 'json', text: JSON.stringify(out.json, null, 2) };
    } catch {
      return { ...out, kind: 'text', text: raw };
    }
  }
  if (!isAttachment && (isText(contentType) || !contentType)) {
    return { ...out, kind: 'text', text: await blob.text() };
  }
  return { ...out, kind: 'file' };
}

export async function sendConsoleRequest(
  request: PreparedRequest,
  credential: ConsoleCredential,
  signal?: AbortSignal,
): Promise<ConsoleResponse> {
  const headers = buildHeaders(request, credential);
  const startedAt = performance.now();
  let res: Response;
  let blob: Blob;
  try {
    res = await fetch(CONSOLE_BASE_PATH + request.path, {
      method: request.method,
      headers,
      body: request.body,
      credentials: 'omit',
      cache: 'no-store',
      // Không đi theo chuyển hướng: tránh mang khóa API sang địa chỉ khác.
      redirect: 'manual',
      signal,
    });
    if (res.type === 'opaqueredirect') {
      throw new ConsoleNetworkError('Máy chủ trả về chuyển hướng. Bảng thử không đi theo chuyển hướng để bảo vệ thông tin xác thực.');
    }
    blob = await res.blob();
  } catch (e) {
    if (e instanceof ConsoleNetworkError) throw e;
    if ((e as Error)?.name === 'AbortError') throw new ConsoleNetworkError('Đã hủy yêu cầu.', true);
    throw new ConsoleNetworkError('Không kết nối được tới máy chủ. Kiểm tra mạng rồi gửi lại.');
  }
  return describeResponse(res, blob, Math.round(performance.now() - startedAt));
}

/** Số giây phải chờ theo header Retry-After (dạng số hoặc ngày HTTP). */
export function retryAfterSeconds(response: Pick<ConsoleResponse, 'headers'>): number | null {
  const raw = response.headers.find(([k]) => k.toLowerCase() === 'retry-after')?.[1];
  if (!raw) return null;
  const seconds = /^\d+$/.test(raw) ? Number(raw) : Math.ceil((Date.parse(raw) - Date.now()) / 1000);
  return Number.isFinite(seconds) && seconds > 0 ? seconds : null;
}

export class ConsoleApiError extends Error {
  constructor(
    message: string, readonly status: number, readonly code: string | null, readonly retryAfter: number | null = null,
  ) { super(message); }
}

async function postAuth<T>(path: string, payload: Record<string, string>): Promise<T> {
  const res = await sendConsoleRequest({
    method: 'POST',
    path,
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  }, { kind: 'none' });
  const envelope = res.json as Partial<Envelope<T>> | undefined;
  if (!res.ok || !envelope?.success || !envelope.data) {
    const error = (envelope?.errors as ApiError[] | null | undefined)?.[0];
    throw new ConsoleApiError(error?.message ?? `Máy chủ trả về lỗi ${res.status}.`, res.status, error?.code ?? null, retryAfterSeconds(res));
  }
  return envelope.data;
}

/** Luồng token cho hệ thống bên ngoài. Tách khỏi phiên cookie của trang quản trị. */
export const externalTokenApi = {
  issue: (username: string, password: string) =>
    postAuth<ExternalTokens>('/auth/token', { username, password }),
  refresh: (refreshToken: string) =>
    postAuth<ExternalTokens>('/auth/token/refresh', { refresh_token: refreshToken }),
  revoke: (refreshToken: string) =>
    postAuth<{ revoked: boolean }>('/auth/token/revoke', { refresh_token: refreshToken }),
};
