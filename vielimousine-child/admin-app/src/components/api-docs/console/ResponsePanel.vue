<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import Button from 'primevue/button';
import Message from '../ApiMessage.vue';
import Tab from 'primevue/tab';
import TabList from 'primevue/tablist';
import TabPanel from 'primevue/tabpanel';
import TabPanels from 'primevue/tabpanels';
import Tabs from 'primevue/tabs';
import EmptyState from '@/components/EmptyState.vue';
import LoadingState from '@/components/LoadingState.vue';
import StatusTag from '@/components/StatusTag.vue';
import CodeBlock from '../CodeBlock.vue';
import type { RunState } from '@/composables/useApiDocsSession';
import { downloadBlob, formatBytes, statusSeverity } from '@/services/api-docs/display';
import type { ApiOperation } from '@/services/api-docs/parseOpenApi';

const DISPLAY_LIMIT = 200 * 1024;

const props = defineProps<{ op: ApiOperation; run: RunState | undefined; waitSeconds: number }>();
const emit = defineEmits<{ retry: [] }>();

const tab = ref('body');
const res = computed(() => props.run?.response ?? null);
const running = computed(() => props.run?.status === 'running');
const mime = computed(() => res.value?.contentType.split(';')[0].trim().toLowerCase() ?? '');
const isPdf = computed(() => mime.value === 'application/pdf');
const isImage = computed(() => mime.value.startsWith('image/'));
const truncated = computed(() => (res.value?.text.length ?? 0) > DISPLAY_LIMIT);
const shownText = computed(() => (truncated.value ? res.value!.text.slice(0, DISPLAY_LIMIT) : res.value?.text ?? ''));
const headerText = computed(() => res.value?.headers.map(([k, v]) => `${k}: ${v}`).join('\n') ?? '');
const sentAt = computed(() => (props.run ? new Date(props.run.sentAt).toLocaleTimeString('vi-VN') : ''));
const announcement = computed(() => {
  if (props.run?.status === 'done' && res.value) return `Đã nhận phản hồi ${res.value.status} sau ${res.value.durationMs} ms`;
  return '';
});

const hint = computed(() => {
  const r = res.value;
  if (!r || props.op.auth !== 'user') return r?.status === 429 && props.waitSeconds ? `Gửi quá nhanh. Thử lại sau ${props.waitSeconds} giây.` : '';
  if (r.status === 401) {
    return props.run?.mode === 'session'
      ? 'Máy chủ không chấp nhận phiên hiện tại cho yêu cầu này.'
      : 'Khóa hoặc token không hợp lệ, đã hết hạn hoặc bị thu hồi. Phiên quản trị của bạn không bị ảnh hưởng.';
  }
  if (r.status === 403) {
    return props.run?.mode === 'apiKey' && props.op.scope
      ? `Thiếu quyền. Endpoint này cần phạm vi ${props.op.scope}.`
      : 'Thiếu quyền. Tài khoản này không được phép gọi endpoint.';
  }
  if (r.status === 429) return props.waitSeconds ? `Gửi quá nhanh. Thử lại sau ${props.waitSeconds} giây.` : 'Gửi quá nhanh. Hãy đợi một lúc rồi thử lại.';
  return '';
});

/** CSP của trang quản trị chỉ cho ảnh từ self, data: và https:, nên không dùng blob: ở đây. */
const imageUrl = ref('');
watch(res, (r) => {
  imageUrl.value = '';
  tab.value = 'body';
  if (!r?.blob || r.kind !== 'file' || !isImage.value) return;
  const reader = new FileReader();
  reader.onload = () => {
    if (res.value === r) imageUrl.value = String(reader.result);
  };
  reader.readAsDataURL(r.blob);
}, { immediate: true });

const EXTENSIONS: Record<string, string> = {
  'application/pdf': 'pdf', 'application/json': 'json', 'text/csv': 'csv', 'text/html': 'html', 'application/zip': 'zip',
  'image/png': 'png', 'image/jpeg': 'jpg', 'image/webp': 'webp',
};
const filename = computed(() => res.value?.filename ?? `phan-hoi.${EXTENSIONS[mime.value] ?? (res.value?.kind === 'text' ? 'txt' : 'bin')}`);
function download() {
  if (res.value?.blob) downloadBlob(res.value.blob, filename.value);
}
function openPdf() {
  if (!res.value?.blob) return;
  // Ép kiểu PDF: blob mở cùng origin nên không được để trình duyệt dựng thành HTML.
  const url = URL.createObjectURL(new Blob([res.value.blob], { type: 'application/pdf' }));
  window.open(url, '_blank', 'noopener');
  setTimeout(() => URL.revokeObjectURL(url), 60_000);
}
</script>

<template>
  <section class="response" aria-labelledby="response-title" :aria-busy="running">
    <h3 id="response-title">Phản hồi</h3>
    <p class="sr-only" aria-live="polite">{{ announcement }}</p>

    <EmptyState
      v-if="!run" inset icon="pi pi-send" title="Chưa có phản hồi" description="Gửi yêu cầu để xem kết quả tại đây."
    />
    <LoadingState v-else-if="running && !res" variant="skeleton-text" :rows="6" />
    <Message v-else-if="run.status === 'cancelled'" severity="secondary" :closable="false">{{ run.error }}</Message>
    <template v-else-if="run.status === 'error'">
      <Message severity="error" :closable="false">{{ run.error }}</Message>
      <Button label="Gửi lại" icon="pi pi-refresh" outlined size="small" class="retry" @click="emit('retry')" />
    </template>

    <div v-else-if="res" :class="{ dimmed: running }">
      <div class="summary">
        <StatusTag :value="String(res.status)" :label="`${res.status} ${res.statusText}`.trim()" :severity="statusSeverity(res.status)" />
        <span>{{ res.durationMs }} ms</span>
        <span>{{ formatBytes(res.size) }}</span>
        <span>{{ sentAt }}</span>
        <Button v-if="res.blob" label="Tải xuống" icon="pi pi-download" text size="small" severity="secondary" class="dl" @click="download" />
      </div>
      <Message v-if="hint" severity="warn" :closable="false" size="small" class="hint">{{ hint }}</Message>

      <Tabs v-model:value="tab">
        <TabList><Tab value="body">Nội dung</Tab><Tab value="headers">Header</Tab></TabList>
        <TabPanels>
          <TabPanel value="body">
            <p v-if="res.kind === 'empty'" class="plain">Phản hồi không có nội dung.</p>
            <template v-else-if="res.kind === 'file'">
              <p class="plain">
                <template v-if="isPdf">Tệp PDF, {{ formatBytes(res.size) }}</template>
                <template v-else>{{ filename }}<br>{{ mime || 'Không rõ kiểu' }}, {{ formatBytes(res.size) }}</template>
              </p>
              <img v-if="imageUrl" :src="imageUrl" alt="Ảnh trong phản hồi" class="preview">
              <div class="file-actions">
                <Button v-if="isPdf" label="Mở trong thẻ mới" icon="pi pi-external-link" outlined size="small" @click="openPdf" />
              </div>
            </template>
            <template v-else>
              <p v-if="truncated" class="plain">Phản hồi dài {{ formatBytes(res.size) }}, chỉ hiển thị phần đầu. Tải xuống để xem đầy đủ.</p>
              <CodeBlock :code="shownText" :copy-text="res.text" :label="mime || 'text'" :json="res.kind === 'json'" max-height="60vh" />
            </template>
          </TabPanel>
          <TabPanel value="headers">
            <CodeBlock :code="headerText" label="Header phản hồi" max-height="60vh" />
          </TabPanel>
        </TabPanels>
      </Tabs>
    </div>
  </section>
</template>

<style scoped>
.response { min-width: 0; }
/* Hai cột: ghim phản hồi trong khung chi tiết để luôn thấy kết quả khi form dài. */
@container endpoint (min-width: 780px) {
  .response { position: sticky; top: 0; max-height: calc(var(--pane-height, none) - 2 * var(--space-5)); overflow-y: auto; }
}
h3 { margin: 0 0 var(--space-2); font-size: 0.85rem; font-weight: 600; color: var(--app-text-strong); }
.dimmed { opacity: 0.5; }
.summary { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2) var(--space-3); font-size: 0.8rem; color: var(--p-text-muted-color); }
.dl { margin-left: auto; }
.hint, .retry { margin-top: var(--space-2); }
.plain { margin: 0 0 var(--space-3); font-size: 0.9rem; overflow-wrap: anywhere; }
.preview { display: block; max-width: 100%; max-height: 50vh; border-radius: var(--radius-md); border: 1px solid var(--app-card-border); }
.file-actions { display: flex; gap: var(--space-2); }
:deep(.p-tabpanels) { padding: var(--space-3) 0 0; background: none; }
:deep(.p-tab) { font-family: inherit; padding: var(--space-2) var(--space-3); font-size: 0.85rem; }
:deep(.p-tablist-tab-list) { background: none; }
</style>
