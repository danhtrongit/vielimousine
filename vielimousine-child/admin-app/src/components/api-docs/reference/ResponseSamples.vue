<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import Select from 'primevue/select';
import CodeBlock from '../CodeBlock.vue';
import SchemaTree from './SchemaTree.vue';
import { statusName } from '@/services/api-docs/display';
import { isJsonType } from '@/services/api-docs/request';
import type { ApiOperation } from '@/services/api-docs/parseOpenApi';
import type { OpenApiDocument } from '@/types/openapi';

const props = defineProps<{ op: ApiOperation; doc: OpenApiDocument }>();

const status = ref('');
const exampleKey = ref('');
const showSchema = ref(false);

const response = computed(() => props.op.responses.find((r) => r.status === status.value));
const media = computed(() => response.value?.media[0]);
const textual = computed(() => !!media.value && (isJsonType(media.value.contentType) || media.value.contentType.startsWith('text/')));
const example = computed(() => media.value?.examples.find((e) => e.key === exampleKey.value) ?? media.value?.examples[0]);
const code = computed(() => {
  const value = example.value?.value;
  return typeof value === 'string' ? value : JSON.stringify(value, null, 2);
});
const options = computed(() => props.op.responses.map((r) => ({
  value: r.status, label: `${r.status} ${statusName(r.status)}`.trim(),
})));

watch(() => props.op, (op) => {
  status.value = (op.responses.find((r) => r.status.startsWith('2')) ?? op.responses[0])?.status ?? '';
  showSchema.value = false;
}, { immediate: true });
watch(media, (m) => { exampleKey.value = m?.examples[0]?.key ?? ''; }, { immediate: true });
</script>

<template>
  <section v-if="op.responses.length">
    <div class="head">
      <h3>Phản hồi mẫu</h3>
      <Select v-model="status" :options="options" option-label="label" option-value="value" size="small" aria-label="Mã trạng thái" />
    </div>
    <p v-if="response?.description" class="desc">{{ response.description }}</p>
    <p v-if="!media" class="desc">Phản hồi không có nội dung.</p>
    <template v-else-if="textual">
      <Select
        v-if="media.examples.length > 1" v-model="exampleKey" :options="media.examples"
        option-label="label" option-value="key" size="small" fluid aria-label="Ví dụ" class="examples"
      />
      <CodeBlock v-if="example" :code="code" :label="media.contentType" :json="isJsonType(media.contentType)" max-height="420px" />
      <template v-if="media.schema">
        <button type="button" class="disclosure" :aria-expanded="showSchema" @click="showSchema = !showSchema">
          <i :class="showSchema ? 'pi pi-chevron-down' : 'pi pi-chevron-right'" aria-hidden="true" />
          Cấu trúc dữ liệu trả về
        </button>
        <SchemaTree v-if="showSchema" :key="`${op.id}:${status}`" :doc="doc" :schema="media.schema" />
      </template>
    </template>
    <p v-else class="desc">Trả về tệp {{ media.contentType }}. Dùng thử để xem hoặc tải xuống.</p>
  </section>
</template>

<style scoped>
.head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-2); margin-bottom: var(--space-2); }
h3 { margin: 0; font-size: 0.85rem; font-weight: 600; color: var(--app-text-strong); }
.head :deep(.p-select) { max-width: 100%; }
.desc { margin: 0 0 var(--space-2); font-size: 0.9rem; overflow-wrap: anywhere; }
.examples { margin-bottom: var(--space-2); }
.disclosure {
  display: flex; align-items: center; gap: var(--space-2); min-height: 40px; margin-top: var(--space-2); padding: 0 var(--space-1);
  background: none; border: 0; cursor: pointer; font: 600 0.85rem var(--font-sans); color: var(--app-text-strong);
}
.disclosure i { font-size: 0.7rem; }
</style>
