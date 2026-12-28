import { api } from './client';
import type { OpenApiDocument } from '@/types/openapi';

export const docsApi = {
  /** Trả về tài liệu OpenAPI thô, không bọc trong envelope. */
  openapi: () => api.get<OpenApiDocument>('/docs/openapi').then((r) => r.data),
};
