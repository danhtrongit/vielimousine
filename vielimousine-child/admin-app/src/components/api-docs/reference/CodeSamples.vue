<script setup lang="ts">
import { computed } from 'vue';
import Select from 'primevue/select';
import Tab from 'primevue/tab';
import TabList from 'primevue/tablist';
import TabPanel from 'primevue/tabpanel';
import TabPanels from 'primevue/tabpanels';
import Tabs from 'primevue/tabs';
import CodeBlock from '../CodeBlock.vue';
import { useApiDocsSession } from '@/composables/useApiDocsSession';
import { buildSnippet, SNIPPET_LANGS, type SnippetAuth, type SnippetLang } from '@/services/api-docs/snippets';
import type { ApiOperation, ApiReference } from '@/services/api-docs/parseOpenApi';

const props = defineProps<{ reference: ApiReference; op: ApiOperation }>();
const { snippetLang, snippetAuth } = useApiDocsSession();

const authOptions = computed(() => [
  { label: 'Khóa API', value: 'apiKey', disabled: !props.op.scope },
  { label: 'Access token', value: 'bearer', disabled: false },
]);
const auth = computed<SnippetAuth>({
  get: () => (props.op.scope ? snippetAuth.value : 'bearer'),
  set: (v) => { snippetAuth.value = v; },
});
const code = computed(() => buildSnippet(props.reference, props.op, snippetLang.value, auth.value));
</script>

<template>
  <section>
    <div class="head">
      <h3>Mã mẫu</h3>
      <div v-if="op.auth === 'user'" class="auth">
        <label for="snippet-auth">Xác thực bằng</label>
        <Select
          v-model="auth" label-id="snippet-auth" :options="authOptions" option-label="label" option-value="value"
          option-disabled="disabled" size="small" aria-label="Xác thực bằng"
        />
      </div>
    </div>
    <Tabs :value="snippetLang" scrollable @update:value="(v) => (snippetLang = v as SnippetLang)">
      <TabList>
        <Tab v-for="l in SNIPPET_LANGS" :key="l.value" :value="l.value">{{ l.label }}</Tab>
      </TabList>
      <TabPanels>
        <TabPanel v-for="l in SNIPPET_LANGS" :key="l.value" :value="l.value">
          <CodeBlock v-if="l.value === snippetLang" :code="code" :label="l.label" max-height="420px" />
        </TabPanel>
      </TabPanels>
    </Tabs>
  </section>
</template>

<style scoped>
.head { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: var(--space-2); }
h3 { margin: 0; font-size: 0.85rem; font-weight: 600; color: var(--app-text-strong); }
.auth { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); font-size: 0.8rem; color: var(--p-text-muted-color); }
:deep(.p-tabpanels) { padding: var(--space-3) 0 0; background: none; }
:deep(.p-tab) { font-family: inherit; padding: var(--space-2) var(--space-3); font-size: 0.85rem; }
:deep(.p-tablist-tab-list) { background: none; }
</style>
