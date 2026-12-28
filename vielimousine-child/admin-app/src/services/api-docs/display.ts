import type { OperationAuth } from '@/types/openapi';

/** Thuộc tính nút đóng của Dialog/Drawer; giữ kiểu mặc định của PrimeVue, đổi nhãn sang tiếng Việt. */
export const CLOSE_BUTTON = { severity: 'secondary', text: true, rounded: true, 'aria-label': 'Đóng' };

export type TagSeverity = 'success' | 'info' | 'warning' | 'danger' | 'secondary';

export const AUTH_TAGS: Record<OperationAuth, { label: string; severity: TagSeverity }> = {
  public: { label: 'Công khai', severity: 'secondary' },
  user: { label: 'Cần đăng nhập', severity: 'info' },
  signature: { label: 'Xác thực bằng chữ ký', severity: 'warning' },
};

export function statusSeverity(status: number): TagSeverity {
  if (status >= 500) return 'danger';
  if (status >= 400) return 'warning';
  if (status >= 300) return 'info';
  return 'success';
}

const STATUS_NAMES: Record<string, string> = {
  200: 'Thành công', 201: 'Đã tạo', 202: 'Đã nhận', 204: 'Không có nội dung', 302: 'Chuyển hướng',
  400: 'Yêu cầu sai định dạng', 401: 'Chưa xác thực', 403: 'Không đủ quyền', 404: 'Không tìm thấy',
  409: 'Xung đột', 422: 'Dữ liệu không hợp lệ', 429: 'Gửi quá nhiều yêu cầu', 500: 'Lỗi máy chủ',
};
export const statusName = (status: string): string => STATUS_NAMES[status] ?? '';

export function formatBytes(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

export function downloadBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

export type JsonTokenKind = 'key' | 'string' | 'literal' | 'plain';
export interface JsonToken { kind: JsonTokenKind; text: string }

/** Tách JSON thành token để tô màu bằng text node, không cần v-html. */
export function tokenizeJson(text: string): JsonToken[] {
  const re = /("(?:\\.|[^"\\])*")(\s*:)?|\b(?:true|false|null)\b|-?\b\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/g;
  const out: JsonToken[] = [];
  let last = 0;
  for (const m of text.matchAll(re)) {
    if (m.index > last) out.push({ kind: 'plain', text: text.slice(last, m.index) });
    if (m[1]) {
      out.push({ kind: m[2] ? 'key' : 'string', text: m[1] });
      if (m[2]) out.push({ kind: 'plain', text: m[2] });
    } else {
      out.push({ kind: 'literal', text: m[0] });
    }
    last = m.index + m[0].length;
  }
  if (last < text.length) out.push({ kind: 'plain', text: text.slice(last) });
  return out;
}
