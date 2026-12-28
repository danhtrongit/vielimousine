import { describe, expect, it } from 'vitest';
import { openApiFixture } from './openapi.fixture';
import { parseOpenApi } from './parseOpenApi';
import { createDraft, dangerPhrase, prepareRequest, previewPath, RequestInputError } from './request';
import { buildSnippet } from './snippets';

const reference = parseOpenApi(openApiFixture);
const op = (id: string) => reference.operations.find((o) => o.id === id)!;

function fieldErrors(run: () => unknown): Record<string, string> {
  try {
    run();
  } catch (e) {
    return (e as RequestInputError).fields;
  }
  throw new Error('expected RequestInputError');
}

describe('createDraft', () => {
  it('prefills the path id for GET but never for a write', () => {
    expect(createDraft(reference, op('getCustomer')).path.id).toBe('1');
    expect(createDraft(reference, op('deleteCustomer')).path.id).toBe('');
    expect(createDraft(reference, op('updateCustomer')).path.id).toBe('');
  });
  it('leaves optional filters empty and prefills the body', () => {
    expect(createDraft(reference, op('listOrders')).query).toEqual({ page: '', status: '', ids: '' });
    expect(JSON.parse(createDraft(reference, op('updateCustomer')).bodyText)).toMatchObject({ vip: true });
  });
});

describe('prepareRequest', () => {
  it('serialises arrays for PHP, and comma-joined when explode is false', () => {
    const draft = createDraft(reference, op('listOrders'));
    Object.assign(draft.query, { page: '3', status: 'new, paid', ids: '1,2' });
    const { path } = prepareRequest(op('listOrders'), draft);
    expect(decodeURIComponent(path)).toBe('/orders?page=3&status[]=new&status[]=paid&ids=1,2');
  });

  it('encodes path values and refuses dot segments that would reach another route', () => {
    const base = op('getCustomer');
    const textId = { ...base, params: base.params.map((p) => ({ ...p, schema: { type: 'string' } })) };
    const draft = createDraft(reference, textId);
    draft.path.id = '../users?x=1';
    expect(prepareRequest(textId, draft).path).toBe('/customers/..%2Fusers%3Fx%3D1');
    draft.path.id = '..';
    expect(fieldErrors(() => prepareRequest(textId, draft))).toHaveProperty('path:id');
  });

  it('checks integer parameters before anything is sent', () => {
    const draft = createDraft(reference, op('deleteCustomer'));
    draft.path.id = 'abc';
    expect(fieldErrors(() => prepareRequest(op('deleteCustomer'), draft))).toEqual({ 'path:id': 'Phải là số nguyên.' });
  });

  it('reports every invalid field at once', () => {
    const draft = createDraft(reference, op('updateCustomer'));
    draft.bodyText = '{"a":';
    const errors = fieldErrors(() => prepareRequest(op('updateCustomer'), draft));
    expect(errors['path:id']).toBe('Bắt buộc nhập.');
    expect(errors.body).toContain('JSON không hợp lệ');
  });

  it('sends multipart without a Content-Type so the browser adds the boundary', () => {
    const draft = createDraft(reference, op('uploadMedia'));
    expect(fieldErrors(() => prepareRequest(op('uploadMedia'), draft))).toHaveProperty('form:file');
    draft.form[0].files = [new File(['x'], 'a.png')];
    const request = prepareRequest(op('uploadMedia'), draft);
    expect(request.headers).not.toHaveProperty('Content-Type');
    expect((request.body as FormData).get('file')).toBeInstanceOf(File);
  });

  it('keeps placeholders in the preview', () => {
    expect(previewPath(op('deleteCustomer'), createDraft(reference, op('deleteCustomer')))).toBe('/customers/{id}');
  });

  it('derives the danger phrase from the last static segment', () => {
    expect(dangerPhrase(op('deleteCustomer'))).toBe('DELETE customers');
  });
});

describe('buildSnippet', () => {
  it('uses placeholders for both credential types', () => {
    expect(buildSnippet(reference, op('getCustomer'), 'curl', 'apiKey')).toContain("-H 'X-API-Key: <API_KEY>'");
    expect(buildSnippet(reference, op('getCustomer'), 'php', 'bearer')).toContain('Authorization: Bearer <ACCESS_TOKEN>');
  });
  it('falls back to a token when the endpoint has no scope, and sends nothing when public', () => {
    expect(buildSnippet(reference, op('listUsers'), 'curl', 'apiKey')).toContain('Bearer <ACCESS_TOKEN>');
    expect(buildSnippet(reference, op('login'), 'curl', 'apiKey')).not.toMatch(/API_KEY|ACCESS_TOKEN/);
  });
  it('escapes quotes for each language', () => {
    expect(buildSnippet(reference, op('updateCustomer'), 'curl')).toContain("O'\\''Brien $HOME");
    const php = buildSnippet(reference, op('updateCustomer'), 'php');
    expect(php).toContain("'name' => 'O\\'Brien $HOME'");
    expect(php).toContain("'note' => null");
    expect(buildSnippet(reference, op('updateCustomer'), 'javascript')).toContain('"O\'Brien $HOME"');
  });
});
