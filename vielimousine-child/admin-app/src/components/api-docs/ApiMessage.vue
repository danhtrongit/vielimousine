<script setup lang="ts">
import Message from 'primevue/message';

/** Màu mặc định của Message không đủ tương phản AA; dùng bộ tint chung của app cho cả hai giao diện. */
defineOptions({ inheritAttrs: false });
</script>

<template>
  <Message v-bind="$attrs" :class="['api-message', $attrs.class]"><slot /></Message>
</template>

<style scoped>
.api-message {
  --p-message-warn-color: var(--app-on-tint-warning);
  --p-message-warn-background: var(--app-tint-warning);
  --p-message-warn-border-color: var(--app-tint-warning-border);
  --p-message-error-color: var(--app-on-tint-danger);
  --p-message-error-background: var(--app-tint-danger);
  --p-message-error-border-color: var(--app-tint-danger-border);
  --p-message-info-color: var(--app-on-tint-info);
  --p-message-info-background: var(--app-tint-info);
  --p-message-info-border-color: var(--app-tint-info-border);
}
</style>
