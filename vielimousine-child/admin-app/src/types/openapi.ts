/** Phần của OpenAPI 3.1 mà trang tài liệu sử dụng. */
export interface OpenApiRef { $ref: string }

export interface OpenApiSchema {
  $ref?: string;
  type?: string | string[];
  format?: string;
  title?: string;
  description?: string;
  enum?: unknown[];
  const?: unknown;
  default?: unknown;
  example?: unknown;
  examples?: unknown[];
  properties?: Record<string, OpenApiSchema>;
  required?: string[];
  items?: OpenApiSchema;
  additionalProperties?: boolean | OpenApiSchema;
  allOf?: OpenApiSchema[];
  oneOf?: OpenApiSchema[];
  anyOf?: OpenApiSchema[];
  minimum?: number;
  maximum?: number;
  exclusiveMinimum?: number;
  exclusiveMaximum?: number;
  minLength?: number;
  maxLength?: number;
  minItems?: number;
  maxItems?: number;
  pattern?: string;
  contentMediaType?: string;
  readOnly?: boolean;
  deprecated?: boolean;
}

export interface OpenApiExample { summary?: string; description?: string; value?: unknown }

export interface OpenApiMedia {
  schema?: OpenApiSchema;
  example?: unknown;
  examples?: Record<string, OpenApiExample | OpenApiRef>;
}

export type ParamLocation = 'path' | 'query' | 'header' | 'cookie';

export interface OpenApiParameter {
  name: string;
  in: ParamLocation;
  required?: boolean;
  description?: string;
  schema?: OpenApiSchema;
  example?: unknown;
  examples?: Record<string, OpenApiExample | OpenApiRef>;
  style?: string;
  explode?: boolean;
  deprecated?: boolean;
}

export interface OpenApiRequestBody {
  description?: string;
  required?: boolean;
  content?: Record<string, OpenApiMedia>;
}

export interface OpenApiResponse {
  description?: string;
  headers?: Record<string, { description?: string; schema?: OpenApiSchema } | OpenApiRef>;
  content?: Record<string, OpenApiMedia>;
}

export type OperationAuth = 'public' | 'user' | 'signature';

export interface OpenApiOperation {
  operationId?: string;
  summary?: string;
  description?: string;
  tags?: string[];
  deprecated?: boolean;
  parameters?: Array<OpenApiParameter | OpenApiRef>;
  requestBody?: OpenApiRequestBody | OpenApiRef;
  responses?: Record<string, OpenApiResponse | OpenApiRef>;
  'x-vie-auth'?: OperationAuth;
  'x-vie-capability'?: string | string[] | null;
  'x-vie-scope'?: string | null;
  'x-vie-danger'?: boolean;
}

export interface OpenApiTag { name: string; description?: string; 'x-displayName'?: string }

export interface OpenApiDocument {
  openapi: string;
  info: {
    title: string;
    version: string;
    description?: string;
    'x-vie-rate-limits'?: Array<{ label: string; limit: number; window_seconds: number }>;
  };
  servers?: Array<{ url: string; description?: string }>;
  tags?: OpenApiTag[];
  paths: Record<string, Record<string, unknown>>;
  components?: Record<string, Record<string, unknown>>;
}
