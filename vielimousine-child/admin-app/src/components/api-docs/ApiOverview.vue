<script setup lang="ts">
import { computed } from 'vue';
import { RouterLink } from 'vue-router';
import Button from 'primevue/button';
import Message from './ApiMessage.vue';
import SectionCard from '@/components/SectionCard.vue';
import LoadingState from '@/components/LoadingState.vue';
import CodeBlock from './CodeBlock.vue';
import MethodBadge from './MethodBadge.vue';
import ApiPath from './ApiPath.vue';
import { useApiDocsSession } from '@/composables/useApiDocsSession';
import { buildSnippet } from '@/services/api-docs/snippets';

const emit = defineEmits<{ createKey: []; openReference: [] }>();
const session = useApiDocsSession();

const sample = computed(() => {
  const ref = session.reference.value;
  const op = ref?.operations.find((o) => o.method === 'GET' && o.scope && !o.path.includes('{'));
  return ref && op ? { summary: op.summary, code: buildSnippet(ref, op, 'curl', 'apiKey') } : null;
});
const tokenOps = computed(() => ['/auth/token', '/auth/token/refresh', '/auth/token/revoke']
  .flatMap((path) => session.reference.value?.operations.filter((o) => o.path === path && o.method === 'POST') ?? []));
const rateLimits = computed(() => session.reference.value?.rateLimits ?? []);

function windowLabel(seconds: number): string {
  if (seconds % 3600 === 0) return seconds === 3600 ? 'giờ' : `${seconds / 3600} giờ`;
  if (seconds % 60 === 0) return seconds === 60 ? 'phút' : `${seconds / 60} phút`;
  return `${seconds} giây`;
}

const json = (value: unknown) => JSON.stringify(value, null, 2);
const META = { request_id: 'req_vi_du_01', timestamp: '2026-01-15T09:00:00+07:00' };
const SUCCESS = json({ success: true, data: { id: 101, name: 'Nguyễn Văn A' }, meta: META, errors: null });
const FAILURE = json({
  success: false,
  data: null,
  meta: META,
  errors: [{ code: 'validation_error', field: 'phone', message: 'Số điện thoại không hợp lệ.' }],
});
const PAGINATION = json({
  meta: { pagination: { page: 1, per_page: 20, total: 57, total_pages: 3, has_next: true, has_prev: false } },
});
const ERRORS = [
  ['400', 'Yêu cầu sai định dạng', 'Kiểm tra tham số và nội dung gửi lên.'],
  ['401', 'Chưa xác thực', 'Khóa hoặc token sai, hết hạn hoặc đã thu hồi.'],
  ['403', 'Không đủ quyền', 'Bổ sung phạm vi cho khóa hoặc dùng tài khoản có quyền.'],
  ['404', 'Không tìm thấy', 'Kiểm tra đường dẫn và ID.'],
  ['422', 'Dữ liệu không hợp lệ', 'Xem errors[].field để biết trường cần sửa.'],
  ['429', 'Gửi quá nhiều yêu cầu', 'Đợi số giây trong header Retry-After rồi gửi lại.'],
  ['500', 'Lỗi máy chủ', 'Thử lại sau, gửi kèm request_id nếu lỗi lặp lại.'],
];
</script>

<template>
  <div class="overview">
    <SectionCard title="Kết nối trong 3 bước">
      <ol class="steps">
        <li>
          <p>Tạo khóa API và chỉ chọn những quyền cần dùng.</p>
          <Button label="Tạo khóa API" icon="pi pi-key" size="small" @click="emit('createKey')" />
        </li>
        <li><p>Gửi khóa trong header <code>X-API-Key</code> của mỗi yêu cầu.</p></li>
        <li>
          <p>Mở Danh mục API để xem tham số và dùng thử.</p>
          <Button label="Xem danh mục API" link size="small" class="green-link" @click="emit('openReference')" />
        </li>
      </ol>
      <CodeBlock v-if="sample" :code="sample.code" :label="`cURL: ${sample.summary}`" />
    </SectionCard>

    <SectionCard title="Địa chỉ gốc">
      <CodeBlock v-if="session.reference.value" :code="session.reference.value.baseUrl" label="Base URL" />
      <LoadingState v-else-if="session.specStatus.value !== 'error'" variant="skeleton-text" :rows="1" />
      <template v-else>
        <p class="muted">Không tải được địa chỉ gốc. {{ session.specError.value }}</p>
        <Button label="Thử lại" icon="pi pi-refresh" outlined size="small" @click="session.loadSpec()" />
      </template>
      <p v-if="session.reference.value" class="after">Mọi đường dẫn trong tài liệu đều nối tiếp sau địa chỉ này.</p>
    </SectionCard>

    <SectionCard title="Xác thực">
      <div class="auth-grid">
        <div>
          <h3>Khóa API</h3>
          <p>Dùng cho máy chủ gọi máy chủ. Khóa có phạm vi quyền riêng, có thể đặt ngày hết hạn và thu hồi bất cứ lúc nào.</p>
          <CodeBlock code="X-API-Key: <API_KEY>" label="Header" />
        </div>
        <div>
          <h3>Access token</h3>
          <p>Dùng khi cần thao tác với đúng quyền của một tài khoản. Đổi tên đăng nhập và mật khẩu lấy access token và refresh token.</p>
          <CodeBlock code="Authorization: Bearer <ACCESS_TOKEN>" label="Header" />
          <ul v-if="tokenOps.length" class="token-ops">
            <li v-for="op in tokenOps" :key="op.id">
              <RouterLink :to="{ query: { tab: 'reference', op: op.id } }">
                <MethodBadge :method="op.method" /> <ApiPath :path="op.path" />
              </RouterLink>
            </li>
          </ul>
          <p>Mỗi lần làm mới sẽ cấp refresh token mới và token cũ hết hiệu lực. Dùng lại refresh token cũ sẽ khiến phiên bị thu hồi.</p>
        </div>
      </div>
      <Message severity="warn" :closable="false" class="after">
        Không đặt khóa API hoặc mật khẩu trong mã chạy trên trình duyệt hay ứng dụng cài trên máy người dùng. Ai xem được mã cũng lấy được khóa.
      </Message>
    </SectionCard>

    <SectionCard title="Cấu trúc phản hồi">
      <p>Mọi phản hồi JSON đều có chung một lớp bọc gồm <code>success</code>, <code>data</code>, <code>meta</code> và <code>errors</code>.</p>
      <div class="stack">
        <CodeBlock :code="SUCCESS" label="Thành công" json />
        <CodeBlock :code="FAILURE" label="Có lỗi" json />
      </div>
      <p class="after">
        Kiểm tra <code>success</code> trước khi đọc <code>data</code>. Khi báo lỗi cho bộ phận hỗ trợ, gửi kèm <code>meta.request_id</code>.
        Riêng file PDF và tệp tải xuống trả về nội dung nhị phân, không có lớp bọc này.
      </p>
    </SectionCard>

    <SectionCard title="Phân trang">
      <p>Danh sách nhận <code>page</code> (bắt đầu từ 1) và <code>per_page</code>. Dùng <code>has_next</code> để biết còn trang sau hay không.</p>
      <CodeBlock :code="PAGINATION" label="meta.pagination" json />
    </SectionCard>

    <SectionCard title="Mã lỗi">
      <dl class="errors">
        <div v-for="[code, meaning, fix] in ERRORS" :key="code" class="error-row">
          <dt><code>{{ code }}</code> {{ meaning }}</dt>
          <dd>{{ fix }}</dd>
        </div>
      </dl>
    </SectionCard>

    <SectionCard title="Giới hạn tần suất">
      <dl v-if="rateLimits.length" class="errors">
        <div v-for="r in rateLimits" :key="r.label" class="error-row">
          <dt>{{ r.label }}</dt>
          <dd>{{ r.limit }} yêu cầu mỗi {{ windowLabel(r.window_seconds) }}</dd>
        </div>
      </dl>
      <p>Khi vượt giới hạn, máy chủ trả về mã 429. Đợi số giây trong header <code>Retry-After</code> rồi gửi lại.</p>
    </SectionCard>
  </div>
</template>

<style scoped>
.overview { max-width: 880px; display: flex; flex-direction: column; gap: var(--space-5); font-size: 0.9rem; container-type: inline-size; }
.overview p { margin: 0 0 var(--space-3); }
.overview p:last-child { margin-bottom: 0; }
.overview .after { margin-top: var(--space-3); }
.muted { color: var(--p-text-muted-color); }
h3 { margin: 0 0 var(--space-2); font-size: 0.9rem; font-weight: 600; color: var(--app-text-strong); }
code { font-family: var(--font-mono); font-size: 0.8125rem; overflow-wrap: anywhere; }
.steps { margin: 0 0 var(--space-4); padding-left: var(--space-5); display: flex; flex-direction: column; gap: var(--space-3); }
.steps p { margin-bottom: var(--space-2); }
.green-link { padding-left: 0; color: var(--app-sidebar-active-color); }
.stack { display: grid; gap: var(--space-3); }
.auth-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: var(--space-5); }
.auth-grid > div > * + * { margin-top: var(--space-3); }
.token-ops { list-style: none; margin: 0; padding: 0; }
.token-ops a { display: flex; align-items: center; gap: var(--space-2); min-height: 40px; text-decoration: none; color: var(--app-sidebar-active-color); }
.token-ops a:hover { text-decoration: underline; }
.errors { margin: 0 0 var(--space-3); }
.error-row { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 3fr); gap: var(--space-1) var(--space-4); padding: var(--space-2) 0; border-bottom: 1px solid var(--app-divider); }
.error-row dt { font-weight: 500; color: var(--app-text-strong); }
.error-row dd { margin: 0; }
@container (max-width: 640px) {
  .auth-grid, .error-row { grid-template-columns: minmax(0, 1fr); }
  .overview :deep(.section-body), .overview :deep(.section-head) { padding: var(--space-3); }
}
</style>
