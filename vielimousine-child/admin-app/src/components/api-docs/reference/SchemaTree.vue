<script setup lang="ts">
import { computed, reactive } from 'vue';
import EnumValues from './EnumValues.vue';
import { expandSchema, type SchemaNode } from '@/services/api-docs/schema';
import type { OpenApiDocument, OpenApiSchema } from '@/types/openapi';

const OPEN_LEVELS = 2;
const MAX_INDENT = 4;

const props = withDefaults(defineProps<{
  doc: OpenApiDocument;
  schema: OpenApiSchema | undefined;
  trail?: string[];
  level?: number;
}>(), { trail: () => [], level: 1 });

const expansion = computed(() => expandSchema(props.doc, props.schema, props.trail));
/** Chỉ ghi những nút người dùng đã bấm; còn lại theo mặc định của tầng. */
const toggled = reactive(new Map<string, boolean>());
const isOpen = (n: SchemaNode) => toggled.get(n.name) ?? props.level < OPEN_LEVELS;
</script>

<template>
  <div v-if="expansion.nodes.length" class="tree" :class="{ nested: level > 1, flat: level > MAX_INDENT }">
    <p v-if="expansion.kind === 'variants'" class="variants">Một trong các dạng sau</p>
    <ul>
      <li v-for="n in expansion.nodes" :key="n.name">
        <div class="head">
          <button
            v-if="n.expandable" type="button" class="toggle" :aria-expanded="isOpen(n)"
            :aria-label="`Trường con của ${n.name}`" @click="toggled.set(n.name, !isOpen(n))"
          ><i :class="isOpen(n) ? 'pi pi-chevron-down' : 'pi pi-chevron-right'" aria-hidden="true" /></button>
          <code class="name">{{ n.name }}</code>
          <span class="type">{{ n.type }}<template v-if="n.nullable">, có thể null</template></span>
          <span v-if="n.required" class="required">Bắt buộc</span>
        </div>
        <p v-if="n.description">{{ n.description }}</p>
        <p v-if="n.enumValues.length" class="facts"><EnumValues :values="n.enumValues" /></p>
        <p v-if="n.constraints.length" class="facts">{{ n.constraints.join(' · ') }}</p>
        <SchemaTree v-if="n.expandable && isOpen(n)" :doc="doc" :schema="n.schema" :trail="n.trail" :level="level + 1" />
      </li>
    </ul>
  </div>
</template>

<style scoped>
.nested { margin-top: var(--space-2); padding-left: var(--space-4); border-left: 1px solid var(--app-card-border); }
.nested.flat { padding-left: 0; border-left: 0; }
ul { list-style: none; margin: 0; padding: 0; }
li { padding: var(--space-2) 0; }
.tree:not(.nested) > ul > li { border-bottom: 1px solid var(--app-divider); }
.head { display: flex; flex-wrap: wrap; align-items: baseline; gap: var(--space-1) var(--space-2); }
.toggle {
  width: 28px; height: 28px; margin: -6px -4px -6px -8px; align-self: center;
  background: none; border: 0; border-radius: var(--radius-sm); cursor: pointer; color: var(--p-text-muted-color);
}
.toggle:hover { background: var(--app-hover-bg); }
.toggle i { font-size: 0.7rem; }
.name { font: 600 0.8125rem/1.6 var(--font-mono); color: var(--app-text-strong); overflow-wrap: anywhere; }
.type { font-size: 0.8rem; color: var(--p-text-muted-color); overflow-wrap: anywhere; }
.required { font-size: 0.8rem; font-weight: 500; color: var(--app-on-tint-danger); }
p { margin: var(--space-1) 0 0; font-size: 0.9rem; overflow-wrap: anywhere; white-space: pre-line; }
.facts, .variants { font-size: 0.8rem; color: var(--p-text-muted-color); }
@container endpoint (max-width: 480px) {
  .nested { padding-left: var(--space-2); }
}
</style>
