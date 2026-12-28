import { describe, expect, it } from 'vitest';
import type { ApiKey, ApiKeyScope } from '@/types/apiKey';
import { keyStatus, sensitiveWarning } from './apiKeyDisplay';

const key = (patch: Partial<ApiKey>): ApiKey => ({
  id: 1, name: 'A', prefix: 'vie_AbC1', scopes: [], status: 'active', expires_at: null, last_used_at: null,
  last_used_ip: null, created_at: '2026-01-01 08:00:00', created_by: null, revoked_at: null, ...patch,
});
const scope = (k: string, sensitive: boolean): ApiKeyScope => ({
  key: k, resource: k.split(':')[0], access: k.split(':')[1] as 'read' | 'write', label: k, description: '', sensitive,
});

describe('keyStatus', () => {
  const now = new Date(2026, 0, 10, 23, 30);
  it('warns during the last 7 calendar days', () => {
    expect(keyStatus(key({ expires_at: '2026-01-17' }), now).label).toBe('Sắp hết hạn');
    expect(keyStatus(key({ expires_at: '2026-01-18' }), now).label).toBe('Đang hoạt động');
    expect(keyStatus(key({}), now).label).toBe('Đang hoạt động');
  });
  it('trusts the server for expired and revoked', () => {
    expect(keyStatus(key({ status: 'expired', expires_at: '2026-01-09' }), now).label).toBe('Đã hết hạn');
    expect(keyStatus(key({ status: 'revoked' }), now).label).toBe('Đã thu hồi');
  });
});

describe('sensitiveWarning', () => {
  const scopes = [scope('orders:read', true), scope('orders:write', true), scope('hotels:read', false)];
  it('is silent without sensitive scopes and picks the verb by access', () => {
    expect(sensitiveWarning(scopes, ['hotels:read'])).toBe('');
    expect(sensitiveWarning(scopes, ['orders:read'])).toContain('đọc được');
    expect(sensitiveWarning(scopes, ['orders:write'])).toContain('thay đổi được');
    expect(sensitiveWarning(scopes, ['orders:read', 'orders:write'])).toContain('truy cập được');
  });
});
