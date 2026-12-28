<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import Button from 'primevue/button';
import InputText from 'primevue/inputtext';
import Message from '../ApiMessage.vue';
import Password from 'primevue/password';
import StatusTag from '@/components/StatusTag.vue';
import CopyButton from '../CopyButton.vue';
import { isHeaderSafe, useApiDocsSession } from '@/composables/useApiDocsSession';
import type { ConsoleApiError } from '@/services/api-docs/consoleClient';

const { credential, issueTokens, refreshTokens, revokeTokens } = useApiDocsSession();

const username = ref('');
const password = ref('');
const pasting = ref(false);
const pasted = ref('');
const busy = ref<'issue' | 'refresh' | 'revoke' | null>(null);
const error = ref('');
const shown = reactive({ access: false, refresh: false });

const now = ref(Date.now());
let timer: ReturnType<typeof setInterval>;
onMounted(() => { timer = setInterval(() => { now.value = Date.now(); }, 1000); });
onBeforeUnmount(() => {
  clearInterval(timer);
  password.value = '';
});

const tokens = computed(() => credential.tokens);
const secondsLeft = computed(() => (tokens.value?.expiresAt
  ? Math.max(0, Math.ceil((tokens.value.expiresAt - now.value) / 1000))
  : null));
const expired = computed(() => secondsLeft.value === 0);
const timeLeft = computed(() => {
  const s = secondsLeft.value ?? 0;
  return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
});
const rows = computed(() => [
  { key: 'access' as const, label: 'Access token', value: tokens.value?.access ?? '' },
  { key: 'refresh' as const, label: 'Refresh token', value: tokens.value?.refresh ?? '' },
].filter((r) => r.value));

function describe(e: unknown, action: string): string {
  const err = e as ConsoleApiError;
  if (err.status === 401 && action === 'issue') return 'Tên đăng nhập hoặc mật khẩu không đúng.';
  if (err.status === 429 && err.retryAfter) return `Thử lại sau ${err.retryAfter} giây.`;
  return err.message;
}

async function run(action: 'issue' | 'refresh' | 'revoke', job: () => Promise<void>) {
  if (busy.value) return;
  busy.value = action;
  error.value = '';
  try {
    await job();
    now.value = Date.now();
  } catch (e) {
    error.value = describe(e, action);
  } finally {
    busy.value = null;
  }
}

function issue() {
  if (!username.value.trim() || !password.value) {
    error.value = 'Nhập tên đăng nhập và mật khẩu.';
    return;
  }
  void run('issue', async () => {
    try {
      await issueTokens(username.value.trim(), password.value);
    } finally {
      password.value = '';
    }
  });
}

function usePasted() {
  const value = pasted.value.trim().replace(/^Bearer\s+/i, '');
  if (!isHeaderSafe(value)) {
    error.value = 'Token không hợp lệ.';
    return;
  }
  error.value = '';
  credential.tokens = { access: value, refresh: null, expiresAt: null };
  pasted.value = '';
  pasting.value = false;
}

function forget() {
  credential.tokens = null;
  error.value = '';
  shown.access = false;
  shown.refresh = false;
}
</script>

<template>
  <div class="token-panel" @keydown.enter.stop>
    <template v-if="tokens">
      <div v-for="r in rows" :key="r.key" class="token">
        <span class="token-label">{{ r.label }}</span>
        <code :class="{ masked: !shown[r.key] }">{{ shown[r.key] ? r.value : '••••••••••••••••' }}</code>
        <span class="token-actions">
          <Button
            v-tooltip.top="shown[r.key] ? 'Ẩn' : 'Hiện'" :icon="shown[r.key] ? 'pi pi-eye-slash' : 'pi pi-eye'"
            text rounded size="small" severity="secondary"
            :aria-label="`${shown[r.key] ? 'Ẩn' : 'Hiện'} ${r.label}`" @click="shown[r.key] = !shown[r.key]"
          />
          <CopyButton :text="r.value" :label="`Sao chép ${r.label}`" />
        </span>
      </div>
      <p class="life">
        <StatusTag v-if="expired" value="expired" size="sm" label="Đã hết hạn" severity="warning" />
        <template v-else-if="secondsLeft !== null">Còn hiệu lực {{ timeLeft }}</template>
        <template v-else>Token dán vào, không rõ hạn dùng.</template>
      </p>
      <div class="actions">
        <Button
          v-if="tokens.refresh" label="Làm mới token" size="small" :outlined="!expired"
          :loading="busy === 'refresh'" :disabled="!!busy" @click="run('refresh', refreshTokens)"
        />
        <Button
          v-if="tokens.refresh" label="Thu hồi token" size="small" text severity="danger"
          :loading="busy === 'revoke'" :disabled="!!busy" @click="run('revoke', revokeTokens)"
        />
        <Button label="Xóa khỏi trang" size="small" text severity="secondary" :disabled="!!busy" @click="forget" />
      </div>
    </template>

    <form v-else-if="pasting" class="form" autocomplete="off" @submit.prevent="usePasted">
      <div class="field">
        <label for="tok-paste">Access token</label>
        <Password v-model="pasted" input-id="tok-paste" prompt-label="Dán access token" toggle-mask :feedback="false" fluid :input-props="{ autocomplete: 'off', spellcheck: false }" />
      </div>
      <div class="actions">
        <Button type="submit" label="Dùng token" outlined size="small" :disabled="!pasted.trim()" />
        <Button type="button" label="Lấy token bằng mật khẩu" text size="small" severity="secondary" @click="pasting = false" />
      </div>
    </form>

    <form v-else class="form" autocomplete="off" @submit.prevent="issue">
      <div class="field">
        <label for="tok-user">Tên đăng nhập</label>
        <InputText id="tok-user" v-model="username" fluid autocomplete="off" spellcheck="false" autocapitalize="off" />
      </div>
      <div class="field">
        <label for="tok-pass">Mật khẩu</label>
        <Password v-model="password" input-id="tok-pass" prompt-label="Nhập mật khẩu" toggle-mask :feedback="false" fluid :input-props="{ autocomplete: 'new-password' }" />
      </div>
      <div class="actions">
        <Button type="submit" label="Lấy token" outlined size="small" :loading="busy === 'issue'" />
        <Button type="button" label="Dán access token có sẵn" text size="small" severity="secondary" @click="pasting = true" />
      </div>
      <p class="note">Chỉ giữ trong bộ nhớ của trang này, tự xóa khi bạn rời trang.</p>
    </form>

    <Message v-if="error" severity="error" :closable="false" size="small" class="err">{{ error }}</Message>
  </div>
</template>

<style scoped>
.form { display: flex; flex-direction: column; gap: var(--space-3); }
.field { display: flex; flex-direction: column; gap: var(--space-1); }
.field label { font-size: 0.85rem; font-weight: 500; }
.actions { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.token { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; column-gap: var(--space-2); padding: var(--space-1) 0; }
.token-label { grid-column: 1 / -1; font-size: 0.8rem; color: var(--p-text-muted-color); }
.token code { font: 0.8125rem/1.6 var(--font-mono); overflow-wrap: anywhere; max-height: 7em; overflow-y: auto; }
.token-actions { display: flex; }
.life { margin: var(--space-2) 0; font-size: 0.8rem; color: var(--p-text-muted-color); font-variant-numeric: tabular-nums; }
.note { margin: 0; font-size: 0.8rem; color: var(--p-text-muted-color); }
.err { margin-top: var(--space-2); }
</style>
