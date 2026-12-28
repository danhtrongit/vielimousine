import { formatDate } from '@/composables/useFormat';
import type { ApiKey, ApiKeyScope } from '@/types/apiKey';
import type { TagSeverity } from './display';

const EXPIRING_DAYS = 7;

/** "YYYY-MM-DD" là ngày theo lịch, không phải nửa đêm UTC, nên phải dựng theo giờ địa phương. */
export function parseYmd(value: string): Date {
  const [y, m, d] = value.slice(0, 10).split('-').map(Number);
  return new Date(y, m - 1, d);
}

export function formatYmd(value: string | null): string {
  return value ? parseYmd(value).toLocaleDateString('vi-VN', { year: 'numeric', month: '2-digit', day: '2-digit' }) : '';
}

export function keyStatus(key: ApiKey, now = new Date()): { label: string; severity: TagSeverity; note: string } {
  if (key.status === 'revoked') return { label: 'Đã thu hồi', severity: 'danger', note: key.revoked_at ? formatDate(key.revoked_at) : '' };
  if (key.status === 'expired') return { label: 'Đã hết hạn', severity: 'secondary', note: '' };
  if (key.expires_at) {
    const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    const days = Math.round((parseYmd(key.expires_at).getTime() - today.getTime()) / 86_400_000);
    if (days <= EXPIRING_DAYS) return { label: 'Sắp hết hạn', severity: 'warning', note: '' };
  }
  return { label: 'Đang hoạt động', severity: 'success', note: '' };
}

export interface ScopeGroup { resource: string; scopes: ApiKeyScope[] }

export function groupScopes(scopes: ApiKeyScope[]): ScopeGroup[] {
  const map = new Map<string, ApiKeyScope[]>();
  for (const s of scopes) map.set(s.resource, [...(map.get(s.resource) ?? []), s]);
  return [...map].map(([resource, list]) => ({ resource, scopes: list }));
}

export function sensitiveWarning(scopes: ApiKeyScope[], selected: string[]): string {
  const picked = scopes.filter((s) => s.sensitive && selected.includes(s.key));
  if (!picked.length) return '';
  const reads = picked.some((s) => s.access === 'read');
  const writes = picked.some((s) => s.access === 'write');
  const verb = reads && writes ? 'truy cập được' : writes ? 'thay đổi được' : 'đọc được';
  return `Khóa này ${verb} dữ liệu nhạy cảm: ${picked.map((s) => s.label).join(', ')}. Chỉ cấp khi hệ thống thật sự cần.`;
}
