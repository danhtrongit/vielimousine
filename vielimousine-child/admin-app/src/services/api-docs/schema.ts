import type { OpenApiDocument, OpenApiExample, OpenApiMedia, OpenApiRef, OpenApiSchema } from '@/types/openapi';

const MAX_DEPTH = 8;

export function resolveRef<T extends object>(doc: OpenApiDocument, node: T | OpenApiRef): T {
  let current: unknown = node;
  const seen = new Set<string>();
  while (current && typeof current === 'object' && typeof (current as OpenApiRef).$ref === 'string') {
    const { $ref, ...siblings } = current as OpenApiRef & Record<string, unknown>;
    if (seen.has($ref) || !$ref.startsWith('#/')) return siblings as T;
    seen.add($ref);
    const target = $ref.slice(2).split('/').reduce<unknown>(
      (acc, part) => (acc as Record<string, unknown> | undefined)?.[
        decodeURIComponent(part).replace(/~1/g, '/').replace(/~0/g, '~')
      ],
      doc,
    );
    // OpenAPI 3.1 cho phép khóa đứng cạnh $ref; khóa đó ghi đè lên đích.
    current = { ...((target ?? {}) as object), ...siblings };
  }
  return (current ?? {}) as T;
}

/** Giải $ref và gộp allOf thành một schema phẳng. */
export function resolveSchema(doc: OpenApiDocument, schema: OpenApiSchema | undefined, depth = 0): OpenApiSchema {
  if (!schema) return {};
  const base = resolveRef<OpenApiSchema>(doc, schema as OpenApiSchema | OpenApiRef);
  if (!base.allOf || depth > MAX_DEPTH) return base;
  const { allOf, ...own } = base;
  const merged: OpenApiSchema = {};
  for (const part of [...allOf.map((s) => resolveSchema(doc, s, depth + 1)), own]) {
    const properties = { ...merged.properties, ...part.properties };
    const required = [...new Set([...(merged.required ?? []), ...(part.required ?? [])])];
    Object.assign(merged, part);
    if (Object.keys(properties).length) merged.properties = properties;
    if (required.length) merged.required = required;
  }
  return merged;
}

function types(schema: OpenApiSchema): string[] {
  if (schema.type) return Array.isArray(schema.type) ? schema.type : [schema.type];
  if (schema.properties) return ['object'];
  if (schema.items) return ['array'];
  return [];
}

export function primaryType(schema: OpenApiSchema): string {
  return types(schema).find((t) => t !== 'null') ?? '';
}

export function isNullable(schema: OpenApiSchema): boolean {
  return types(schema).includes('null') || !!(schema.oneOf ?? schema.anyOf)?.some((v) => v.type === 'null');
}

export function isFileSchema(schema: OpenApiSchema): boolean {
  return schema.format === 'binary' || (!!schema.contentMediaType && primaryType(schema) === 'string');
}

export function typeLabel(doc: OpenApiDocument, input: OpenApiSchema | undefined, depth = 0): string {
  const schema = resolveSchema(doc, input);
  if (isFileSchema(schema)) return 'file';
  const variants = nonNullVariants(doc, schema);
  if (variants.length && depth < 4) {
    return [...new Set(variants.map((v) => typeLabel(doc, v, depth + 1)))].join(' | ');
  }
  if (primaryType(schema) === 'array') {
    return depth < 4 && schema.items ? `mảng <${typeLabel(doc, schema.items, depth + 1)}>` : 'mảng';
  }
  const label = types(schema).filter((t) => t !== 'null').join(' | ') || 'any';
  return schema.format ? `${label} (${schema.format})` : label;
}

export function formatValue(value: unknown): string {
  return typeof value === 'string' ? value : JSON.stringify(value);
}

/** Các phần của dòng ràng buộc dưới mỗi tham số. Enum hiển thị riêng vì có thể rất dài. */
export function constraints(schema: OpenApiSchema): string[] {
  const out: string[] = [];
  const add = (label: string, value: unknown) => {
    if (value !== undefined) out.push(`${label}: ${formatValue(value)}`);
  };
  add('Mặc định', schema.default);
  add('Tối thiểu', schema.minimum);
  add('Tối đa', schema.maximum);
  add('Lớn hơn', schema.exclusiveMinimum);
  add('Nhỏ hơn', schema.exclusiveMaximum);
  add('Độ dài tối thiểu', schema.minLength);
  add('Độ dài tối đa', schema.maxLength);
  add('Số phần tử tối thiểu', schema.minItems);
  add('Số phần tử tối đa', schema.maxItems);
  add('Mẫu', schema.pattern);
  return out;
}

export function enumValues(doc: OpenApiDocument, input: OpenApiSchema | undefined): string[] {
  const schema = resolveSchema(doc, input);
  const source = schema.enum ?? (schema.items ? resolveSchema(doc, schema.items).enum : undefined);
  return (source ?? []).map(formatValue);
}

export interface SchemaNode {
  name: string;
  type: string;
  required: boolean;
  nullable: boolean;
  description: string;
  enumValues: string[];
  constraints: string[];
  schema: OpenApiSchema;
  /** Các $ref đã đi qua, để dừng khi schema tự tham chiếu. */
  trail: string[];
  expandable: boolean;
}

export interface SchemaExpansion {
  kind: 'object' | 'variants' | 'none';
  nodes: SchemaNode[];
}

const NOTHING: SchemaExpansion = { kind: 'none', nodes: [] };

/** Một tầng con của schema. Mảng được bóc tới phần tử vì kiểu "mảng …" đã nói lên điều đó. */
export function expandSchema(
  doc: OpenApiDocument, input: OpenApiSchema | undefined, trail: string[] = [],
): SchemaExpansion {
  if (!input) return NOTHING;
  let nextTrail = trail;
  if (input.$ref) {
    if (trail.includes(input.$ref)) return NOTHING;
    nextTrail = [...trail, input.$ref];
  }
  const schema = resolveSchema(doc, input);

  const makeNode = (name: string, raw: OpenApiSchema, required: boolean): SchemaNode => {
    const resolved = resolveSchema(doc, raw);
    return {
      name,
      type: typeLabel(doc, raw),
      required,
      nullable: isNullable(resolved),
      description: resolved.description ?? '',
      enumValues: enumValues(doc, raw),
      constraints: constraints(resolved),
      schema: raw,
      trail: nextTrail,
      expandable: isExpandable(doc, raw, nextTrail),
    };
  };

  if (schema.properties && Object.keys(schema.properties).length) {
    return {
      kind: 'object',
      nodes: Object.entries(schema.properties).map(
        ([name, raw]) => makeNode(name, raw, schema.required?.includes(name) ?? false),
      ),
    };
  }
  if (schema.items) return expandSchema(doc, schema.items, nextTrail);
  const variants = nonNullVariants(doc, schema);
  if (variants.length === 1) return expandSchema(doc, variants[0], nextTrail);
  if (variants.length > 1) {
    return {
      kind: 'variants',
      nodes: variants.map((v, i) => makeNode(resolveSchema(doc, v).title ?? `Dạng ${i + 1}`, v, false)),
    };
  }
  if (typeof schema.additionalProperties === 'object') {
    return { kind: 'object', nodes: [makeNode('{khóa}', schema.additionalProperties, false)] };
  }
  return NOTHING;
}

function nonNullVariants(doc: OpenApiDocument, schema: OpenApiSchema): OpenApiSchema[] {
  return (schema.oneOf ?? schema.anyOf ?? []).filter((v) => resolveSchema(doc, v).type !== 'null');
}

function isExpandable(doc: OpenApiDocument, input: OpenApiSchema, trail: string[], depth = 0): boolean {
  if (depth > MAX_DEPTH || (input.$ref && trail.includes(input.$ref))) return false;
  const nextTrail = input.$ref ? [...trail, input.$ref] : trail;
  const schema = resolveSchema(doc, input);
  if (schema.properties) return Object.keys(schema.properties).length > 0;
  if (schema.items) return isExpandable(doc, schema.items, nextTrail, depth + 1);
  const variants = nonNullVariants(doc, schema);
  if (variants.length === 1) return isExpandable(doc, variants[0], nextTrail, depth + 1);
  // Nhiều dạng nguyên thủy (vd. chuỗi hoặc số) đã đọc được ngay ở nhãn kiểu.
  if (variants.length > 1) return variants.some((v) => isExpandable(doc, v, nextTrail, depth + 1));
  return typeof schema.additionalProperties === 'object';
}

const FORMAT_SAMPLES: Record<string, string> = {
  date: '2026-01-15',
  'date-time': '2026-01-15T09:00:00+07:00',
  email: 'khach@example.com',
  uri: 'https://example.com',
};

export function schemaExample(doc: OpenApiDocument, input: OpenApiSchema | undefined, depth = 0): unknown {
  const schema = resolveSchema(doc, input);
  if (schema.example !== undefined) return schema.example;
  if (schema.examples?.length) return schema.examples[0];
  if (schema.const !== undefined) return schema.const;
  if (schema.default !== undefined) return schema.default;
  if (schema.enum?.length) return schema.enum[0];
  if (depth > MAX_DEPTH) return null;
  const variant = (schema.oneOf ?? schema.anyOf)?.[0];
  if (variant) return schemaExample(doc, variant, depth + 1);
  switch (primaryType(schema)) {
    case 'object':
      return Object.fromEntries(
        Object.entries(schema.properties ?? {})
          .filter(([, p]) => !resolveSchema(doc, p).readOnly)
          .map(([k, p]) => [k, schemaExample(doc, p, depth + 1)]),
      );
    case 'array': {
      if (!schema.items) return [];
      return [schemaExample(doc, schema.items, depth + 1)];
    }
    case 'integer':
    case 'number':
      return schema.minimum ?? 0;
    case 'boolean':
      return false;
    case 'string':
      return FORMAT_SAMPLES[schema.format ?? ''] ?? '';
    default:
      return null;
  }
}

export interface NamedExample { key: string; label: string; value: unknown }

export function mediaExamples(doc: OpenApiDocument, media: OpenApiMedia | undefined): NamedExample[] {
  if (!media) return [];
  const named = Object.entries(media.examples ?? {}).flatMap(([key, raw]) => {
    const ex = resolveRef<OpenApiExample>(doc, raw);
    return ex.value === undefined ? [] : [{ key, label: ex.summary ?? key, value: ex.value }];
  });
  if (named.length) return named;
  if (media.example !== undefined) return [{ key: 'default', label: 'Ví dụ', value: media.example }];
  return media.schema ? [{ key: 'default', label: 'Ví dụ', value: schemaExample(doc, media.schema) }] : [];
}
