export type ApiKeyStatus = 'active' | 'expired' | 'revoked';

export interface ApiKey {
  id: number;
  name: string;
  prefix: string;
  scopes: string[];
  status: ApiKeyStatus;
  expires_at: string | null;
  last_used_at: string | null;
  last_used_ip: string | null;
  created_at: string;
  created_by: { id: number; display_name: string } | null;
  revoked_at: string | null;
}

/** Chỉ có trong phản hồi tạo khóa: `key` là bản rõ, máy chủ không trả lại lần thứ hai. */
export interface CreatedApiKey extends ApiKey {
  key: string;
}

export interface ApiKeyScope {
  key: string;
  resource: string;
  access: 'read' | 'write';
  label: string;
  description: string;
  sensitive: boolean;
}

export interface CreateApiKeyPayload {
  name: string;
  scopes: string[];
  /** YYYY-MM-DD, hoặc null khi khóa không hết hạn. */
  expires_at: string | null;
}

/** Kết quả của POST /auth/token và /auth/token/refresh. */
export interface ExternalTokens {
  access_token: string;
  refresh_token: string;
  token_type: string;
  expires_in: number;
  refresh_expires_in: number;
  user: { id: number; username?: string; display_name?: string };
}
