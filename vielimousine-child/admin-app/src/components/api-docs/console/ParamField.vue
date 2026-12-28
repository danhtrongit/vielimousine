<script setup lang="ts">
import { computed } from 'vue';
import InputText from 'primevue/inputtext';
import Select from 'primevue/select';
import { enumValues, primaryType, typeLabel } from '@/services/api-docs/schema';
import { exampleInput } from '@/services/api-docs/request';
import type { ApiParam } from '@/services/api-docs/parseOpenApi';
import type { OpenApiDocument } from '@/types/openapi';

const props = defineProps<{ param: ApiParam; doc: OpenApiDocument; error?: string }>();
const value = defineModel<string>({ required: true });

const id = computed(() => `param-${props.param.in}-${props.param.name}`);
const type = computed(() => primaryType(props.param.schema));
const options = computed(() => {
  const values = type.value === 'boolean' ? ['true', 'false'] : type.value === 'array' ? [] : enumValues(props.doc, props.param.schema);
  if (!values.length) return null;
  const list = values.map((v) => ({ label: v, value: v }));
  return props.param.required ? list : [{ label: 'Không gửi', value: '' }, ...list];
});
const inputmode = computed(() => (type.value === 'integer' ? 'numeric' : type.value === 'number' ? 'decimal' : 'text'));
const placeholder = computed(() => {
  const example = exampleInput(props.param);
  if (example) return example;
  if (props.param.schema.format === 'date') return 'YYYY-MM-DD';
  return type.value === 'array' ? 'Cách nhau bằng dấu phẩy' : '';
});
</script>

<template>
  <div class="field" :data-field="`${param.in}:${param.name}`">
    <label :for="id" :id="`${id}-label`">
      <code>{{ param.name }}</code>
      <span class="type">{{ typeLabel(doc, param.schema) }}</span>
      <span v-if="param.required" class="required">Bắt buộc</span>
    </label>
    <Select
      v-if="options" v-model="value" :label-id="id" :options="options" option-label="label" option-value="value"
      fluid :invalid="!!error" :aria-labelledby="`${id}-label`" :placeholder="param.required ? 'Chọn giá trị' : 'Không gửi'"
    />
    <InputText
      v-else :id="id" v-model="value" fluid :placeholder="placeholder" :inputmode="inputmode" :invalid="!!error"
      autocomplete="off" spellcheck="false" :aria-invalid="!!error" :aria-describedby="`${id}-help`"
    />
    <p :id="`${id}-help`" class="help">
      <span v-if="error" class="error">{{ error }}</span>{{ param.description }}
    </p>
  </div>
</template>

<style scoped>
.field { display: flex; flex-direction: column; gap: var(--space-1); }
label { display: flex; flex-wrap: wrap; align-items: baseline; gap: 0 var(--space-2); }
code { font: 600 0.8125rem/1.6 var(--font-mono); color: var(--app-text-strong); overflow-wrap: anywhere; }
.type, .help { font-size: 0.8rem; color: var(--p-text-muted-color); }
.required { font-size: 0.8rem; font-weight: 500; }
.required, .error { color: var(--app-on-tint-danger); }
.help { margin: 0; overflow-wrap: anywhere; }
.help .error { display: block; }
.field :deep(.p-inputtext.p-invalid:enabled:focus), .field .p-inputtext.p-invalid:enabled:focus { border-color: var(--p-inputtext-invalid-border-color); }
.help:empty { display: none; }
</style>
