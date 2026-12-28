<script setup lang="ts">
import { computed } from 'vue';

/** Chỉ hỗ trợ **in đậm**, dựng bằng text node nên nội dung từ tài liệu không thể chèn HTML. */
const props = defineProps<{ text: string }>();
const parts = computed(() => props.text.split(/\*\*(.+?)\*\*/g));
</script>

<template>
  <span><template v-for="(part, i) in parts" :key="i"><strong v-if="i % 2">{{ part }}</strong><template v-else>{{ part }}</template></template></span>
</template>
