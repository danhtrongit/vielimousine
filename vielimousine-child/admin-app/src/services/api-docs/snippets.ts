import type { ApiOperation, ApiReference } from './parseOpenApi';
import { createDraft, isJsonType, isMultipart, prepareRequest, type RequestDraft } from './request';

export type SnippetLang = 'curl' | 'javascript' | 'php';
export type SnippetAuth = 'apiKey' | 'bearer';

export const SNIPPET_LANGS: Array<{ value: SnippetLang; label: string }> = [
  { value: 'curl', label: 'cURL' },
  { value: 'javascript', label: 'JavaScript' },
  { value: 'php', label: 'PHP' },
];

export const API_KEY_PLACEHOLDER = '<API_KEY>';
export const ACCESS_TOKEN_PLACEHOLDER = '<ACCESS_TOKEN>';

const shell = (s: string) => `'${s.replace(/'/g, `'\\''`)}'`;
const js = (s: string) => `'${s.replace(/\\/g, '\\\\').replace(/'/g, "\\'").replace(/\r?\n/g, '\\n')}'`;
const php = (s: string) => `'${s.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`;
const indent = (s: string, pad: string) => s.replace(/\n/g, `\n${pad}`);

function toPhp(value: unknown, pad = ''): string {
  if (value === null || value === undefined) return 'null';
  if (typeof value === 'string') return php(value);
  if (typeof value !== 'object') return String(value);
  const inner = `${pad}    `;
  const entries = Array.isArray(value)
    ? value.map((v) => toPhp(v, inner))
    : Object.entries(value).map(([k, v]) => `${php(k)} => ${toPhp(v, inner)}`);
  if (!entries.length) return Array.isArray(value) ? '[]' : '(object) []';
  return `[\n${entries.map((e) => `${inner}${e},`).join('\n')}\n${pad}]`;
}

interface SnippetInput {
  method: string;
  url: string;
  headers: Array<[string, string]>;
  json: unknown;
  hasJson: boolean;
  rawBody: string | null;
  form: Array<{ name: string; value: string; isFile: boolean }> | null;
  returnsFile: boolean;
}

/**
 * Dựng từ ví dụ trong tài liệu, không từ dữ liệu đang nhập ở bảng thử,
 * nên mật khẩu hay khóa thật không thể lọt vào đoạn mã được sao chép.
 */
function collect(ref: ApiReference, op: ApiOperation, auth: SnippetAuth): SnippetInput {
  const draft: RequestDraft = createDraft(ref, op, { fillAll: true });
  for (const p of op.params) {
    if (p.in === 'path' && !draft.path[p.name]) draft.path[p.name] = p.name.toUpperCase();
    if (p.in === 'query' && !p.required) draft.query[p.name] = '';
    if (p.in === 'query' && p.required && !draft.query[p.name]) draft.query[p.name] = p.name.toUpperCase();
    if (p.in === 'header' && p.required && !draft.headers[p.name]) draft.headers[p.name] = p.name.toUpperCase();
  }
  const { contentType, bodyText, form } = draft;
  const multipart = isMultipart(contentType);
  const prepared = prepareRequest({ ...op, body: null }, { ...draft, contentType: null });
  const headers = Object.entries(prepared.headers).filter(([k]) => k !== 'Accept');
  if (op.auth === 'user') {
    headers.unshift(auth === 'apiKey' && op.scope
      ? ['X-API-Key', API_KEY_PLACEHOLDER]
      : ['Authorization', `Bearer ${ACCESS_TOKEN_PLACEHOLDER}`]);
  }
  const hasBody = !!contentType && !multipart && bodyText.trim() !== '';
  if (hasBody) headers.push(['Content-Type', contentType]);
  const hasJson = hasBody && isJsonType(contentType);
  const success = op.responses.find((r) => r.status.startsWith('2'));
  return {
    method: op.method,
    url: ref.baseUrl + prepared.path,
    headers,
    hasJson,
    json: hasJson ? JSON.parse(bodyText) : undefined,
    rawBody: hasBody && !hasJson ? bodyText : null,
    form: multipart
      ? form.filter((f) => f.required || f.isFile || f.value).map((f) => ({
        name: f.multiple ? `${f.name}[]` : f.name,
        value: f.value || f.name.toUpperCase(),
        isFile: f.isFile,
      }))
      : null,
    returnsFile: !!success?.media.length && !success.media.some((m) => isJsonType(m.contentType)),
  };
}

function curl(i: SnippetInput): string {
  const lines = [`curl -X ${i.method} ${shell(i.url)}`];
  i.headers.forEach(([k, v]) => lines.push(`-H ${shell(`${k}: ${v}`)}`));
  if (i.hasJson) lines.push(`-d ${shell(JSON.stringify(i.json, null, 2))}`);
  if (i.rawBody !== null) lines.push(`--data-binary ${shell(i.rawBody)}`);
  i.form?.forEach((f) => lines.push(f.isFile ? `-F ${shell(`${f.name}=@/duong-dan/file`)}` : `--form-string ${shell(`${f.name}=${f.value}`)}`));
  if (i.returnsFile) lines.push("-o 'ket-qua'");
  return lines.join(' \\\n  ');
}

function javascript(i: SnippetInput): string {
  const out: string[] = [];
  if (i.form) {
    out.push('const form = new FormData();');
    i.form.forEach((f) => out.push(`form.append(${js(f.name)}, ${f.isFile ? 'fileInput.files[0]' : js(f.value)});`));
    out.push('');
  }
  out.push(`const response = await fetch(${js(i.url)}, {`, `  method: ${js(i.method)},`);
  if (i.headers.length) {
    out.push('  headers: {', ...i.headers.map(([k, v]) => `    ${js(k)}: ${js(v)},`), '  },');
  }
  if (i.form) out.push('  body: form,');
  if (i.hasJson) out.push(`  body: JSON.stringify(${indent(JSON.stringify(i.json, null, 2), '  ')}),`);
  if (i.rawBody !== null) out.push(`  body: ${js(i.rawBody)},`);
  out.push('});', '');
  if (i.returnsFile) {
    out.push('if (!response.ok) throw new Error(`HTTP ${response.status}`);', 'const file = await response.blob();');
  } else {
    out.push(
      'const result = await response.json();',
      'if (!result.success) throw new Error(result.errors[0].message);',
      'console.log(result.data);',
    );
  }
  return out.join('\n');
}

function phpSnippet(i: SnippetInput): string {
  const out = ['<?php', `$ch = curl_init(${php(i.url)});`, 'curl_setopt_array($ch, [', '    CURLOPT_RETURNTRANSFER => true,', `    CURLOPT_CUSTOMREQUEST => ${php(i.method)},`];
  if (i.headers.length) {
    out.push('    CURLOPT_HTTPHEADER => [', ...i.headers.map(([k, v]) => `        ${php(`${k}: ${v}`)},`), '    ],');
  }
  if (i.hasJson) out.push(`    CURLOPT_POSTFIELDS => json_encode(${toPhp(i.json, '    ')}),`);
  if (i.rawBody !== null) out.push(`    CURLOPT_POSTFIELDS => ${php(i.rawBody)},`);
  if (i.form) {
    out.push('    CURLOPT_POSTFIELDS => [', ...i.form.map((f) => `        ${php(f.name)} => ${f.isFile ? "new CURLFile('/duong-dan/file')" : php(f.value)},`), '    ],');
  }
  out.push(']);', '', '$body = curl_exec($ch);', '$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);', '');
  if (i.returnsFile) {
    out.push('if ($status === 200) {', "    file_put_contents('ket-qua', $body);", '}');
  } else {
    out.push('$result = json_decode($body, true);', "if (empty($result['success'])) {", "    throw new RuntimeException($result['errors'][0]['message'] ?? \"HTTP $status\");", '}', "print_r($result['data']);");
  }
  return out.join('\n');
}

export function buildSnippet(ref: ApiReference, op: ApiOperation, lang: SnippetLang, auth: SnippetAuth = 'apiKey'): string {
  const input = collect(ref, op, auth);
  if (lang === 'curl') return curl(input);
  if (lang === 'javascript') return javascript(input);
  return phpSnippet(input);
}
