import { computed, inject, provide, reactive, ref, shallowReactive, shallowRef, type InjectionKey } from 'vue';
import type { AxiosError } from 'axios';
import { refreshSession } from '@/api/client';
import { docsApi } from '@/api/docs.api';
import { useAuthStore } from '@/stores/auth.store';
import type { ExternalTokens } from '@/types/apiKey';
import {
  ConsoleNetworkError, externalTokenApi, retryAfterSeconds, sendConsoleRequest, type ConsoleCredential, type ConsoleResponse,
} from '@/services/api-docs/consoleClient';
import { loadErrorMessage } from '@/services/api-docs/errors';
import { parseOpenApi, type ApiOperation, type ApiReference } from '@/services/api-docs/parseOpenApi';
import { createDraft, type PreparedRequest, type RequestDraft } from '@/services/api-docs/request';
import type { SnippetAuth, SnippetLang } from '@/services/api-docs/snippets';

export type CredentialMode = 'session' | 'apiKey' | 'token';

export interface HeldTokens {
  access: string;
  refresh: string | null;
  /** null khi token được dán vào: không biết hạn dùng. */
  expiresAt: number | null;
}

export interface RunState {
  status: 'running' | 'done' | 'error' | 'cancelled';
  response: ConsoleResponse | null;
  error: string;
  sentAt: number;
  /** Cách xác thực đã dùng cho chính lần gửi này. */
  mode: CredentialMode;
  /** Thời điểm được gửi lại sau 429. */
  retryAt: number | null;
}

/** Khóa và token đi trong header nên chỉ nhận ký tự ASCII in được, không khoảng trắng. */
export const isHeaderSafe = (value: string): boolean => /^[\x21-\x7e]+$/.test(value);

const SESSION_REFRESH_MARGIN_MS = 30_000;

/**
 * Trạng thái dùng chung của trang /api-docs. Chỉ nằm trong bộ nhớ và mất khi rời trang:
 * thông tin xác thực ở đây không được ghi vào localStorage, URL hay store toàn cục.
 */
export function createApiDocsSession() {
  const auth = useAuthStore();

  // ---- Tài liệu OpenAPI ----
  const reference = shallowRef<ApiReference | null>(null);
  const specStatus = ref<'idle' | 'loading' | 'ready' | 'error'>('idle');
  const specError = ref('');

  async function loadSpec(force = false): Promise<void> {
    if (specStatus.value === 'loading' || (specStatus.value === 'ready' && !force)) return;
    specStatus.value = 'loading';
    specError.value = '';
    try {
      reference.value = parseOpenApi(await docsApi.openapi());
      specStatus.value = 'ready';
    } catch (e) {
      specError.value = (e as AxiosError).response?.status === 403
        ? 'Bạn không có quyền xem tài liệu API.'
        : loadErrorMessage(e);
      specStatus.value = 'error';
    }
  }

  // ---- Thông tin xác thực ----
  let disposed = false;
  const credential = reactive({
    mode: 'session' as CredentialMode,
    apiKey: '',
    tokens: null as HeldTokens | null,
  });

  function setTokens(tokens: ExternalTokens): void {
    if (disposed) return;
    credential.tokens = {
      access: tokens.access_token,
      refresh: tokens.refresh_token,
      expiresAt: Date.now() + tokens.expires_in * 1000,
    };
  }
  async function issueTokens(username: string, password: string): Promise<void> {
    setTokens(await externalTokenApi.issue(username, password));
  }
  async function refreshTokens(): Promise<void> {
    const current = credential.tokens?.refresh;
    if (current) setTokens(await externalTokenApi.refresh(current));
  }
  async function revokeTokens(): Promise<void> {
    const current = credential.tokens?.refresh;
    if (current) await externalTokenApi.revoke(current);
    credential.tokens = null;
  }

  const apiKeyLabel = computed(() => (credential.apiKey ? `${credential.apiKey.slice(0, 8)}…` : ''));
  const credentialLabel = computed(() => {
    if (credential.mode === 'apiKey') return `Khóa ${apiKeyLabel.value}`;
    return credential.mode === 'token' ? 'Access token' : 'Phiên hiện tại';
  });

  async function resolveCredential(op: ApiOperation): Promise<ConsoleCredential> {
    if (op.auth !== 'user') return { kind: 'none' };
    if (credential.mode === 'apiKey') return { kind: 'apiKey', key: credential.apiKey };
    if (credential.mode === 'token') return { kind: 'bearer', token: credential.tokens?.access ?? '' };
    if (auth.expiresAt - Date.now() < SESSION_REFRESH_MARGIN_MS) await refreshSession();
    if (!auth.accessToken) throw new Error('no session');
    return { kind: 'bearer', token: auth.accessToken };
  }

  // ---- Yêu cầu đang soạn và phản hồi, theo từng endpoint ----
  const drafts = reactive(new Map<string, RequestDraft>());
  const runs = shallowReactive(new Map<string, RunState>());
  const controllers = new Map<string, AbortController>();

  function draftFor(op: ApiOperation): RequestDraft {
    if (!drafts.has(op.id) && reference.value) drafts.set(op.id, createDraft(reference.value, op));
    return drafts.get(op.id)!;
  }
  function resetDraft(op: ApiOperation, contentType?: string | null): void {
    if (reference.value) drafts.set(op.id, createDraft(reference.value, op, { contentType }));
  }

  async function send(op: ApiOperation, request: PreparedRequest): Promise<void> {
    if (runs.get(op.id)?.status === 'running') return;
    const controller = new AbortController();
    controllers.set(op.id, controller);
    const previous = runs.get(op.id)?.response ?? null;
    const base: RunState = { status: 'running', response: previous, error: '', sentAt: Date.now(), mode: credential.mode, retryAt: null };
    runs.set(op.id, base);

    const finish = (patch: Partial<RunState>) => {
      controllers.delete(op.id);
      if (!disposed) runs.set(op.id, { ...base, response: null, ...patch });
    };

    let sendWith: ConsoleCredential;
    try {
      sendWith = await resolveCredential(op);
    } catch {
      finish({ status: 'error', error: 'Phiên quản trị đã hết hạn. Hãy đăng nhập lại rồi thử lại.' });
      return;
    }
    try {
      const response = await sendConsoleRequest(request, sendWith, controller.signal);
      const wait = response.status === 429 ? retryAfterSeconds(response) : null;
      finish({ status: 'done', response, retryAt: wait === null ? null : Date.now() + wait * 1000 });
    } catch (e) {
      const err = e as ConsoleNetworkError;
      if (err.aborted) {
        finish({
          status: 'cancelled',
          error: request.method === 'GET'
            ? 'Đã hủy yêu cầu.'
            : 'Đã hủy. Máy chủ có thể vẫn đã xử lý yêu cầu.',
        });
      } else {
        finish({ status: 'error', error: err.message });
      }
    }
  }

  const cancel = (op: ApiOperation) => controllers.get(op.id)?.abort();

  // ---- Lựa chọn hiển thị giữ nguyên khi đổi endpoint ----
  const snippetLang = ref<SnippetLang>('curl');
  const snippetAuth = ref<SnippetAuth>('apiKey');

  function destroy(): void {
    disposed = true;
    controllers.forEach((c) => c.abort());
    controllers.clear();
    credential.apiKey = '';
    credential.tokens = null;
    credential.mode = 'session';
    drafts.clear();
    runs.clear();
  }

  return {
    reference, specStatus, specError, loadSpec,
    credential, apiKeyLabel, credentialLabel, issueTokens, refreshTokens, revokeTokens,
    runs, draftFor, resetDraft, send, cancel,
    snippetLang, snippetAuth,
    destroy,
  };
}

export type ApiDocsSession = ReturnType<typeof createApiDocsSession>;
const KEY: InjectionKey<ApiDocsSession> = Symbol('api-docs-session');

export function provideApiDocsSession(session: ApiDocsSession): void {
  provide(KEY, session);
}
export function useApiDocsSession(): ApiDocsSession {
  const session = inject(KEY);
  if (!session) throw new Error('useApiDocsSession phải nằm trong ApiDocsView');
  return session;
}
