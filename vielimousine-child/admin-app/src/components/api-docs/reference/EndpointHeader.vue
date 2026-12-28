<script setup lang="ts">
import { computed } from 'vue';
import SelectButton from 'primevue/selectbutton';
import StatusTag from '@/components/StatusTag.vue';
import ApiPath from '../ApiPath.vue';
import ApiMessage from '../ApiMessage.vue';
import CopyButton from '../CopyButton.vue';
import MethodBadge from '../MethodBadge.vue';
import RichText from '../RichText.vue';
import { AUTH_TAGS } from '@/services/api-docs/display';
import type { ApiOperation } from '@/services/api-docs/parseOpenApi';

const props = defineProps<{ op: ApiOperation; baseUrl: string; view: 'docs' | 'try' }>();
const emit = defineEmits<{ 'update:view': [view: 'docs' | 'try'] }>();

const VIEWS = [{ label: 'Tài liệu', value: 'docs' }, { label: 'Dùng thử', value: 'try' }];
const paragraphs = computed(() => props.op.description.split(/\n{2,}/).map((p) => p.trim()).filter(Boolean));
</script>

<template>
  <header class="endpoint-header">
    <h2 id="endpoint-title" tabindex="-1">{{ op.summary }}</h2>
    <div class="path-line">
      <MethodBadge :method="op.method" />
      <ApiPath :path="op.path" class="path" />
      <CopyButton :text="baseUrl + op.path" label="Sao chép đường dẫn" />
    </div>
    <div class="chips">
      <StatusTag :value="op.auth" size="sm" v-bind="AUTH_TAGS[op.auth]" />
      <StatusTag v-if="op.scope" :value="op.scope" size="sm" :label="`Phạm vi: ${op.scope}`" severity="secondary" />
      <StatusTag v-else-if="op.auth === 'user'" value="none" size="sm" label="Không dùng được với khóa API" severity="secondary" />
      <StatusTag v-if="op.danger" value="danger" size="sm" label="Thao tác nguy hiểm" severity="danger" />
      <StatusTag v-if="op.deprecated" value="deprecated" size="sm" label="Ngừng khuyến nghị" severity="warning" />
    </div>
    <p v-if="op.capabilities.length" class="meta">Quyền tài khoản: <code>{{ op.capabilities.join(' hoặc ') }}</code></p>
    <template v-for="(text, i) in paragraphs" :key="i">
      <ApiMessage v-if="op.danger && text.startsWith('**Lưu ý')" severity="warn" :closable="false"><RichText :text="text" /></ApiMessage>
      <p v-else class="desc"><RichText :text="text" /></p>
    </template>
    <SelectButton
      :model-value="view" :options="VIEWS" option-label="label" option-value="value" :allow-empty="false"
      aria-label="Chế độ xem" class="views" @update:model-value="(v) => emit('update:view', v)"
    />
  </header>
</template>

<style scoped>
.endpoint-header { display: flex; flex-direction: column; gap: var(--space-2); }
h2 { margin: 0; font-size: 1.15rem; font-weight: 600; line-height: 1.35; color: var(--app-text-strong); }
.path-line { display: flex; align-items: center; gap: var(--space-2); }
.path { color: var(--app-text-strong); }
.chips { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.chips :deep(.status-tag) { white-space: normal; line-height: 1.3; overflow-wrap: anywhere; }
.meta { margin: 0; font-size: 0.8rem; color: var(--p-text-muted-color); overflow-wrap: anywhere; }
.meta code { font-family: var(--font-mono); }
.desc { margin: 0; font-size: 0.9rem; max-width: 75ch; white-space: pre-line; overflow-wrap: anywhere; }
.views { margin-top: var(--space-2); align-self: flex-start; }
</style>
