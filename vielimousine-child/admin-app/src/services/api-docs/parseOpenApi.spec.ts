import { describe, expect, it } from 'vitest';
import type { OpenApiDocument } from '@/types/openapi';
import { openApiFixture } from './openapi.fixture';
import { filterGroups, parseOpenApi } from './parseOpenApi';
import { expandSchema, schemaExample, typeLabel } from './schema';

const reference = parseOpenApi(openApiFixture);

describe('parseOpenApi', () => {
  it('keeps tag order, uses display names, drops empty tags and appends undeclared ones', () => {
    expect(reference.groups.map((g) => g.label)).toEqual(['Khách hàng', 'Đơn hàng', 'media', 'users', 'auth']);
  });

  it('strips the trailing slash of the base URL and reads rate limits', () => {
    expect(reference.baseUrl).toBe('https://example.test/wp-json/vie/v1');
    expect(reference.rateLimits[0].limit).toBe(120);
  });

  it('merges path-level parameters and resolves parameter refs', () => {
    expect(reference.operations.find((o) => o.id === 'deleteCustomer')?.params.map((p) => p.name)).toEqual(['id']);
    expect(reference.operations.find((o) => o.id === 'listOrders')?.params[0]).toMatchObject({ name: 'page', example: 2 });
  });

  it('gives duplicate operationIds distinct ids', () => {
    const op = { operationId: 'same', responses: {} };
    const doc = { ...openApiFixture, paths: { '/a': { get: op }, '/b': { get: op } } } as OpenApiDocument;
    expect(parseOpenApi(doc).operations.map((o) => o.id)).toEqual(['same', 'same-2']);
  });

  it('rejects a response that is not an OpenAPI document', () => {
    expect(() => parseOpenApi('<html>' as unknown as OpenApiDocument)).toThrow();
  });
});

describe('filterGroups', () => {
  const ids = (q: string) => filterGroups(reference.groups, q).flatMap((g) => g.operations.map((o) => o.id));

  it('ignores Vietnamese accents and case, including đ', () => {
    expect(ids('DON hang')).toEqual(['listOrders']);
  });
  it('requires every term and matches method, path and operationId', () => {
    expect(ids('delete customers')).toEqual(['deleteCustomer']);
    expect(ids('uploadMedia')).toEqual(['uploadMedia']);
    expect(ids('khong co gi')).toEqual([]);
  });
});

describe('schema helpers', () => {
  const order = { $ref: '#/components/schemas/Order' };

  it('merges allOf and stops at a self reference', () => {
    const { nodes } = expandSchema(openApiFixture, order);
    expect(nodes.map((n) => n.name)).toEqual(['id', 'status', 'note', 'parent', 'items']);
    expect(nodes.filter((n) => n.required).map((n) => n.name)).toEqual(['id', 'status']);
    expect(nodes.find((n) => n.name === 'parent')?.expandable).toBe(false);
    expect(nodes.find((n) => n.name === 'items')?.expandable).toBe(true);
    expect(nodes.find((n) => n.name === 'note')?.nullable).toBe(true);
  });

  it('labels arrays and generates an example without looping', () => {
    expect(typeLabel(openApiFixture, { type: 'array', items: { type: 'integer' } })).toBe('mảng <integer>');
    expect(schemaExample(openApiFixture, order)).toMatchObject({ id: 7, status: 'new', items: [{ qty: 0 }] });
  });

  it('unwraps a nullable oneOf instead of listing it as variants', () => {
    const schema = { oneOf: [{ $ref: '#/components/schemas/Base' }, { type: 'null' }] };
    expect(expandSchema(openApiFixture, schema)).toMatchObject({ kind: 'object', nodes: [{ name: 'id' }] });
  });
});
