<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{ path: string }>();
/** Cho phép xuống dòng sau mỗi dấu gạch chéo. */
const parts = computed(() => props.path.split(/(?<=\/)/));
</script>

<template>
  <code class="api-path"><template v-for="(part, i) in parts" :key="i">{{ part }}<wbr></template></code>
</template>

<style scoped>
.api-path { font: 0.8125rem/1.6 var(--font-mono); overflow-wrap: anywhere; min-width: 0; }
</style>
