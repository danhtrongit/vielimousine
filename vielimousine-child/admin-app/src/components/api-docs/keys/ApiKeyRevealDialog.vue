<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import Button from 'primevue/button';
import Checkbox from 'primevue/checkbox';
import Dialog from 'primevue/dialog';
import Message from '../ApiMessage.vue';
import DialogActions from '../DialogActions.vue';
import { useClipboard } from '@/composables/useClipboard';
import type { CreatedApiKey } from '@/types/apiKey';

/** Component cha đặt lại null khi đóng, nên bản rõ của khóa không còn ở đâu trong trang. */
const props = defineProps<{ created: CreatedApiKey | null }>();
const emit = defineEmits<{ close: []; tryKey: [key: string] }>();

const saved = ref(false);
const blocked = ref(false);
const field = ref<HTMLElement | null>(null);
const { copied, copy } = useClipboard();

watch(() => props.created, () => {
  saved.value = false;
  blocked.value = false;
});

function selectAll() {
  if (!field.value) return;
  const range = document.createRange();
  range.selectNodeContents(field.value);
  const selection = window.getSelection();
  selection?.removeAllRanges();
  selection?.addRange(range);
}

async function onCopy() {
  if (!props.created) return;
  blocked.value = !(await copy(props.created.key));
  if (blocked.value) {
    field.value?.focus();
    selectAll();
  }
}

function onTry() {
  if (props.created && saved.value) emit('tryKey', props.created.key);
}

function onBeforeUnload(e: BeforeUnloadEvent) {
  if (props.created) e.preventDefault();
}
onMounted(() => window.addEventListener('beforeunload', onBeforeUnload));
onBeforeUnmount(() => window.removeEventListener('beforeunload', onBeforeUnload));
</script>

<template>
  <Dialog
    :visible="created !== null" modal :draggable="false" header="Đã tạo khóa API"
    :closable="false" :close-on-escape="false" :dismissable-mask="false"
    :style="{ width: 'min(560px, calc(100vw - 32px))' }"
  >
    <div v-if="created" class="reveal">
      <Message severity="warn" :closable="false">
        Đây là lần duy nhất khóa được hiển thị. Hãy sao chép và lưu ở nơi an toàn trước khi đóng.
      </Message>
      <div>
        <span id="reveal-label" class="label">Khóa của {{ created.name }}</span>
        <div
          ref="field" class="key" role="textbox" aria-readonly="true" aria-multiline="true" tabindex="0"
          aria-labelledby="reveal-label" @focus="selectAll"
        >{{ created.key }}</div>
      </div>
      <Button
        :label="copied ? 'Đã sao chép' : 'Sao chép khóa'" :icon="copied ? 'pi pi-check' : 'pi pi-copy'"
        class="copy-key" autofocus @click="onCopy"
      />
      <p class="sr-only" aria-live="polite">{{ copied ? 'Đã sao chép' : '' }}</p>
      <Message v-if="blocked" severity="info" :closable="false" size="small">
        Không sao chép tự động được. Khóa đã được bôi đen, hãy nhấn Ctrl+C hoặc ⌘C.
      </Message>
      <label class="saved" for="key-saved">
        <Checkbox v-model="saved" binary input-id="key-saved" /> Tôi đã lưu khóa này
      </label>
      <DialogActions>
        <Button label="Dùng thử khóa này" outlined :disabled="!saved" @click="onTry" />
        <Button label="Xong" :disabled="!saved" @click="emit('close')" />
      </DialogActions>
    </div>
  </Dialog>
</template>

<style scoped>
.reveal { padding-top: 2px; display: flex; flex-direction: column; gap: var(--space-4); }
.label { display: block; margin-bottom: var(--space-1); font-size: 0.875rem; font-weight: 500; overflow-wrap: anywhere; }
.key {
  padding: var(--space-3); font: 0.8125rem/1.6 var(--font-mono); overflow-wrap: anywhere; color: var(--app-text-strong);
  background: var(--app-muted-bg); border: 1px solid var(--app-card-border); border-radius: var(--radius-md);
}
.copy-key { align-self: flex-start; }
.saved { display: flex; align-items: center; gap: var(--space-2); min-height: 40px; font-size: 0.9rem; cursor: pointer; }
</style>
