<script setup lang="ts">
import EnumValues from './EnumValues.vue';
import { constraints, enumValues, isNullable, typeLabel } from '@/services/api-docs/schema';
import { exampleInput } from '@/services/api-docs/request';
import type { ApiParam } from '@/services/api-docs/parseOpenApi';
import type { OpenApiDocument } from '@/types/openapi';

const props = defineProps<{ title: string; params: ApiParam[]; doc: OpenApiDocument }>();

function facts(p: ApiParam): string {
  const out = constraints(p.schema);
  const example = exampleInput(p);
  if (example) out.push(`Ví dụ: ${example}`);
  return out.join(' · ');
}
const enums = (p: ApiParam) => enumValues(props.doc, p.schema);
</script>

<template>
  <section v-if="params.length">
    <h3>{{ title }}</h3>
    <ul>
      <li v-for="p in params" :key="p.name">
        <div class="head">
          <code class="name">{{ p.name }}</code>
          <span class="type">{{ typeLabel(doc, p.schema) }}<template v-if="isNullable(p.schema)">, có thể null</template></span>
          <span v-if="p.required" class="required">Bắt buộc</span>
        </div>
        <p v-if="p.description">{{ p.description }}</p>
        <p v-if="enums(p).length" class="facts"><EnumValues :values="enums(p)" /></p>
        <p v-if="facts(p)" class="facts">{{ facts(p) }}</p>
      </li>
    </ul>
  </section>
</template>

<style scoped>
h3 { margin: 0 0 var(--space-1); font-size: 0.85rem; font-weight: 600; color: var(--app-text-strong); }
ul { list-style: none; margin: 0; padding: 0; }
li { padding: var(--space-3) 0; border-bottom: 1px solid var(--app-divider); }
.head { display: flex; flex-wrap: wrap; align-items: baseline; gap: var(--space-1) var(--space-2); }
.name { font: 600 0.8125rem/1.6 var(--font-mono); color: var(--app-text-strong); overflow-wrap: anywhere; }
.type { font-size: 0.8rem; color: var(--p-text-muted-color); }
.required { font-size: 0.8rem; font-weight: 500; color: var(--app-on-tint-danger); }
p { margin: var(--space-1) 0 0; font-size: 0.9rem; overflow-wrap: anywhere; white-space: pre-line; }
.facts { font-size: 0.8rem; color: var(--p-text-muted-color); }
</style>
