<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import type { AxiosError } from 'axios';
import Button from 'primevue/button';
import DatePicker from 'primevue/datepicker';
import Dialog from 'primevue/dialog';
import InputText from 'primevue/inputtext';
import Message from '../ApiMessage.vue';
import Select from 'primevue/select';
import LoadingState from '@/components/LoadingState.vue';
import { CLOSE_BUTTON } from '@/services/api-docs/display';
import DialogActions from '../DialogActions.vue';
import ScopePicker from './ScopePicker.vue';
import { apiKeysApi } from '@/api/apiKeys.api';
import { ymdLocal } from '@/composables/useFormat';
import { formatYmd, sensitiveWarning } from '@/services/api-docs/apiKeyDisplay';
import type { ApiKeyScope, CreatedApiKey } from '@/types/apiKey';
import type { ApiError } from '@/types/envelope';

type Expiry = '30' | '90' | '365' | 'custom' | 'never';

const visible = defineModel<boolean>('visible', { required: true });
const emit = defineEmits<{ created: [key: CreatedApiKey] }>();

const EXPIRY_OPTIONS: Array<{ label: string; value: Expiry }> = [
  { label: '30 ngày', value: '30' },
  { label: '90 ngày', value: '90' },
  { label: '1 năm', value: '365' },
  { label: 'Chọn ngày', value: 'custom' },
  { label: 'Không hết hạn', value: 'never' },
];

const name = ref('');
const expiry = ref<Expiry>('90');
const customDate = ref<Date | null>(null);
const selected = ref<string[]>([]);
const errors = ref<Record<string, string>>({});
const formError = ref('');
/** Component cha cần biết để không cho rời trang khi khóa đang được tạo. */
const saving = defineModel<boolean>('saving', { default: false });
const discarding = ref(false);

const scopes = ref<ApiKeyScope[]>([]);
const scopesStatus = ref<'loading' | 'ready' | 'error'>('loading');

const dirty = computed(() => name.value.trim() !== '' || selected.value.length > 0 || expiry.value !== '90');
const tomorrow = computed(() => {
  const d = new Date();
  return new Date(d.getFullYear(), d.getMonth(), d.getDate() + 1);
});
const expiresAt = computed<string | null>(() => {
  if (expiry.value === 'never') return null;
  if (expiry.value === 'custom') return customDate.value ? ymdLocal(customDate.value) : null;
  const d = new Date();
  return ymdLocal(new Date(d.getFullYear(), d.getMonth(), d.getDate() + Number(expiry.value)));
});
const warning = computed(() => sensitiveWarning(scopes.value, selected.value));

async function loadScopes() {
  scopesStatus.value = 'loading';
  try {
    scopes.value = (await apiKeysApi.scopes()).data;
    scopesStatus.value = 'ready';
  } catch {
    scopesStatus.value = 'error';
  }
}

watch(visible, (open) => {
  if (!open) return;
  name.value = '';
  expiry.value = '90';
  customDate.value = null;
  selected.value = [];
  errors.value = {};
  formError.value = '';
  discarding.value = false;
  if (scopesStatus.value !== 'ready') void loadScopes();
}, { immediate: true });

function clearError(field: string) {
  if (errors.value[field]) errors.value = { ...errors.value, [field]: '' };
}
watch(name, () => clearError('name'));
watch(selected, () => clearError('scopes'));
watch([expiry, customDate], () => clearError('expires_at'));

/** Dialog gọi hàm này khi bấm Esc hoặc nút đóng. */
function requestClose() {
  if (saving.value) return;
  if (!dirty.value || discarding.value) {
    visible.value = false;
    return;
  }
  focusBefore = document.activeElement as HTMLElement | null;
  discarding.value = true;
  void nextTick(() => discardBar.value?.querySelector<HTMLElement>('.keep-editing')?.focus());
}

const discardBar = ref<HTMLElement | null>(null);
let focusBefore: HTMLElement | null = null;
async function keepEditing() {
  discarding.value = false;
  await nextTick();
  // Nút Hủy vừa được dựng lại nên phần tử cũ có thể không còn; khi đó về ô đầu tiên.
  (focusBefore?.isConnected ? focusBefore : document.getElementById('key-name'))?.focus();
}

function validate(): boolean {
  const out: Record<string, string> = {};
  if (!name.value.trim()) out.name = 'Nhập tên khóa.';
  if (expiry.value === 'custom' && !customDate.value) out.expires_at = 'Chọn ngày hết hạn.';
  if (!selected.value.length) out.scopes = 'Chọn ít nhất một quyền.';
  errors.value = out;
  return !Object.keys(out).length;
}

async function focusFirstError() {
  await nextTick();
  const id = errors.value.name ? 'key-name' : errors.value.expires_at ? 'key-date' : null;
  const target = id
    ? document.getElementById(id)
    : document.querySelector<HTMLElement>('.scope-picker input[type="checkbox"]');
  target?.focus();
}

async function submit() {
  if (saving.value || scopesStatus.value !== 'ready') return;
  formError.value = '';
  if (!validate()) {
    await focusFirstError();
    return;
  }
  saving.value = true;
  try {
    const { data } = await apiKeysApi.create({
      name: name.value.trim(), scopes: [...selected.value], expires_at: expiresAt.value,
    });
    visible.value = false;
    emit('created', data);
  } catch (e) {
    applyServerErrors(e as AxiosError<{ errors?: ApiError[] }>);
    await focusFirstError();
  } finally {
    saving.value = false;
  }
}

function applyServerErrors(err: AxiosError<{ errors?: ApiError[] }>) {
  const list = err.response?.data?.errors ?? [];
  const fields: Record<string, string> = {};
  const rest: string[] = [];
  for (const e of list) {
    const field = e.field?.split('.')[0];
    if (field === 'name' || field === 'scopes' || field === 'expires_at') fields[field] = e.message;
    else rest.push(e.message);
  }
  errors.value = fields;
  if (rest.length || !list.length) formError.value = rest.join(' ') || 'Không tạo được khóa. Hãy thử lại.';
}
</script>

<template>
  <Dialog
    :visible="visible" modal :draggable="false" :close-button-props="CLOSE_BUTTON" header="Tạo khóa API"
    :style="{ width: 'min(640px, calc(100vw - 32px))' }" @update:visible="requestClose"
  >
    <form id="key-create" class="form" autocomplete="off" @submit.prevent="submit">
      <div class="field">
        <label for="key-name">Tên khóa <span class="required-mark" aria-hidden="true">*</span></label>
        <InputText
          id="key-name" v-model="name" fluid maxlength="100" placeholder="Ví dụ: Hệ thống kế toán" autofocus
          :invalid="!!errors.name" :aria-invalid="!!errors.name" aria-required="true" aria-describedby="key-name-help"
        />
        <p id="key-name-help" class="help"><span v-if="errors.name" class="error">{{ errors.name }}</span>Đặt theo hệ thống sẽ dùng khóa.</p>
      </div>

      <div class="field">
        <span id="key-expiry-label" class="label">Ngày hết hạn</span>
        <div class="expiry">
          <Select v-model="expiry" :options="EXPIRY_OPTIONS" option-label="label" option-value="value" fluid aria-labelledby="key-expiry-label" />
          <DatePicker
            v-if="expiry === 'custom'" v-model="customDate" input-id="key-date" :min-date="tomorrow" date-format="dd/mm/yy"
            show-icon fluid placeholder="dd/mm/yyyy" aria-label="Chọn ngày hết hạn" :invalid="!!errors.expires_at"
          />
        </div>
        <p class="help" aria-live="polite">
          <span v-if="errors.expires_at" class="error">{{ errors.expires_at }}</span>
          <template v-if="expiry === 'never'">Khóa không hết hạn sẽ dùng được đến khi bạn thu hồi.</template>
          <template v-else-if="expiresAt">Hết hạn vào {{ formatYmd(expiresAt) }}</template>
        </p>
      </div>

      <LoadingState v-if="scopesStatus === 'loading'" variant="skeleton-text" :rows="5" />
      <Message v-else-if="scopesStatus === 'error'" severity="error" :closable="false">
        Không tải được danh sách quyền.
        <Button type="button" label="Thử lại" link size="small" @click="loadScopes" />
      </Message>
      <ScopePicker v-else v-model="selected" :scopes="scopes" :error="errors.scopes" />

      <Message v-if="warning" severity="warn" :closable="false" size="small" class="only-narrow">{{ warning }}</Message>
      <p class="help">Khóa không bao giờ vượt quá quyền của tài khoản tạo ra nó.</p>
    </form>

    <template #footer>
      <div class="footer">
        <div v-if="scopesStatus === 'ready'" class="status">
          <span aria-live="polite">Đã chọn {{ selected.length }} quyền</span>
          <span id="scope-error" class="error" role="alert">{{ errors.scopes }}</span>
        </div>
        <Message v-if="warning" severity="warn" :closable="false" size="small">
          <span class="only-wide">{{ warning }}</span>
          <span class="only-narrow">Có quyền truy cập dữ liệu nhạy cảm</span>
        </Message>
        <Message v-if="formError" severity="error" :closable="false" size="small">{{ formError }}</Message>
        <div v-if="discarding" ref="discardBar" class="discard">
          <span role="alert">Bỏ thông tin đang nhập?</span>
          <DialogActions row>
            <Button label="Bỏ" outlined severity="danger" @click="visible = false" />
            <Button label="Tiếp tục nhập" class="keep-editing" @click="keepEditing" />
          </DialogActions>
        </div>
        <DialogActions v-else row class="wide">
          <Button label="Hủy" outlined severity="secondary" :disabled="saving" @click="requestClose" />
          <Button type="submit" form="key-create" label="Tạo khóa" :loading="saving" :disabled="scopesStatus !== 'ready'" />
        </DialogActions>
      </div>
    </template>
  </Dialog>
</template>

<style scoped>
.form { padding-top: 2px; display: flex; flex-direction: column; gap: var(--space-4); }
.field { display: flex; flex-direction: column; gap: var(--space-1); }
.field label, .label { font-size: 0.875rem; font-weight: 500; }
.expiry { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.expiry > * { flex: 1 1 180px; width: auto; }
.help { margin: 0; font-size: 0.8rem; color: var(--p-text-muted-color); }
.help:empty { display: none; }
.error { color: var(--app-on-tint-danger); }
.help .error { display: block; }
.form :deep(.p-inputtext.p-invalid:enabled:focus) { border-color: var(--p-inputtext-invalid-border-color); }
.footer {
  --p-button-outlined-danger-color: var(--app-on-tint-danger);
  display: flex; flex-direction: column; gap: var(--space-2); width: 100%;
  padding-top: var(--space-3); border-top: 1px solid var(--app-card-border);
}
.status { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 0 var(--space-3); font-size: 0.8rem; color: var(--p-text-muted-color); }
.discard { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-2); width: 100%; }
.wide { width: 100%; }
/* Màn hình hẹp: chân dialog chỉ giữ một dòng ngắn, danh sách đầy đủ nằm trong phần cuộn. */
@media (min-width: 481px) { .only-narrow { display: none; } }
@media (max-width: 480px) { .only-wide { display: none; } }
</style>
