<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import Button from 'primevue/button';
import Drawer from 'primevue/drawer';
import EmptyState from '@/components/EmptyState.vue';
import LoadingState from '@/components/LoadingState.vue';
import EndpointDocs from './EndpointDocs.vue';
import EndpointHeader from './EndpointHeader.vue';
import EndpointNav from './EndpointNav.vue';
import TryConsole from '../console/TryConsole.vue';
import { CLOSE_BUTTON } from '@/services/api-docs/display';
import { useApiDocsSession } from '@/composables/useApiDocsSession';

const NARROW = 900;

const emit = defineEmits<{ createKey: [] }>();
const session = useApiDocsSession();
const route = useRoute();
const router = useRouter();

const root = ref<HTMLElement | null>(null);
const detail = ref<HTMLElement | null>(null);
const narrow = ref(false);
const drawer = ref(false);
/** Chiều cao khung chi tiết, để cột phản hồi ghim lại và tự cuộn bên trong. */
const paneHeight = ref(0);
let focusAfterClose = false;

const reference = computed(() => session.reference.value);
const op = computed(() => {
  const all = reference.value?.operations ?? [];
  return all.find((o) => o.id === route.query.op) ?? reference.value?.groups[0]?.operations[0] ?? null;
});
const view = computed<'docs' | 'try'>(() => (route.query.view === 'try' ? 'try' : 'docs'));

function setView(next: 'docs' | 'try') {
  void router.replace({ query: { tab: 'reference', op: op.value?.id, view: next } });
}

let observer: ResizeObserver | undefined;
onMounted(() => {
  if (typeof ResizeObserver === 'undefined' || !root.value) return;
  observer = new ResizeObserver(([entry]) => {
    narrow.value = entry.contentRect.width < NARROW;
    paneHeight.value = narrow.value ? 0 : entry.contentRect.height;
    if (!narrow.value) drawer.value = false;
  });
  observer.observe(root.value);
});
onBeforeUnmount(() => observer?.disconnect());

watch(() => op.value?.id, async () => {
  await nextTick();
  detail.value?.scrollTo?.({ top: 0 });
});

function onSelect() {
  if (!drawer.value) return;
  focusAfterClose = true;
  drawer.value = false;
}
function onDrawerHidden() {
  if (!focusAfterClose) return;
  focusAfterClose = false;
  document.getElementById('endpoint-title')?.focus();
}
</script>

<template>
  <div ref="root" class="reference" :class="{ narrow }">
    <EmptyState
      v-if="session.specStatus.value === 'error'" class="pane" icon="pi pi-exclamation-triangle"
      title="Không tải được tài liệu API" :description="session.specError.value"
    >
      <Button label="Thử lại" icon="pi pi-refresh" outlined @click="session.loadSpec()" />
    </EmptyState>

    <template v-else-if="!reference || !op">
      <div v-if="!narrow" class="pane"><LoadingState variant="skeleton-text" :rows="8" /></div>
      <div class="pane"><LoadingState variant="skeleton-text" :rows="6" /></div>
    </template>

    <template v-else>
      <div v-if="!narrow" class="pane nav-pane">
        <EndpointNav :groups="reference.groups" :current="op" :view="view" />
      </div>
      <template v-else>
        <Button label="Chọn endpoint" icon="pi pi-list" outlined class="picker" @click="drawer = true" />
        <Drawer
          v-model:visible="drawer" header="Danh sách endpoint" position="left" :close-button-props="CLOSE_BUTTON"
          :style="{ width: 'min(360px, 100vw)' }" :pt="{ content: { style: 'padding: 0; overflow: hidden' } }"
          @after-hide="onDrawerHidden"
        >
          <EndpointNav :groups="reference.groups" :current="op" :view="view" @select="onSelect" />
        </Drawer>
      </template>

      <article ref="detail" class="pane detail" aria-labelledby="endpoint-title"
        :style="paneHeight ? { '--pane-height': `${paneHeight}px` } : undefined"
     >
        <div class="endpoint">
          <EndpointHeader :op="op" :base-url="reference.baseUrl" :view="view" @update:view="setView" />
          <EndpointDocs v-if="view === 'docs'" :reference="reference" :op="op" />
          <TryConsole v-else :key="op.id" :reference="reference" :op="op" @create-key="emit('createKey')" />
        </div>
      </article>
    </template>
  </div>
</template>

<style scoped>
.reference {
  flex: 1; min-height: 520px;
  display: grid; grid-template-columns: 280px minmax(0, 1fr); grid-template-rows: minmax(0, 1fr); gap: var(--space-5);
}
.reference.narrow { display: flex; flex-direction: column; gap: var(--space-3); min-height: 0; }
.pane {
  background: var(--app-card-bg); border: 1px solid var(--app-card-border); border-radius: var(--radius-lg);
  min-width: 0; min-height: 0;
}
.reference:not(.narrow) > .empty-state { grid-column: 1 / -1; }
.nav-pane { overflow: hidden; }
/* relative: giữ phần tử .sr-only (absolute) trong khung cuộn, nếu không trang bị kéo dài thêm. */
.detail { position: relative; overflow-y: auto; padding: var(--space-5); }
.narrow .detail { overflow: visible; }
.picker { width: 100%; }
.endpoint { container: endpoint / inline-size; display: flex; flex-direction: column; gap: var(--space-5); }
.endpoint :deep(.endpoint-grid) {
  display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: var(--space-6); align-items: start;
}
@container endpoint (max-width: 779.98px) {
  .endpoint :deep(.endpoint-grid) { grid-template-columns: minmax(0, 1fr); }
}
@media (max-width: 768px) {
  .detail { padding: var(--space-3); }
}
</style>
