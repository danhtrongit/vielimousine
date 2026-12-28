import axios, { AxiosError, type InternalAxiosRequestConfig } from 'axios';
import { useAuthStore } from '@/stores/auth.store';

export const api = axios.create({
  baseURL: '/wp-json/vie/v1',
  withCredentials: true,
  headers: { 'Content-Type': 'application/json' },
});

let refreshing: Promise<void> | null = null;

/** Làm mới phiên quản trị. Mọi nơi dùng chung một lượt gọi vì refresh token bị xoay sau mỗi lần dùng. */
export function refreshSession(): Promise<void> {
  if (!refreshing) {
    refreshing = useAuthStore().refresh().finally(() => { refreshing = null; });
  }
  return refreshing;
}

type FatalConfig = InternalAxiosRequestConfig & { _retry?: boolean; _fatalOnDown?: boolean };

function readFatalHeader(config: InternalAxiosRequestConfig | undefined): boolean {
  const h = config?.headers as (Record<string, unknown> & { get?: (k: string) => unknown }) | undefined;
  const v = typeof h?.get === 'function' ? h.get('X-Fatal-On-Down') : h?.['X-Fatal-On-Down'];
  return Boolean(v);
}

function isFatalOnDown(config: FatalConfig | undefined): boolean {
  if (!config) return false;
  if (config._fatalOnDown || readFatalHeader(config)) return true;
  const method = (config.method ?? 'get').toLowerCase();
  const url = config.url ?? '';
  return method === 'get' && (url === '/health' || url.startsWith('/health?') || url === '/auth/me');
}

api.interceptors.request.use((config) => {
  const auth = useAuthStore();
  if (auth.accessToken) {
    config.headers.Authorization = `Bearer ${auth.accessToken}`;
  }
  if (readFatalHeader(config)) {
    (config as FatalConfig)._fatalOnDown = true;
    if (typeof (config.headers as { delete?: (k: string) => void }).delete === 'function') {
      (config.headers as { delete: (k: string) => void }).delete('X-Fatal-On-Down');
    } else {
      delete (config.headers as Record<string, unknown>)['X-Fatal-On-Down'];
    }
  }
  return config;
});

api.interceptors.response.use(
  (resp) => resp,
  async (err: AxiosError) => {
    const config = err.config as FatalConfig | undefined;
    const status = err.response?.status;

    if (status === 401 && config && !config._retry && !config.url?.includes('/auth/')) {
      config._retry = true;
      try {
        await refreshSession();
        return api(config);
      } catch {
        const auth = useAuthStore();
        auth.clear();
        if (!location.pathname.endsWith('/login')) {
          location.assign('/vie-admin/login');
        }
      }
    }

    // Chỉ chuyển sang /503 cho các call bootstrap/health (hoặc có X-Fatal-On-Down) khi mất mạng hoặc 502/503/504.
    // Các lỗi 500 hoặc lỗi trên thao tác thường được trả về để view hiển thị toast qua notify.apiError.
    const networkDown = !err.response && (err.code === 'ERR_NETWORK' || err.code === 'ECONNABORTED');
    const gatewayDown = status === 502 || status === 503 || status === 504;
    const onErrorPage = location.pathname.endsWith('/503');

    if ((networkDown || gatewayDown) && isFatalOnDown(config) && !onErrorPage) {
      const reason = networkDown
        ? 'Không kết nối được tới máy chủ.'
        : `Máy chủ trả về lỗi ${status}.`;
      const from = location.pathname + location.search;
      const qs = new URLSearchParams({ reason });
      if (from.startsWith('/vie-admin/') && !from.startsWith('/vie-admin/503')) {
        qs.set('from', from);
      }
      location.assign(`/vie-admin/503?${qs.toString()}`);
    }

    return Promise.reject(err);
  }
);
