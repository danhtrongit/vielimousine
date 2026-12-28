import { isFileSchema, primaryType, resolveSchema } from './schema';
import type { ApiMedia, ApiOperation, ApiParam, ApiReference, HttpMethod } from './parseOpenApi';

export interface FormField {
  name: string;
  value: string;
  isFile: boolean;
  multiple: boolean;
  required: boolean;
  files: File[];
}

/** Trạng thái người dùng đang soạn trên form. Mọi giá trị là chuỗi như trong ô nhập. */
export interface RequestDraft {
  path: Record<string, string>;
  query: Record<string, string>;
  headers: Record<string, string>;
  contentType: string | null;
  bodyText: string;
  form: FormField[];
}

export interface PreparedRequest {
  method: HttpMethod;
  /** Đường dẫn sau base URL, đã gồm query string. */
  path: string;
  headers: Record<string, string>;
  body: string | FormData | null;
}

/** Gom mọi lỗi nhập liệu; khóa dạng "path:id", "query:page", "form:file", "body". */
export class RequestInputError extends Error {
  constructor(readonly fields: Record<string, string>) {
    super(Object.values(fields)[0] ?? 'Dữ liệu nhập không hợp lệ.');
  }
}

const REQUIRED = 'Bắt buộc nhập.';

export const isMultipart = (type: string | null) => type === 'multipart/form-data';
export const isJsonType = (type: string | null) => !!type && /[/+]json\b/i.test(type);

function toInput(value: unknown): string {
  if (value === undefined || value === null) return '';
  if (Array.isArray(value)) {
    return value.every((v) => typeof v !== 'object') ? value.join(', ') : JSON.stringify(value);
  }
  return typeof value === 'object' ? JSON.stringify(value) : String(value);
}

function pickMedia(op: ApiOperation, contentType?: string | null): ApiMedia | undefined {
  return op.body?.media.find((m) => m.contentType === contentType) ?? op.body?.media[0];
}

/** Giá trị mẫu để làm placeholder. */
export const exampleInput = (param: ApiParam): string => toInput(param.example);

interface DraftOptions {
  contentType?: string | null;
  /** Đoạn mã mẫu điền hết ví dụ; bảng thử chỉ điền những gì an toàn. */
  fillAll?: boolean;
}

/**
 * Bảng thử không điền sẵn bộ lọc tùy chọn (ví dụ dễ cho danh sách rỗng), và không điền ID
 * trên đường dẫn của thao tác ghi vì ID ví dụ có thể trùng một bản ghi thật.
 */
export function createDraft(ref: ApiReference, op: ApiOperation, options: DraftOptions = {}): RequestDraft {
  const { contentType, fillAll = false } = options;
  const prefilled = (p: ApiParam) => fillAll || (p.required && !(p.in === 'path' && op.method !== 'GET'));
  const pick = (where: ApiParam['in']) => Object.fromEntries(
    op.params.filter((p) => p.in === where).map((p) => [p.name, prefilled(p) ? toInput(p.example) : '']),
  );
  const media = pickMedia(op, contentType);
  const example = media?.examples[0]?.value;
  const draft: RequestDraft = {
    path: pick('path'),
    query: pick('query'),
    headers: pick('header'),
    contentType: media?.contentType ?? null,
    bodyText: '',
    form: [],
  };
  if (!media) return draft;
  if (isMultipart(media.contentType)) {
    const schema = resolveSchema(ref.doc, media.schema);
    const values = (example ?? {}) as Record<string, unknown>;
    draft.form = Object.entries(schema.properties ?? {}).map(([name, raw]) => {
      const prop = resolveSchema(ref.doc, raw);
      const item = prop.items ? resolveSchema(ref.doc, prop.items) : null;
      const isFile = isFileSchema(prop) || (item !== null && isFileSchema(item));
      return {
        name,
        isFile,
        multiple: isFile && item !== null,
        required: schema.required?.includes(name) ?? false,
        value: isFile ? '' : toInput(values[name]),
        files: [],
      };
    });
  } else if (example !== undefined) {
    draft.bodyText = typeof example === 'string' ? example : JSON.stringify(example, null, 2);
  }
  return draft;
}

function appendQuery(out: URLSearchParams, param: ApiParam, value: string) {
  const type = primaryType(param.schema);
  if (type === 'array') {
    const items = value.split(',').map((v) => v.trim()).filter(Boolean);
    if (param.explode === false) {
      out.append(param.name, items.join(','));
      return;
    }
    // PHP chỉ giữ giá trị cuối nếu tên lặp lại mà không có [].
    const name = param.name.endsWith('[]') ? param.name : `${param.name}[]`;
    items.forEach((v) => out.append(name, v));
    return;
  }
  if (type === 'object') {
    for (const [k, v] of Object.entries(JSON.parse(value) as object)) out.append(`${param.name}[${k}]`, toInput(v));
    return;
  }
  out.append(param.name, value);
}

function isJsonObject(value: string): boolean {
  try {
    const parsed: unknown = JSON.parse(value);
    return typeof parsed === 'object' && parsed !== null;
  } catch {
    return false;
  }
}

/** Thông báo lỗi JSON, hoặc null khi hợp lệ. */
export function jsonError(text: string): string | null {
  try {
    JSON.parse(text);
    return null;
  } catch (e) {
    return `JSON không hợp lệ: ${(e as Error).message}`;
  }
}

/** Đường dẫn để xem trước khi còn thiếu dữ liệu: chỗ trống giữ nguyên dạng {id}. */
export function previewPath(op: ApiOperation, draft: RequestDraft): string {
  const path = fillPath(op, draft);
  const query = new URLSearchParams();
  for (const p of op.params.filter((x) => x.in === 'query')) {
    const value = (draft.query[p.name] ?? '').trim();
    if (value && (primaryType(p.schema) !== 'object' || isJsonObject(value))) appendQuery(query, p, value);
  }
  const qs = query.toString();
  return path + (qs ? `?${qs}` : '');
}

function fillPath(op: ApiOperation, draft: RequestDraft): string {
  return op.params.filter((p) => p.in === 'path').reduce((path, p) => {
    const value = (draft.path[p.name] ?? '').trim();
    return value ? path.split(`{${p.name}}`).join(encodeURIComponent(value)) : path;
  }, op.path);
}

export function prepareRequest(op: ApiOperation, draft: RequestDraft): PreparedRequest {
  const errors: Record<string, string> = {};
  const headers: Record<string, string> = { Accept: 'application/json, */*' };

  for (const p of op.params) {
    const source = p.in === 'path' ? draft.path : p.in === 'query' ? draft.query : draft.headers;
    const value = (source[p.name] ?? '').trim();
    const field = `${p.in}:${p.name}`;
    if (p.in === 'cookie') continue;
    if (!value) {
      if (p.required || p.in === 'path') errors[field] = REQUIRED;
    } else if (p.in === 'path' && (value === '.' || value === '..')) {
      // encodeURIComponent giữ nguyên dấu chấm, trình duyệt sẽ rút gọn thành một route khác.
      errors[field] = 'Giá trị không hợp lệ.';
    } else if (primaryType(p.schema) === 'integer' && !/^-?\d+$/.test(value)) {
      errors[field] = 'Phải là số nguyên.';
    } else if (primaryType(p.schema) === 'number' && !Number.isFinite(Number(value))) {
      errors[field] = 'Phải là số.';
    } else if (p.in === 'query' && primaryType(p.schema) === 'object' && !isJsonObject(value)) {
      errors[field] = 'Phải là một đối tượng JSON.';
    } else if (p.in === 'header') {
      // fetch từ chối header ngoài Latin-1.
      if (/^[\x20-\x7e]+$/.test(value)) headers[p.name] = value;
      else errors[field] = 'Header chỉ nhận ký tự ASCII.';
    }
  }

  let body: PreparedRequest['body'] = null;
  if (op.method !== 'GET' && draft.contentType) {
    if (isMultipart(draft.contentType)) {
      const form = new FormData();
      for (const f of draft.form) {
        const field = `form:${f.name}`;
        if (f.isFile) {
          if (f.required && !f.files.length) errors[field] = 'Hãy chọn tệp.';
          const name = f.multiple && !f.name.endsWith('[]') ? `${f.name}[]` : f.name;
          f.files.forEach((file) => form.append(name, file, file.name));
        } else if (f.value.trim()) {
          form.append(f.name, f.value.trim());
        } else if (f.required) {
          errors[field] = REQUIRED;
        }
      }
      // Không đặt Content-Type: trình duyệt phải tự thêm boundary.
      body = form;
    } else if (draft.bodyText.trim()) {
      const invalid = isJsonType(draft.contentType) ? jsonError(draft.bodyText) : null;
      if (invalid) errors.body = invalid;
      headers['Content-Type'] = draft.contentType;
      body = draft.bodyText;
    } else if (op.body?.required) {
      errors.body = REQUIRED;
    }
  }

  if (Object.keys(errors).length) throw new RequestInputError(errors);
  return { method: op.method, path: previewPath(op, draft), headers, body };
}

/** Cụm từ phải gõ lại trước thao tác nguy hiểm: phương thức + đoạn tĩnh cuối cùng của đường dẫn. */
export function dangerPhrase(op: ApiOperation): string {
  const segment = op.path.split('/').filter((s) => s && !s.includes('{')).pop() ?? '';
  return `${op.method} ${segment}`.trim();
}

const DASHBOARD_SESSION_PATHS = new Set(['/auth/login', '/auth/logout', '/auth/refresh']);

export const touchesDashboardSession = (op: ApiOperation): boolean => DASHBOARD_SESSION_PATHS.has(op.path);
