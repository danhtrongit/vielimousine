<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import Button from 'primevue/button';
import Message from '../ApiMessage.vue';
import ApiPath from '../ApiPath.vue';
import MethodBadge from '../MethodBadge.vue';
import CredentialPicker from './CredentialPicker.vue';
import RequestForm from './RequestForm.vue';
import ResponsePanel from './ResponsePanel.vue';
import SendConfirmDialog from './SendConfirmDialog.vue';
import { useApiDocsSession } from '@/composables/useApiDocsSession';
import {
  prepareRequest, previewPath, RequestInputError, touchesDashboardSession, type PreparedRequest,
} from '@/services/api-docs/request';
import type { ApiOperation, ApiReference } from '@/services/api-docs/parseOpenApi';

const props = defineProps<{ reference: ApiReference; op: ApiOperation }>();
const emit = defineEmits<{ createKey: [] }>();

const session = useApiDocsSession();
const { credential, credentialLabel, runs } = session;

const draft = computed(() => session.draftFor(props.op));
const run = computed(() => runs.get(props.op.id));
const running = computed(() => run.value?.status === 'running');
const errors = ref<Record<string, string>>({});
const root = ref<HTMLElement | null>(null);

// Đang sửa thì bỏ lỗi cũ; lần gửi sau sẽ kiểm tra lại.
watch(draft, () => { errors.value = {}; }, { deep: true });

const now = ref(Date.now());
let timer: ReturnType<typeof setInterval>;
onMounted(() => { timer = setInterval(() => { now.value = Date.now(); }, 1000); });
onBeforeUnmount(() => clearInterval(timer));
const waitSeconds = computed(() => Math.max(0, Math.ceil(((run.value?.retryAt ?? 0) - now.value) / 1000)));

const sessionBlocked = computed(() => touchesDashboardSession(props.op)
  && (props.op.auth !== 'user' || credential.mode === 'session'));
const mismatch = computed(() => {
  if (props.op.auth !== 'user') return '';
  if (credential.mode === 'apiKey') {
    if (!props.op.scope) return 'Endpoint này không nhận khóa API. Hãy chọn Phiên hiện tại hoặc Access token.';
    if (!credential.apiKey) return 'Nhập khóa API để gửi yêu cầu.';
  }
  if (credential.mode === 'token' && !credential.tokens) return 'Lấy hoặc dán access token để gửi yêu cầu.';
  return '';
});
const canSend = computed(() => !running.value && !mismatch.value && !sessionBlocked.value
  && props.op.auth !== 'signature' && waitSeconds.value === 0);

const confirming = ref(false);
const pending = ref<PreparedRequest | null>(null);

async function submit() {
  if (!canSend.value || confirming.value) return;
  let request: PreparedRequest;
  try {
    request = prepareRequest(props.op, draft.value);
    errors.value = {};
  } catch (e) {
    if (!(e instanceof RequestInputError)) throw e;
    errors.value = e.fields;
    await nextTick();
    const first = [...(root.value?.querySelectorAll<HTMLElement>('[data-field]') ?? [])]
      .find((el) => el.dataset.field! in e.fields);
    first?.querySelector<HTMLElement>('input, textarea, [role="combobox"]')?.focus();
    return;
  }
  if (props.op.method === 'GET' && !props.op.danger) {
    start(request);
    return;
  }
  pending.value = request;
  confirming.value = true;
}

function onConfirmed() {
  const request = pending.value;
  pending.value = null;
  if (request) start(request);
}

function start(request: PreparedRequest) {
  void session.send(props.op, request);
  void nextTick(() => {
    // Khi xếp dọc, phản hồi nằm dưới form và ngoài màn hình.
    const panel = root.value?.querySelector<HTMLElement>('.response');
    if (panel && panel.getBoundingClientRect().top > window.innerHeight * 0.7) {
      const calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
      panel.scrollIntoView({ block: 'start', behavior: calm ? 'auto' : 'smooth' });
    }
  });
}

function onShortcut(e: KeyboardEvent) {
  if (!(e.ctrlKey || e.metaKey) || e.repeat) return;
  e.preventDefault();
  void submit();
}

function reset(contentType: string | null) {
  errors.value = {};
  const { path, query, headers } = draft.value;
  session.resetDraft(props.op, contentType);
  // Nút này chỉ khôi phục phần nội dung, giữ nguyên tham số đã nhập.
  Object.assign(session.draftFor(props.op), { path, query, headers });
}
</script>

<template>
  <div ref="root">
    <Message severity="warn" :closable="false" class="live">
      Bạn đang gọi dữ liệu thật. Mọi thay đổi có hiệu lực ngay trên hệ thống.
    </Message>

    <Message v-if="op.auth === 'signature'" severity="info" :closable="false">
      Endpoint này nhận lời gọi có chữ ký từ dịch vụ thanh toán nên không dùng thử được tại đây.
    </Message>

    <div v-else class="endpoint-grid">
      <div class="request" @keydown.enter="onShortcut">
        <CredentialPicker v-if="op.auth === 'user'" :key-allowed="!!op.scope" @create-key="emit('createKey')" />
        <p v-else-if="!sessionBlocked" class="public">Endpoint công khai, không cần xác thực.</p>

        <RequestForm :reference="reference" :op="op" :draft="draft" :errors="errors" @reset="reset" />

        <div class="send">
          <p class="preview"><MethodBadge :method="op.method" /> <ApiPath :path="reference.baseUrl + previewPath(op, draft)" /></p>
          <Message v-if="sessionBlocked" severity="warn" :closable="false" size="small">
            Không dùng thử được tại đây vì endpoint này thay đổi phiên đăng nhập trang quản trị.
          </Message>
          <Message v-else-if="mismatch" severity="secondary" :closable="false" size="small">{{ mismatch }}</Message>
          <!-- Lúc đang gửi chỉ đặt aria-disabled: nút bị disabled sẽ làm mất focus bàn phím. submit() tự chặn gửi trùng. -->
          <div class="send-actions">
            <Button
              label="Gửi yêu cầu" :icon="running ? 'pi pi-spinner pi-spin' : 'pi pi-send'"
              :severity="op.danger ? 'danger' : undefined" :disabled="!!mismatch || sessionBlocked"
              :aria-disabled="!canSend" :class="{ waiting: !canSend }" @click="submit"
            />
            <Button v-if="running" label="Hủy" text severity="secondary" @click="session.cancel(op)" />
            <span v-else-if="waitSeconds" class="wait">Gửi lại được sau {{ waitSeconds }} giây</span>
          </div>
        </div>
      </div>

      <ResponsePanel :op="op" :run="run" :wait-seconds="waitSeconds" @retry="submit" />
    </div>

    <SendConfirmDialog
      v-model:visible="confirming" :op="op" :path="pending?.path ?? op.path"
      :credential-label="credentialLabel" @confirm="onConfirmed"
    />
  </div>
</template>

<style scoped>
.live { margin-bottom: var(--space-4); }
.request { display: flex; flex-direction: column; gap: var(--space-5); min-width: 0; }
.public { margin: 0; padding: var(--space-3); border: 1px solid var(--app-card-border); border-radius: var(--radius-md); font-size: 0.875rem; color: var(--p-text-muted-color); }
.send { display: flex; flex-direction: column; gap: var(--space-3); }
.preview { display: flex; align-items: flex-start; gap: var(--space-2); margin: 0; }
.send-actions { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
.waiting { opacity: 0.6; cursor: default; }
.wait { font-size: 0.8rem; color: var(--p-text-muted-color); font-variant-numeric: tabular-nums; }
</style>
