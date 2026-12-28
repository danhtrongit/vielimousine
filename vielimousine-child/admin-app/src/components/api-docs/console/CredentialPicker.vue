<script setup lang="ts">
import { computed, ref } from 'vue';
import Button from 'primevue/button';
import Password from 'primevue/password';
import RadioButton from 'primevue/radiobutton';
import TokenPanel from './TokenPanel.vue';
import { isHeaderSafe, useApiDocsSession, type CredentialMode } from '@/composables/useApiDocsSession';
import { useAuthStore } from '@/stores/auth.store';

/** false khi endpoint không có phạm vi nào cho khóa API. */
defineProps<{ keyAllowed: boolean }>();
const emit = defineEmits<{ createKey: [] }>();
const { credential, apiKeyLabel } = useApiDocsSession();
const auth = useAuthStore();

const MODES: Array<{ value: CredentialMode; label: string }> = [
  { value: 'session', label: 'Phiên hiện tại' },
  { value: 'apiKey', label: 'Khóa API' },
  { value: 'token', label: 'Access token' },
];
const keyInput = ref('');
const keyError = ref('');
const hasKey = computed(() => credential.apiKey !== '');

function useKey() {
  const value = keyInput.value.trim();
  if (!value) return;
  if (!isHeaderSafe(value)) {
    keyError.value = 'Khóa không được chứa khoảng trắng hoặc ký tự có dấu.';
    return;
  }
  keyError.value = '';
  credential.apiKey = value;
  keyInput.value = '';
}
</script>

<template>
  <section class="credential" aria-labelledby="cred-title">
    <h3 id="cred-title">Xác thực</h3>
    <div class="modes" role="radiogroup" aria-labelledby="cred-title">
      <label v-for="m in MODES" :key="m.value" class="mode" :class="{ on: credential.mode === m.value }">
        <RadioButton v-model="credential.mode" :value="m.value" name="credential-mode" :input-id="`cred-${m.value}`" />
        {{ m.label }}
      </label>
    </div>

    <p v-if="credential.mode === 'session'" class="note">Gửi với quyền của {{ auth.user?.display_name }}.</p>

    <p v-else-if="credential.mode === 'apiKey' && !keyAllowed" class="refused">
      Endpoint này không nhận khóa API. Hãy chọn Phiên hiện tại hoặc Access token.
    </p>

    <template v-else-if="credential.mode === 'apiKey'">
      <div v-if="hasKey" class="held">
        <span>Đang dùng khóa <code>{{ apiKeyLabel }}</code></span>
        <Button label="Xóa" text size="small" severity="secondary" aria-label="Xóa khóa khỏi trang" @click="credential.apiKey = ''" />
      </div>
      <form v-else class="key-form" autocomplete="off" @submit.prevent="useKey" @keydown.enter.stop>
        <label for="cred-key">Khóa API</label>
        <div class="key-line">
          <Password
            v-model="keyInput" input-id="cred-key" prompt-label="Nhập khóa API" toggle-mask :feedback="false" fluid placeholder="vie_…"
            :invalid="!!keyError"
            :input-props="{ autocomplete: 'off', spellcheck: false, 'aria-describedby': 'cred-key-help' }"
          />
          <Button type="submit" label="Dùng khóa" outlined :disabled="!keyInput.trim()" />
        </div>
        <p id="cred-key-help" class="note">
          <span v-if="keyError" class="error">{{ keyError }}</span>
          Chỉ giữ trong bộ nhớ của trang này, tự xóa khi bạn rời trang.
        </p>
        <Button type="button" label="Tạo khóa mới" link size="small" class="link" @click="emit('createKey')" />
      </form>
    </template>

    <TokenPanel v-else />
  </section>
</template>

<style scoped>
.credential { border: 1px solid var(--app-card-border); border-radius: var(--radius-md); padding: var(--space-3); }
h3 { margin: 0 0 var(--space-2); font-size: 0.85rem; font-weight: 600; color: var(--app-text-strong); }
.modes { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-bottom: var(--space-3); }
.mode {
  display: flex; align-items: center; gap: var(--space-2); min-height: 40px; padding: 0 var(--space-3);
  border: 1px solid var(--app-card-border); border-radius: var(--radius-md); font-size: 0.875rem; cursor: pointer;
}
.mode.on { background: var(--app-sidebar-active-bg); color: var(--app-sidebar-active-color); font-weight: 500; }
.note { margin: 0; font-size: 0.8rem; color: var(--p-text-muted-color); }
.refused { margin: 0; font-size: 0.875rem; color: var(--app-on-tint-warning); }
.error { display: block; color: var(--app-on-tint-danger); }
.held { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: var(--space-2); font-size: 0.875rem; }
code { font-family: var(--font-mono); overflow-wrap: anywhere; }
.key-form { display: flex; flex-direction: column; gap: var(--space-2); align-items: stretch; }
.key-form > label { font-size: 0.85rem; font-weight: 500; }
.key-line { display: flex; gap: var(--space-2); }
.key-line > :first-child { flex: 1; min-width: 0; }
.key-line :deep(.p-button) { flex-shrink: 0; }
.link { align-self: flex-start; padding-left: 0; color: var(--app-sidebar-active-color); }
@container endpoint (max-width: 480px) {
  .modes { flex-direction: column; }
  .key-line { flex-direction: column; }
}
</style>
