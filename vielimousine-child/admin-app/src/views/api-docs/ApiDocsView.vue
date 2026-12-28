<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import Button from 'primevue/button';
import Tab from 'primevue/tab';
import TabList from 'primevue/tablist';
import Tabs from 'primevue/tabs';
import PageHeader from '@/components/PageHeader.vue';
import ApiOverview from '@/components/api-docs/ApiOverview.vue';
import ApiKeyPanel from '@/components/api-docs/keys/ApiKeyPanel.vue';
import ReferencePanel from '@/components/api-docs/reference/ReferencePanel.vue';
import { createApiDocsSession, provideApiDocsSession } from '@/composables/useApiDocsSession';
import { downloadBlob } from '@/services/api-docs/display';
import { useUIStore } from '@/stores/ui.store';

const TABS = [
  { value: 'overview', label: 'Bắt đầu' },
  { value: 'reference', label: 'Danh mục API' },
  { value: 'keys', label: 'Khóa API' },
] as const;
type TabKey = (typeof TABS)[number]['value'];

const ui = useUIStore();
const route = useRoute();
const router = useRouter();
const session = createApiDocsSession();
provideApiDocsSession(session);

const tab = computed<TabKey>(() => TABS.find((t) => t.value === route.query.tab)?.value ?? 'overview');
const keyPanel = ref<InstanceType<typeof ApiKeyPanel> | null>(null);
/** Endpoint đang xem được nhớ lại khi quay về từ tab khác. */
let lastReferenceQuery: Record<string, unknown> = {};

async function goTo(next: TabKey) {
  if (tab.value === 'reference') lastReferenceQuery = { op: route.query.op, view: route.query.view };
  const extra = next === 'reference' ? lastReferenceQuery : {};
  await router.push({ query: { tab: next, ...extra } as Record<string, string> });
}
async function createKey() {
  await goTo('keys');
  await nextTick();
  keyPanel.value?.openCreate();
}
async function tryKey() {
  // Khóa vừa tạo chỉ gọi được endpoint có phạm vi, nên mở luôn một endpoint như vậy.
  const op = session.reference.value?.operations.find((o) => o.id === lastReferenceQuery.op && o.scope)
    ?? session.reference.value?.operations.find((o) => o.scope && o.method === 'GET');
  await router.push({ query: { tab: 'reference', ...(op ? { op: op.id } : {}), view: 'try' } });
}

function downloadSpec() {
  const doc = session.reference.value?.doc;
  if (doc) downloadBlob(new Blob([JSON.stringify(doc, null, 2)], { type: 'application/json' }), 'openapi.json');
}

/** Topbar cao hơn --topbar-height tùy nội dung, nên đo vị trí thật thay vì tính từ biến. */
const root = ref<HTMLElement | null>(null);
const pageTop = ref(105);
function measureTop() {
  if (root.value) pageTop.value = Math.round(root.value.getBoundingClientRect().top + window.scrollY);
}

onMounted(() => {
  measureTop();
  window.addEventListener('resize', measureTop);
  ui.setBreadcrumb([{ label: 'Tài liệu API' }]);
  void session.loadSpec();
});
onBeforeUnmount(() => {
  window.removeEventListener('resize', measureTop);
  session.destroy();
});
</script>

<template>
  <div ref="root" class="api-docs" :style="{ '--page-top': `${pageTop}px` }" :class="{ bounded: tab === 'reference' }">
    <PageHeader
      title="Tài liệu API" icon="pi pi-code"
      subtitle="Tra cứu, dùng thử và cấp quyền truy cập cho ứng dụng, hệ thống bên ngoài"
    >
      <Button
        label="Tải openapi.json" icon="pi pi-download" outlined severity="secondary"
        :disabled="!session.reference.value" @click="downloadSpec"
      />
    </PageHeader>

    <Tabs :value="tab" scrollable class="tabs" @update:value="(v) => goTo(v as TabKey)">
      <TabList>
        <Tab v-for="t in TABS" :id="`api-tab-${t.value}`" :key="t.value" :value="t.value" :aria-controls="`api-panel-${t.value}`">{{ t.label }}</Tab>
      </TabList>
    </Tabs>

    <div :id="`api-panel-${tab}`" class="panel" role="tabpanel" :aria-labelledby="`api-tab-${tab}`">
      <ApiOverview v-if="tab === 'overview'" @create-key="createKey" @open-reference="goTo('reference')" />
      <ReferencePanel v-else-if="tab === 'reference'" @create-key="createKey" />
      <ApiKeyPanel v-else ref="keyPanel" @try-key="tryKey" />
    </div>
  </div>
</template>

<style scoped>
.api-docs {
  --p-button-text-danger-color: var(--app-on-tint-danger);
  --p-button-outlined-danger-color: var(--app-on-tint-danger);
  display: flex; flex-direction: column; min-width: 0; }
.tabs { margin-bottom: var(--space-4); }
.tabs :deep(.p-tablist-tab-list) { background: none; }
.tabs :deep(.p-tab) { font-family: inherit; }
.panel { min-width: 0; }
/*
 * .content của DefaultLayout không có chiều cao cố định nên position: sticky vô tác dụng.
 * Tab danh mục tự giới hạn theo màn hình để mỗi cột cuộn riêng.
 */
@media (min-width: 769px) {
  .api-docs.bounded:not(:has(.reference.narrow)) { height: calc(100dvh - var(--page-top) - var(--space-6)); min-height: 680px; }
  .bounded .panel { flex: 1; min-height: 0; display: flex; flex-direction: column; }
}
@media (max-width: 480px) {
  .tabs :deep(.p-tab) { padding: var(--space-3) var(--space-2); font-size: 0.85rem; }
}
</style>
