<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router';
import Button from 'primevue/button';
import Column from 'primevue/column';
import DataTable from 'primevue/datatable';
import SelectButton from 'primevue/selectbutton';
import EmptyState from '@/components/EmptyState.vue';
import LoadingState from '@/components/LoadingState.vue';
import SectionCard from '@/components/SectionCard.vue';
import StatusTag from '@/components/StatusTag.vue';
import ApiKeyCreateDialog from './ApiKeyCreateDialog.vue';
import ApiKeyRevealDialog from './ApiKeyRevealDialog.vue';
import ApiKeyRevokeDialog from './ApiKeyRevokeDialog.vue';
import ApiKeyScopes from './ApiKeyScopes.vue';
import { apiKeysApi } from '@/api/apiKeys.api';
import { useApiDocsSession } from '@/composables/useApiDocsSession';
import { formatDateTime } from '@/composables/useFormat';
import { useNotify } from '@/composables/useNotify';
import { formatYmd, keyStatus } from '@/services/api-docs/apiKeyDisplay';
import { loadErrorMessage } from '@/services/api-docs/errors';
import type { ApiKey, CreatedApiKey } from '@/types/apiKey';

const WIDE = 860;
/** Dưới mức này bảng chỉ đủ chỗ cho 2 chip phạm vi. */
const ROOMY = 1000;

const emit = defineEmits<{ tryKey: [] }>();
const { credential } = useApiDocsSession();
const notify = useNotify();

const keys = ref<ApiKey[]>([]);
const status = ref<'loading' | 'ready' | 'error'>('loading');
const loadError = ref('');
const filter = ref<'active' | 'all'>('active');
const creating = ref(false);
const saving = ref(false);
const created = ref<CreatedApiKey | null>(null);
const revoking = ref<ApiKey | null>(null);

const activeKeys = computed(() => keys.value.filter((k) => k.status === 'active'));
const shown = computed(() => (filter.value === 'active' ? activeKeys.value : keys.value));
const filters = computed(() => [
  { label: `Đang hoạt động (${activeKeys.value.length})`, value: 'active' },
  { label: `Tất cả (${keys.value.length})`, value: 'all' },
]);

async function load() {
  // Giữ bảng cũ trên màn hình khi chỉ làm mới.
  if (!keys.value.length) status.value = 'loading';
  loadError.value = '';
  try {
    keys.value = (await apiKeysApi.list()).data;
    status.value = 'ready';
  } catch (e) {
    loadError.value = loadErrorMessage(e);
    status.value = 'error';
  }
}

const root = ref<HTMLElement | null>(null);
const wide = ref(true);
const chipLimit = ref(3);
let observer: ResizeObserver | undefined;
onMounted(() => {
  void load();
  if (typeof ResizeObserver === 'undefined' || !root.value) return;
  observer = new ResizeObserver(([entry]) => { 
    wide.value = entry.contentRect.width >= WIDE;
    chipLimit.value = entry.contentRect.width >= ROOMY ? 3 : 2;
  });
  observer.observe(root.value);
});
onBeforeUnmount(() => observer?.disconnect());

function openCreate() { creating.value = true; }
defineExpose({ openCreate });

function onCreated(key: CreatedApiKey) {
  created.value = key;
  // Danh sách chỉ giữ phần không bí mật.
  const { key: _secret, ...row } = key;
  void _secret;
  keys.value = [row, ...keys.value];
}
function closeReveal() {
  created.value = null;
  void load();
}
function onTryKey(key: string) {
  credential.apiKey = key;
  credential.mode = 'apiKey';
  created.value = null;
  emit('tryKey');
}
function onRevoked(key: ApiKey) {
  revoking.value = null;
  keys.value = keys.value.map((k) => (k.id === key.id ? key : k));
  if (credential.apiKey && credential.apiKey.startsWith(key.prefix)) credential.apiKey = '';
  notify.success('Đã thu hồi khóa');
}

function confirmLosingKey(): boolean {
  if (saving.value) return window.confirm('Khóa đang được tạo. Rời đi lúc này sẽ không xem được khóa. Vẫn rời đi?');
  if (created.value) return window.confirm('Khóa chỉ hiển thị một lần. Bạn đã lưu khóa và muốn rời đi?');
  return true;
}
onBeforeRouteLeave(confirmLosingKey);
// Nút Back giữa các tab chỉ đổi query trên cùng một route nên leave guard không chạy.
onBeforeRouteUpdate(confirmLosingKey);

const creator = (k: ApiKey) => (k.created_by ? `Tạo bởi ${k.created_by.display_name}` : 'Tài khoản đã xóa');
const expires = (k: ApiKey) => (k.expires_at ? formatYmd(k.expires_at) : 'Không hết hạn');
</script>

<template>
  <div ref="root" class="keys" :class="{ narrow: !wide }">
    <SectionCard title="Khóa API" subtitle="Mỗi hệ thống bên ngoài nên có một khóa riêng để dễ theo dõi và thu hồi." :flush="wide && shown.length > 0">
      <template #actions>
        <Button label="Tạo khóa" icon="pi pi-plus" @click="openCreate" />
      </template>

      <div v-if="keys.length" class="filter">
        <SelectButton v-model="filter" :options="filters" option-label="label" option-value="value" :allow-empty="false" aria-label="Lọc khóa" />
      </div>

      <LoadingState v-if="status === 'loading'" variant="skeleton-table" :rows="4" />
      <EmptyState v-else-if="status === 'error'" inset icon="pi pi-exclamation-circle" title="Không tải được danh sách khóa" :description="loadError">
        <Button label="Thử lại" icon="pi pi-refresh" outlined @click="load" />
      </EmptyState>
      <EmptyState
        v-else-if="!keys.length" inset icon="pi pi-key" title="Chưa có khóa API"
        description="Tạo khóa để ứng dụng, hệ thống bên ngoài kết nối với dữ liệu của bạn."
      >
        <Button label="Tạo khóa" icon="pi pi-plus" outlined @click="openCreate" />
      </EmptyState>
      <EmptyState v-else-if="!shown.length" inset icon="pi pi-key" title="Không có khóa đang hoạt động">
        <Button label="Xem tất cả" outlined @click="filter = 'all'" />
      </EmptyState>

      <DataTable v-else-if="wide" :value="shown" data-key="id">
        <Column header="Tên">
          <template #body="{ data }"><div class="name">{{ data.name }}</div><div class="sub">{{ creator(data) }}</div></template>
        </Column>
        <Column header="Khóa"><template #body="{ data }"><code class="nowrap">{{ data.prefix }}…</code></template></Column>
        <Column header="Phạm vi"><template #body="{ data }"><ApiKeyScopes :scopes="data.scopes" :key-name="data.name" :limit="chipLimit" /></template></Column>
        <Column header="Trạng thái">
          <template #body="{ data }">
            <StatusTag :value="data.status" size="sm" dot :label="keyStatus(data).label" :severity="keyStatus(data).severity" />
            <div v-if="keyStatus(data).note" class="sub">{{ keyStatus(data).note }}</div>
          </template>
        </Column>
        <Column header="Hết hạn"><template #body="{ data }"><span class="nowrap">{{ expires(data) }}</span></template></Column>
        <Column header="Dùng gần nhất">
          <template #body="{ data }">
            <template v-if="data.last_used_at"><span class="nowrap">{{ formatDateTime(data.last_used_at) }}</span><div class="sub">{{ data.last_used_ip }}</div></template>
            <span v-else class="nowrap">Chưa dùng</span>
          </template>
        </Column>
        <Column header="">
          <template #body="{ data }">
            <Button
              v-if="data.status === 'active'" label="Thu hồi" text size="small" severity="danger" class="nowrap"
              :aria-label="`Thu hồi khóa ${data.name}`" @click="revoking = data"
            />
          </template>
        </Column>
      </DataTable>

      <ul v-else class="cards">
        <li v-for="k in shown" :key="k.id">
          <div class="card-head">
            <span class="name">{{ k.name }}</span>
            <StatusTag :value="k.status" size="sm" dot :label="keyStatus(k).label" :severity="keyStatus(k).severity" />
          </div>
          <div class="sub">{{ creator(k) }}</div>
          <dl>
            <div><dt>Khóa</dt><dd><code>{{ k.prefix }}…</code></dd></div>
            <div><dt>Phạm vi</dt><dd><ApiKeyScopes :scopes="k.scopes" :key-name="k.name" /></dd></div>
            <div v-if="keyStatus(k).note"><dt>Thu hồi ngày</dt><dd>{{ keyStatus(k).note }}</dd></div>
            <div><dt>Hết hạn</dt><dd>{{ expires(k) }}</dd></div>
            <div>
              <dt>Dùng gần nhất</dt>
              <dd>{{ k.last_used_at ? formatDateTime(k.last_used_at) : 'Chưa dùng' }}<div v-if="k.last_used_ip" class="sub">{{ k.last_used_ip }}</div></dd>
            </div>
          </dl>
          <Button
            v-if="k.status === 'active'" label="Thu hồi" outlined severity="danger" fluid
            :aria-label="`Thu hồi khóa ${k.name}`" @click="revoking = k"
          />
        </li>
      </ul>
    </SectionCard>

    <ApiKeyCreateDialog v-model:visible="creating" v-model:saving="saving" @created="onCreated" />
    <ApiKeyRevealDialog :created="created" @close="closeReveal" @try-key="onTryKey" />
    <ApiKeyRevokeDialog :target="revoking" @close="revoking = null" @revoked="onRevoked" />
  </div>
</template>

<style scoped>
.filter { padding: var(--space-3) var(--space-5); }
.narrow .filter { padding: 0 0 var(--space-3); }
.narrow :deep(.section-head), .narrow :deep(.section-body) { padding: var(--space-3); }
.keys :deep(.p-datatable-thead > tr > th:first-child), .keys :deep(.p-datatable-tbody > tr > td:first-child) { padding-left: var(--space-5); }
.name { font-weight: 500; overflow-wrap: anywhere; color: var(--app-text-strong); }
.nowrap { white-space: nowrap; }
.sub { font-size: 0.8rem; color: var(--p-text-muted-color); overflow-wrap: anywhere; }
code { font: 0.8125rem/1.6 var(--font-mono); overflow-wrap: anywhere; }
.cards { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: var(--space-3); }
.cards li { padding: var(--space-3); border: 1px solid var(--app-card-border); border-radius: var(--radius-md); }
.card-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-2); }
dl { margin: var(--space-3) 0; display: flex; flex-direction: column; gap: var(--space-2); font-size: 0.875rem; }
dt { font-size: 0.8rem; color: var(--p-text-muted-color); }
dd { margin: 0; }
</style>
