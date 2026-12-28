<script setup lang="ts">
import { computed } from 'vue';
import CopyButton from './CopyButton.vue';
import { tokenizeJson } from '@/services/api-docs/display';

const HIGHLIGHT_LIMIT = 60_000;

const props = defineProps<{
  code: string;
  label?: string;
  json?: boolean;
  maxHeight?: string;
  copyText?: string;
}>();

const tokens = computed(() => (props.json && props.code.length <= HIGHLIGHT_LIMIT ? tokenizeJson(props.code) : null));
</script>

<template>
  <div class="code-block">
    <div class="strip">
      <span class="strip-label">{{ label }}</span>
      <span class="strip-actions"><slot name="actions" /><CopyButton :text="copyText ?? code" /></span>
    </div>
    <pre
      class="code" tabindex="0" role="region" :aria-label="label || 'Đoạn mã'"
      :style="maxHeight ? { maxHeight } : undefined"
    ><code><template v-if="tokens"><span v-for="(t, i) in tokens" :key="i" :class="`t-${t.kind}`">{{ t.text }}</span></template><template v-else>{{ code }}</template></code></pre>
  </div>
</template>

<style scoped>
.code-block {
  background: var(--app-muted-bg);
  border: 1px solid var(--app-card-border);
  border-radius: var(--radius-md);
  min-width: 0;
}
.strip {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-2);
  padding: 2px var(--space-1) 2px var(--space-3);
  border-bottom: 1px solid var(--app-card-border);
}
.strip-label { font-size: 0.8rem; color: var(--p-text-muted-color); min-width: 0; overflow-wrap: anywhere; }
.strip-actions { display: flex; align-items: center; }
.code {
  margin: 0;
  padding: var(--space-3);
  overflow: auto;
  font: 0.8125rem/1.6 var(--font-mono);
  color: var(--app-text);
  tab-size: 2;
}
.code code { font: inherit; }
.t-key { color: var(--app-on-tint-info); }
.t-string { color: var(--app-on-tint-success); }
.t-literal { color: var(--app-on-tint-warning); }
</style>
