<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import Button from 'primevue/button';
import Dialog from 'primevue/dialog';
import InputText from 'primevue/inputtext';
import Message from '../ApiMessage.vue';
import { CLOSE_BUTTON } from '@/services/api-docs/display';
import DialogActions from '../DialogActions.vue';
import ApiPath from '../ApiPath.vue';
import MethodBadge from '../MethodBadge.vue';
import { dangerPhrase } from '@/services/api-docs/request';
import type { ApiOperation } from '@/services/api-docs/parseOpenApi';

const props = defineProps<{ op: ApiOperation; path: string; credentialLabel: string }>();
const visible = defineModel<boolean>('visible', { required: true });
const emit = defineEmits<{ confirm: [] }>();

const typed = ref('');
const phrase = computed(() => dangerPhrase(props.op));
const allowed = computed(() => !props.op.danger || typed.value === phrase.value);
watch(visible, () => { typed.value = ''; });

function confirm() {
  if (!allowed.value) return;
  visible.value = false;
  emit('confirm');
}
</script>

<template>
  <Dialog
    v-model:visible="visible" modal :draggable="false" :close-button-props="CLOSE_BUTTON" class="api-dialog"
    :header="op.danger ? 'Xác nhận thao tác nguy hiểm' : `Gửi yêu cầu ${op.method}?`"
    :style="{ width: 'min(560px, calc(100vw - 32px))' }"
  >
    <!-- Enter và Ctrl+Enter trong dialog không được nổi lên phím tắt gửi của form. -->
    <form class="confirm" @submit.prevent="confirm" @keydown.enter.stop>
      <Message v-if="op.danger" severity="error" :closable="false">
        {{ op.summary }}. Hậu quả có thể không khôi phục được.
      </Message>
      <p class="target"><MethodBadge :method="op.method" /> <ApiPath :path="path" /></p>
      <p v-if="!op.danger">Yêu cầu này có thể thay đổi dữ liệu thật và không tự hoàn tác.</p>
      <p v-if="op.auth === 'user'">Gửi bằng: <strong>{{ credentialLabel }}</strong></p>
      <div v-if="op.danger" class="field">
        <label for="danger-phrase">Nhập <code>{{ phrase }}</code> để xác nhận</label>
        <InputText id="danger-phrase" v-model="typed" fluid autocomplete="off" spellcheck="false" autocapitalize="off" />
      </div>
      <DialogActions>
        <Button type="button" label="Hủy" outlined severity="secondary" autofocus @click="visible = false" />
        <Button
          type="submit" :label="op.danger ? 'Tôi hiểu, gửi yêu cầu' : 'Gửi yêu cầu'"
          :severity="op.danger ? 'danger' : undefined" :disabled="!allowed"
        />
      </DialogActions>
    </form>
  </Dialog>
</template>

<style scoped>
.confirm { padding-top: 2px; display: flex; flex-direction: column; gap: var(--space-3); font-size: 0.9rem; }
.confirm p { margin: 0; }
.target { display: flex; align-items: flex-start; gap: var(--space-2); }
.field { display: flex; flex-direction: column; gap: var(--space-2); }
code { font-family: var(--font-mono); font-weight: 600; }
</style>
