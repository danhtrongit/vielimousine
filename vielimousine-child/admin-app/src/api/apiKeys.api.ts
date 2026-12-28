import { api } from './client';
import type { Envelope } from '@/types/envelope';
import type { ApiKey, ApiKeyScope, CreateApiKeyPayload, CreatedApiKey } from '@/types/apiKey';

export const apiKeysApi = {
  list: () => api.get<Envelope<ApiKey[]>>('/api-keys').then((r) => r.data),
  scopes: () => api.get<Envelope<ApiKeyScope[]>>('/api-keys/scopes').then((r) => r.data),
  create: (body: CreateApiKeyPayload) =>
    api.post<Envelope<CreatedApiKey>>('/api-keys', body).then((r) => r.data),
  revoke: (id: number) => api.post<Envelope<ApiKey>>(`/api-keys/${id}/revoke`).then((r) => r.data),
};
