<script setup lang="ts">
import { computed } from 'vue';
import Button from 'primevue/button';
import Checkbox from 'primevue/checkbox';
import StatusTag from '@/components/StatusTag.vue';
import { groupScopes } from '@/services/api-docs/apiKeyDisplay';
import type { ApiKeyScope } from '@/types/apiKey';

const props = defineProps<{ scopes: ApiKeyScope[]; error?: string }>();
const selected = defineModel<string[]>({ required: true });

const groups = computed(() => groupScopes(props.scopes));
const allRead = () => {
  const reads = props.scopes.filter((s) => s.access === 'read').map((s) => s.key);
  selected.value = [...new Set([...selected.value, ...reads])];
};
</script>

<template>
  <div class="scope-picker" role="group" aria-labelledby="scope-title" aria-describedby="scope-error">
    <div class="head">
      <span id="scope-title" class="title">Phạm vi quyền <span class="required-mark" aria-hidden="true">*</span></span>
      <span>
        <Button type="button" label="Chọn tất cả quyền đọc" text size="small" severity="secondary" @click="allRead" />
        <Button type="button" label="Bỏ chọn" text size="small" severity="secondary" :disabled="!selected.length" @click="selected = []" />
      </span>
    </div>
    <div class="list" :class="{ invalid: !!error }">
      <div v-for="g in groups" :key="g.resource" class="group">
        <label v-for="s in g.scopes" :key="s.key" class="scope" :for="`scope-${s.key}`">
          <Checkbox v-model="selected" :value="s.key" :input-id="`scope-${s.key}`" />
          <span class="text">
            <span class="name">
              {{ s.label }}
              <StatusTag v-if="s.sensitive" value="sensitive" size="sm" label="Nhạy cảm" severity="warning" />
            </span>
            <code>{{ s.key }}</code>
            <span class="desc">{{ s.description }}</span>
          </span>
        </label>
      </div>
    </div>
  </div>
</template>

<style scoped>
.scope-picker { container-type: inline-size; }
.head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-1); }
.title { font-size: 0.875rem; font-weight: 500; }
.list { border: 1px solid var(--app-card-border); border-radius: var(--radius-md); }
.list.invalid { border-color: var(--app-on-tint-danger); }
.group { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
.group + .group { border-top: 1px solid var(--app-card-border); }
.scope { display: flex; align-items: flex-start; gap: var(--space-2); padding: var(--space-3); min-height: 40px; cursor: pointer; }
.scope:hover { background: var(--app-hover-bg); }
.text { display: flex; flex-direction: column; min-width: 0; gap: 2px; }
.name { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-1) var(--space-2); font-size: 0.875rem; font-weight: 500; }
code { font: 0.75rem/1.5 var(--font-mono); color: var(--p-text-muted-color); overflow-wrap: anywhere; }
.desc { font-size: 0.8rem; color: var(--p-text-muted-color); }
@container (max-width: 460px) { .group { grid-template-columns: minmax(0, 1fr); } }
</style>
