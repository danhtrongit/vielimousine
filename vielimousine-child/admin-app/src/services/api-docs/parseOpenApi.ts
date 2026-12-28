import type {
  OpenApiDocument, OpenApiExample, OpenApiOperation, OpenApiParameter, OpenApiRef, OpenApiRequestBody,
  OpenApiResponse, OpenApiSchema, OperationAuth, ParamLocation,
} from '@/types/openapi';
import { mediaExamples, resolveRef, resolveSchema, schemaExample, type NamedExample } from './schema';

export const HTTP_METHODS = ['get', 'post', 'put', 'patch', 'delete'] as const;
export type HttpMethod = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';

export interface ApiParam {
  name: string;
  in: ParamLocation;
  required: boolean;
  description: string;
  schema: OpenApiSchema;
  example: unknown;
  explode: boolean | undefined;
  style: string | undefined;
}

export interface ApiMedia {
  contentType: string;
  schema: OpenApiSchema | undefined;
  examples: NamedExample[];
}

export interface ApiResponse {
  status: string;
  description: string;
  media: ApiMedia[];
}

export interface ApiOperation {
  id: string;
  method: HttpMethod;
  path: string;
  tag: string;
  summary: string;
  description: string;
  deprecated: boolean;
  auth: OperationAuth;
  capabilities: string[];
  /** null = khóa API không gọi được. */
  scope: string | null;
  danger: boolean;
  params: ApiParam[];
  body: { required: boolean; description: string; media: ApiMedia[] } | null;
  responses: ApiResponse[];
}

export interface ApiTagGroup {
  name: string;
  label: string;
  description: string;
  operations: ApiOperation[];
}

export interface RateLimitInfo { label: string; limit: number; window_seconds: number }

export interface ApiReference {
  doc: OpenApiDocument;
  title: string;
  version: string;
  description: string;
  baseUrl: string;
  rateLimits: RateLimitInfo[];
  groups: ApiTagGroup[];
  operations: ApiOperation[];
}

function parseParam(doc: OpenApiDocument, raw: OpenApiParameter | OpenApiRef): ApiParam {
  const p = resolveRef<OpenApiParameter>(doc, raw);
  const schema = resolveSchema(doc, p.schema);
  const firstNamed = Object.values(p.examples ?? {})[0];
  const declared = p.example
    ?? (firstNamed ? resolveRef<OpenApiExample>(doc, firstNamed).value : undefined)
    ?? schema.example
    ?? schema.examples?.[0];
  // Tham số tùy chọn không có ví dụ thì để trống, tránh lọc nhầm bằng giá trị bịa ra.
  const example = declared ?? (p.required ? schemaExample(doc, schema) : undefined);
  return {
    name: p.name,
    in: p.in,
    required: p.required ?? p.in === 'path',
    description: p.description ?? schema.description ?? '',
    schema,
    example,
    explode: p.explode,
    style: p.style,
  };
}

function parseMedia(doc: OpenApiDocument, content: OpenApiResponse['content']): ApiMedia[] {
  return Object.entries(content ?? {}).map(([contentType, media]) => ({
    contentType,
    schema: media.schema,
    examples: mediaExamples(doc, media),
  }));
}

function operationSlug(method: string, path: string): string {
  return `${method}-${path}`.replace(/[^a-zA-Z0-9]+/g, '-').replace(/-+$/, '').toLowerCase();
}

export function parseOpenApi(doc: OpenApiDocument): ApiReference {
  if (!doc || typeof doc !== 'object' || !doc.paths) {
    throw new Error('Tài liệu OpenAPI không hợp lệ.');
  }
  const operations: ApiOperation[] = [];
  const usedIds = new Set<string>();
  const uniqueId = (wanted: string): string => {
    let id = wanted;
    for (let n = 2; usedIds.has(id); n += 1) id = `${wanted}-${n}`;
    usedIds.add(id);
    return id;
  };

  for (const [path, item] of Object.entries(doc.paths)) {
    const shared = (item.parameters ?? []) as Array<OpenApiParameter | OpenApiRef>;
    for (const method of HTTP_METHODS) {
      const op = item[method] as OpenApiOperation | undefined;
      if (!op) continue;
      const params = new Map<string, ApiParam>();
      for (const raw of [...shared, ...(op.parameters ?? [])]) {
        const p = parseParam(doc, raw);
        params.set(`${p.in}:${p.name}`, p);
      }
      const body = op.requestBody ? resolveRef<OpenApiRequestBody>(doc, op.requestBody) : null;
      const cap = op['x-vie-capability'];
      operations.push({
        id: uniqueId(op.operationId ?? operationSlug(method, path)),
        method: method.toUpperCase() as HttpMethod,
        path,
        tag: op.tags?.[0] ?? 'Khác',
        summary: op.summary ?? path,
        description: op.description ?? '',
        deprecated: op.deprecated ?? false,
        auth: op['x-vie-auth'] ?? 'user',
        capabilities: cap ? (Array.isArray(cap) ? cap : [cap]) : [],
        scope: op['x-vie-scope'] ?? null,
        danger: op['x-vie-danger'] === true,
        params: [...params.values()],
        body: body && {
          required: body.required ?? false,
          description: body.description ?? '',
          media: parseMedia(doc, body.content),
        },
        responses: Object.entries(op.responses ?? {}).map(([status, raw]) => {
          const r = resolveRef<OpenApiResponse>(doc, raw);
          return { status, description: r.description ?? '', media: parseMedia(doc, r.content) };
        }),
      });
    }
  }

  const groups: ApiTagGroup[] = (doc.tags ?? []).map((t) => ({
    name: t.name,
    label: t['x-displayName'] ?? t.name,
    description: t.description ?? '',
    operations: [],
  }));
  const byName = new Map(groups.map((g) => [g.name, g]));
  for (const op of operations) {
    let group = byName.get(op.tag);
    if (!group) {
      group = { name: op.tag, label: op.tag, description: '', operations: [] };
      byName.set(op.tag, group);
      groups.push(group);
    }
    group.operations.push(op);
  }

  return {
    doc,
    title: doc.info?.title ?? 'API',
    version: doc.info?.version ?? '',
    description: doc.info?.description ?? '',
    baseUrl: (doc.servers?.[0]?.url ?? '/wp-json/vie/v1').replace(/\/+$/, ''),
    rateLimits: doc.info?.['x-vie-rate-limits'] ?? [],
    groups: groups.filter((g) => g.operations.length > 0),
    operations,
  };
}

/** Bỏ dấu để gõ "don hang" vẫn tìm thấy "Đơn hàng". */
export function normalizeText(text: string): string {
  return text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/gi, 'd').toLowerCase();
}

export function filterGroups(groups: ApiTagGroup[], query: string): ApiTagGroup[] {
  const terms = normalizeText(query).split(/\s+/).filter(Boolean);
  if (!terms.length) return groups;
  return groups
    .map((g) => ({
      ...g,
      operations: g.operations.filter((op) => {
        const haystack = normalizeText(
          [op.method, op.path, op.summary, op.id, op.scope ?? '', g.label].join(' '),
        );
        return terms.every((t) => haystack.includes(t));
      }),
    }))
    .filter((g) => g.operations.length > 0);
}
