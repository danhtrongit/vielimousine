<script setup lang="ts">
import Button from 'primevue/button';
import { useClipboard } from '@/composables/useClipboard';
import { useNotify } from '@/composables/useNotify';

const props = withDefaults(defineProps<{ text: string; label?: string }>(), { label: 'Sao chép' });
const { copied, copy } = useClipboard();
const notify = useNotify();

async function onCopy() {
  if (!(await copy(props.text))) notify.error('Không sao chép được');
}
</script>

<template>
  <span class="copy">
    <Button
      v-tooltip.top="label"
      :icon="copied ? 'pi pi-check' : 'pi pi-copy'"
      text rounded size="small" severity="secondary"
      :aria-label="label"
      @click="onCopy"
    />
    <span class="sr-only" aria-live="polite">{{ copied ? 'Đã sao chép' : '' }}</span>
  </span>
</template>

<style scoped>
.copy { display: inline-flex; position: relative; }
.copy :deep(.p-button) { width: 32px; height: 32px; }
@media (max-width: 768px) {
  .copy :deep(.p-button) { width: 40px; height: 40px; }
}
</style>
