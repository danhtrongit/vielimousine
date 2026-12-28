<script setup lang="ts">
import { computed } from 'vue';
import CodeSamples from './CodeSamples.vue';
import ParamList from './ParamList.vue';
import ResponseSamples from './ResponseSamples.vue';
import SchemaTree from './SchemaTree.vue';
import type { ApiOperation, ApiReference } from '@/services/api-docs/parseOpenApi';

const props = defineProps<{ reference: ApiReference; op: ApiOperation }>();

const SECTIONS = [
  { in: 'path', title: 'Tham số đường dẫn' },
  { in: 'query', title: 'Tham số truy vấn' },
  { in: 'header', title: 'Header' },
] as const;
const sections = computed(() => SECTIONS.map((s) => ({ ...s, params: props.op.params.filter((p) => p.in === s.in) })));
const empty = computed(() => !props.op.params.length && !props.op.body);
</script>

<template>
  <div class="endpoint-grid">
    <div class="col">
      <p v-if="empty" class="none">Endpoint này không cần tham số.</p>
      <ParamList v-for="s in sections" :key="s.in" :title="s.title" :params="s.params" :doc="reference.doc" />
      <section v-for="m in op.body?.media ?? []" :key="m.contentType">
        <h3>Nội dung gửi lên <code>{{ m.contentType }}</code></h3>
        <p v-if="op.body?.description" class="desc">{{ op.body.description }}</p>
        <SchemaTree :key="op.id" :doc="reference.doc" :schema="m.schema" />
      </section>
    </div>
    <div class="col">
      <CodeSamples :reference="reference" :op="op" />
      <ResponseSamples :op="op" :doc="reference.doc" />
    </div>
  </div>
</template>

<style scoped>
.col { display: flex; flex-direction: column; gap: var(--space-5); min-width: 0; }
.none, .desc { margin: 0; font-size: 0.9rem; }
.none { color: var(--p-text-muted-color); }
h3 { margin: 0 0 var(--space-1); font-size: 0.85rem; font-weight: 600; color: var(--app-text-strong); }
h3 code { font: 0.75rem var(--font-mono); color: var(--p-text-muted-color); margin-left: var(--space-1); }
</style>
