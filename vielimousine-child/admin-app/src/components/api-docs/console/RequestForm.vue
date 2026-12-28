<script setup lang="ts">
import { computed, ref } from 'vue';
import Button from 'primevue/button';
import InputText from 'primevue/inputtext';
import Select from 'primevue/select';
import Textarea from 'primevue/textarea';
import ParamField from './ParamField.vue';
import { formatBytes } from '@/services/api-docs/display';
import { isJsonType, isMultipart, jsonError, type FormField, type RequestDraft } from '@/services/api-docs/request';
import type { ApiOperation, ApiParam, ApiReference } from '@/services/api-docs/parseOpenApi';

const props = defineProps<{
  reference: ApiReference;
  op: ApiOperation;
  draft: RequestDraft;
  errors: Record<string, string>;
}>();
const emit = defineEmits<{ reset: [contentType: string | null] }>();

const GROUPS = [
  { in: 'path', title: 'Tham số đường dẫn' },
  { in: 'query', title: 'Tham số truy vấn' },
  { in: 'header', title: 'Header' },
] as const;
const groups = computed(() => GROUPS
  .map((g) => ({
    ...g,
    params: props.op.params.filter((p) => p.in === g.in),
    values: g.in === 'path' ? props.draft.path : g.in === 'query' ? props.draft.query : props.draft.headers,
  }))
  .filter((g) => g.params.length));
/** Danh sách dài đẩy nút gửi ra rất xa, nên chỉ hiện trước các tham số bắt buộc và vài tham số đầu. */
const OPTIONAL_SHOWN = 6;
const showAll = ref(false);
function visibleParams(group: { params: ApiParam[]; values: Record<string, string> }): ApiParam[] {
  if (showAll.value) return group.params;
  const optional = group.params.filter((p) => !p.required).slice(0, OPTIONAL_SHOWN);
  return group.params.filter((p) => p.required || optional.includes(p) || group.values[p.name]);
}
const contentTypes = computed(() => props.op.body?.media.map((m) => m.contentType) ?? []);
const isJson = computed(() => isJsonType(props.draft.contentType));
const liveJsonError = computed(() => (isJson.value && props.draft.bodyText.trim() ? jsonError(props.draft.bodyText) : null));
const bodyError = computed(() => liveJsonError.value ?? props.errors.body);

function formatJson() {
  if (!liveJsonError.value && props.draft.bodyText.trim()) {
    props.draft.bodyText = JSON.stringify(JSON.parse(props.draft.bodyText), null, 2);
  }
}
function onFiles(field: FormField, e: Event) {
  field.files = [...((e.target as HTMLInputElement).files ?? [])];
}
</script>

<template>
  <div class="request-form">
    <fieldset v-for="g in groups" :key="g.in">
      <legend>{{ g.title }}</legend>
      <ParamField
        v-for="p in visibleParams(g)" :key="p.name" v-model="g.values[p.name]"
        :param="p" :doc="reference.doc" :error="errors[`${p.in}:${p.name}`]"
      />
      <Button
        v-if="showAll ? g.params.length > OPTIONAL_SHOWN && g.in === 'query' : visibleParams(g).length < g.params.length"
        type="button" outlined severity="secondary" size="small" class="more" :aria-expanded="showAll"
        :label="showAll ? 'Thu gọn tham số' : `Hiện thêm ${g.params.length - visibleParams(g).length} tham số`"
        @click="showAll = !showAll"
      />
    </fieldset>

    <fieldset v-if="draft.contentType">
      <legend>Nội dung gửi lên</legend>
      <Select
        v-if="contentTypes.length > 1" :model-value="draft.contentType" :options="contentTypes" fluid
        aria-label="Kiểu nội dung" @update:model-value="(v) => emit('reset', v)"
      />

      <template v-if="isMultipart(draft.contentType)">
        <div v-for="f in draft.form" :key="f.name" class="field" :data-field="`form:${f.name}`">
          <label :for="`form-${f.name}`"><code>{{ f.name }}</code><span v-if="f.required" class="required">Bắt buộc</span></label>
          <template v-if="f.isFile">
            <input
              :id="`form-${f.name}`" type="file" class="sr-only file-input" :multiple="f.multiple" :aria-invalid="!!errors[`form:${f.name}`]"
              :aria-describedby="`form-${f.name}-help`" @change="onFiles(f, $event)"
            >
            <label :for="`form-${f.name}`" class="p-button p-component p-button-outlined p-button-sm file-button">
              <i class="pi pi-upload" aria-hidden="true" /> Chọn tệp
            </label>
            <p v-if="!f.files.length" class="help">Chưa chọn tệp</p>
            <p v-for="file in f.files" :key="file.name" class="help">{{ file.name }} ({{ formatBytes(file.size) }})</p>
          </template>
          <InputText
            v-else :id="`form-${f.name}`" v-model="f.value" fluid autocomplete="off" :invalid="!!errors[`form:${f.name}`]"
            :aria-invalid="!!errors[`form:${f.name}`]" :aria-describedby="`form-${f.name}-help`"
          />
          <p :id="`form-${f.name}-help`" class="error">{{ errors[`form:${f.name}`] }}</p>
        </div>
      </template>

      <div v-else class="field" data-field="body">
        <div class="body-head">
          <label for="request-body">{{ isJson ? 'Nội dung JSON' : draft.contentType }}</label>
          <span>
            <Button v-if="isJson" type="button" label="Định dạng JSON" text size="small" severity="secondary" :disabled="!!liveJsonError" @click="formatJson" />
            <Button type="button" label="Khôi phục mẫu" text size="small" severity="secondary" @click="emit('reset', draft.contentType)" />
          </span>
        </div>
        <Textarea
          id="request-body" v-model="draft.bodyText" rows="10" fluid class="body" spellcheck="false" autocomplete="off"
          :invalid="!!bodyError" :aria-invalid="!!bodyError" aria-describedby="request-body-error"
        />
        <p id="request-body-error" class="error">{{ bodyError }}</p>
      </div>
    </fieldset>
  </div>
</template>

<style scoped>
.request-form { display: flex; flex-direction: column; gap: var(--space-5); }
fieldset { margin: 0; padding: 0; border: 0; min-width: 0; display: flex; flex-direction: column; gap: var(--space-3); }
legend { padding: 0; margin-bottom: var(--space-2); font-size: 0.85rem; font-weight: 600; color: var(--app-text-strong); }
.field { position: relative; display: flex; flex-direction: column; gap: var(--space-1); min-width: 0; }
.field label { display: flex; gap: var(--space-2); font-size: 0.85rem; font-weight: 500; }
.field code { font: 600 0.8125rem/1.6 var(--font-mono); overflow-wrap: anywhere; }
.required { font-size: 0.8rem; color: var(--app-on-tint-danger); }
.help, .error { margin: 0; font-size: 0.8rem; overflow-wrap: anywhere; }
.help { color: var(--p-text-muted-color); }
.error { color: var(--app-on-tint-danger); }
.error:empty { display: none; }
.more { align-self: flex-start; }
.field .file-button { align-self: flex-start; align-items: center; cursor: pointer; }
.file-input:focus-visible + .file-button { outline: 2px solid var(--p-primary-500); outline-offset: 2px; }
.body-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-1); }
.body { font: 0.8125rem/1.6 var(--font-mono); resize: vertical; }
</style>
