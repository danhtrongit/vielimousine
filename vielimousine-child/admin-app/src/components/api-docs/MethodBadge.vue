<script setup lang="ts">
defineProps<{ method: string }>();
</script>

<template>
  <span class="method" :class="`m-${method.toLowerCase()}`">{{ method }}</span>
</template>

<style scoped>
.method {
  display: inline-block;
  min-width: 56px;
  padding: 3px 6px;
  text-align: center;
  font: 700 0.72rem/1.2 var(--font-mono);
  border: 1px solid var(--app-tint-neutral-border);
  border-radius: var(--radius-xs);
  background: var(--app-tint-neutral);
  color: var(--app-on-tint-neutral);
  flex-shrink: 0;
}
.m-get { background: var(--app-tint-info); color: var(--app-on-tint-info); border-color: var(--app-tint-info-border); }
.m-post { background: var(--app-tint-success); color: var(--app-on-tint-success); border-color: var(--app-tint-success-border); }
.m-put, .m-patch { background: var(--app-tint-warning); color: var(--app-on-tint-warning); border-color: var(--app-tint-warning-border); }
.m-delete { background: var(--app-tint-danger); color: var(--app-on-tint-danger); border-color: var(--app-tint-danger-border); }
</style>
