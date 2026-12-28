<script setup lang="ts">
import { ref } from 'vue';
import Popover from 'primevue/popover';
import StatusTag from '@/components/StatusTag.vue';

withDefaults(defineProps<{ scopes: string[]; keyName: string; limit?: number }>(), { limit: 3 });
const popover = ref<InstanceType<typeof Popover> | null>(null);
</script>

<template>
  <div class="scopes">
    <StatusTag v-for="s in scopes.slice(0, limit)" :key="s" :value="s" :label="s" size="sm" severity="secondary" class="chip" />
    <template v-if="scopes.length > limit">
      <button type="button" class="more" :aria-label="`Xem tất cả ${scopes.length} phạm vi của ${keyName}`" @click="popover?.toggle($event)">
        +{{ scopes.length - limit }}
      </button>
      <Popover ref="popover">
        <ul class="all"><li v-for="s in scopes" :key="s">{{ s }}</li></ul>
      </Popover>
    </template>
  </div>
</template>

<style scoped>
.scopes { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-1); }
.chip { font-family: var(--font-mono); }
.more {
  min-width: 32px; min-height: 28px; padding: 0 var(--space-2); font: 500 0.75rem var(--font-sans); cursor: pointer;
  color: var(--app-text); background: transparent; border: 1px solid var(--app-card-border); border-radius: var(--radius-sm);
}
.more:hover { background: var(--app-hover-bg); }
.all { list-style: none; margin: 0; padding: 0; font: 0.8125rem/1.8 var(--font-mono); max-height: 50vh; overflow-y: auto; }
</style>
