<script setup lang="ts">
/** `row`: giữ các nút trên một hàng ở màn hình hẹp, cho dialog cần nhiều chỗ cuộn. */
defineProps<{ row?: boolean }>();
</script>

<template>
  <div class="dialog-actions" :class="{ row }"><slot /></div>
</template>

<style scoped>
.dialog-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: var(--space-2); }
@media (max-width: 480px) {
  /* Nút chính nằm trên cùng khi xếp dọc. */
  .dialog-actions:not(.row) { flex-direction: column-reverse; flex-wrap: nowrap; }
  .dialog-actions :deep(.p-button) { min-height: 40px; }
  .dialog-actions:not(.row) :deep(.p-button) { width: 100%; }
  .row :deep(.p-button) { flex: 1; }
}
</style>
