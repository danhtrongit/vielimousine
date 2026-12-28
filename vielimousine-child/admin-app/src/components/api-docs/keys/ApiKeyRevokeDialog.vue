<script setup lang="ts">
import { ref, watch } from 'vue';
import type { AxiosError } from 'axios';
import Button from 'primevue/button';
import Dialog from 'primevue/dialog';
import Message from '../ApiMessage.vue';
import { CLOSE_BUTTON } from '@/services/api-docs/display';
import DialogActions from '../DialogActions.vue';
import { apiKeysApi } from '@/api/apiKeys.api';
import { formatDateTime } from '@/composables/useFormat';
import type { ApiKey } from '@/types/apiKey';
import type { ApiError } from '@/types/envelope';

const props = defineProps<{ target: ApiKey | null }>();
const emit = defineEmits<{ close: []; revoked: [key: ApiKey] }>();

const busy = ref(false);
const error = ref('');
watch(() => props.target, () => { error.value = ''; });

function close() {
  if (!busy.value) emit('close');
}

async function revoke() {
  if (!props.target || busy.value) return;
  busy.value = true;
  error.value = '';
  try {
    const { data } = await apiKeysApi.revoke(props.target.id);
    emit('revoked', data);
  } catch (e) {
    const err = e as AxiosError<{ errors?: ApiError[] }>;
    error.value = err.response?.data?.errors?.[0]?.message ?? 'Không thu hồi được khóa. Hãy thử lại.';
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <Dialog
    :visible="target !== null" modal :draggable="false" :close-button-props="CLOSE_BUTTON" :header="`Thu hồi khóa “${target?.name ?? ''}”?`"
    :style="{ width: 'min(560px, calc(100vw - 32px))' }" @update:visible="close"
  >
    <div v-if="target" class="revoke">
      <p>Hệ thống đang dùng khóa <code>{{ target.prefix }}…</code> sẽ mất quyền truy cập ngay. Không thể khôi phục khóa đã thu hồi.</p>
      <p>Dùng gần nhất: {{ target.last_used_at ? formatDateTime(target.last_used_at) : 'Chưa dùng' }}</p>
      <Message v-if="error" severity="error" :closable="false" size="small">{{ error }}</Message>
      <DialogActions>
        <Button label="Hủy" outlined severity="secondary" autofocus :disabled="busy" @click="close" />
        <Button label="Thu hồi khóa" severity="danger" :loading="busy" @click="revoke" />
      </DialogActions>
    </div>
  </Dialog>
</template>

<style scoped>
.revoke { padding-top: 2px; display: flex; flex-direction: column; gap: var(--space-3); font-size: 0.9rem; }
p { margin: 0; overflow-wrap: anywhere; }
code { font-family: var(--font-mono); }
</style>
