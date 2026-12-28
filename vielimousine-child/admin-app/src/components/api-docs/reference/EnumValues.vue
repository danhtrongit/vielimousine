<script setup lang="ts">
import { computed, ref } from 'vue';

const LIMIT = 8;
const props = defineProps<{ values: string[] }>();
const all = ref(false);
const shown = computed(() => (all.value ? props.values : props.values.slice(0, LIMIT)));
</script>

<template>
  <span class="enum">Giá trị:
    <template v-for="(v, i) in shown" :key="v"><code>{{ v }}</code>{{ i < shown.length - 1 ? ', ' : '' }}</template>
    <button v-if="values.length > LIMIT && !all" type="button" @click="all = true">Xem thêm {{ values.length - LIMIT }} giá trị</button>
  </span>
</template>

<style scoped>
code { font-family: var(--font-mono); overflow-wrap: anywhere; }
button { background: none; border: 0; padding: 0 var(--space-1); min-height: 24px; font: inherit; cursor: pointer; text-decoration: underline; color: var(--app-sidebar-active-color); }
</style>
