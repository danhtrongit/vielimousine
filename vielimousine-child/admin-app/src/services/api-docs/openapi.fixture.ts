import type { OpenApiDocument } from '@/types/openapi';

/** Tài liệu rút gọn cho unit test. Dữ liệu giả. */
export const openApiFixture: OpenApiDocument = {
  openapi: '3.1.0',
  info: {
    title: 'API thử', version: '1.0.0',
    'x-vie-rate-limits': [{ label: 'Mỗi khóa API', limit: 120, window_seconds: 60 }],
  },
  servers: [{ url: 'https://example.test/wp-json/vie/v1/' }],
  tags: [
    { name: 'customers', 'x-displayName': 'Khách hàng' },
    { name: 'orders', 'x-displayName': 'Đơn hàng' },
    { name: 'empty', 'x-displayName': 'Trống' },
  ],
  paths: {
    '/orders': {
      get: {
        operationId: 'listOrders', summary: 'Danh sách đơn hàng', tags: ['orders'],
        'x-vie-auth': 'user', 'x-vie-scope': 'orders:read', 'x-vie-capability': ['vie_view_own_orders', 'vie_view_all_orders'],
        parameters: [
          { $ref: '#/components/parameters/Page' },
          { name: 'status', in: 'query', schema: { type: 'array', items: { type: 'string', enum: ['new', 'paid'] } }, example: ['new'] },
          { name: 'ids', in: 'query', explode: false, schema: { type: 'array', items: { type: 'integer' } } },
        ],
        responses: { 200: { description: 'OK', content: { 'application/json': { schema: { $ref: '#/components/schemas/Order' } } } } },
      },
    },
    '/customers/{id}': {
      parameters: [{ name: 'id', in: 'path', required: true, schema: { type: 'integer', minimum: 1 }, example: 1 }],
      get: {
        operationId: 'getCustomer', summary: 'Chi tiết khách hàng', tags: ['customers'],
        'x-vie-auth': 'user', 'x-vie-scope': 'customers:read', responses: { 200: { description: 'OK' } },
      },
      put: {
        operationId: 'updateCustomer', summary: 'Sửa khách hàng', tags: ['customers'],
        'x-vie-auth': 'user', 'x-vie-scope': 'customers:write',
        requestBody: {
          required: true,
          content: { 'application/json': { schema: { type: 'object' }, example: { name: "O'Brien $HOME", vip: true, note: null } } },
        },
        responses: { 200: { description: 'OK' } },
      },
      delete: {
        operationId: 'deleteCustomer', summary: 'Xóa khách hàng', tags: ['customers'],
        'x-vie-auth': 'user', 'x-vie-scope': 'customers:write', 'x-vie-danger': true, responses: { 200: { description: 'OK' } },
      },
    },
    '/media': {
      post: {
        operationId: 'uploadMedia', summary: 'Tải ảnh', tags: ['media'], 'x-vie-auth': 'user', 'x-vie-scope': 'media:write',
        requestBody: {
          content: {
            'multipart/form-data': {
              schema: {
                type: 'object', required: ['file'],
                properties: { file: { type: 'string', format: 'binary' }, alt: { type: 'string' } },
              },
            },
          },
        },
        responses: { 201: { description: 'Đã tạo' } },
      },
    },
    '/users': {
      get: { operationId: 'listUsers', summary: 'Người dùng', tags: ['users'], 'x-vie-auth': 'user', 'x-vie-scope': null, responses: {} },
    },
    '/auth/login': {
      post: { operationId: 'login', summary: 'Đăng nhập', tags: ['auth'], 'x-vie-auth': 'public', 'x-vie-scope': null, responses: {} },
    },
  },
  components: {
    parameters: { Page: { name: 'page', in: 'query', schema: { type: 'integer', default: 1, minimum: 1 }, example: 2 } },
    schemas: {
      Base: { type: 'object', required: ['id'], properties: { id: { type: 'integer', example: 7 } } },
      Order: {
        allOf: [
          { $ref: '#/components/schemas/Base' },
          {
            type: 'object', required: ['status'],
            properties: {
              status: { type: 'string', enum: ['new', 'paid'] },
              note: { type: ['string', 'null'], description: 'Ghi chú' },
              parent: { $ref: '#/components/schemas/Order' },
              items: { type: 'array', items: { type: 'object', properties: { qty: { type: 'integer' } } } },
            },
          },
        ],
      },
    },
  },
};
