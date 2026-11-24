<script setup lang="ts">
import { onMounted, onBeforeUnmount, ref, computed } from 'vue';
import { api } from '@/api/client';
import type { OrderCheckoutResponse, OrderLookup, TransferInstructions } from '@/api/types';
import { fbTrack } from '@/composables/useFbPixel';
import { formatVND, formatDateVN } from '@/composables/useFormat';
import {
  canPayOrder,
  resolveOrderSuccessState,
  shouldPollOrder,
} from '@/composables/orderSuccessState';

const params = new URLSearchParams(window.location.search);
const code = params.get('code') || '';
const phone = params.get('phone') || '';

const order = ref<OrderLookup | null>(null);
const transfer = ref<TransferInstructions | null>(null);
const copiedField = ref('');
const error = ref('');
const refreshError = ref('');
const refreshing = ref(false);
const pollingStopped = ref(false);
let pollTimer: ReturnType<typeof setTimeout> | null = null;
let pollCount = 0;
let disposed = false;
let lookupInFlight: Promise<OrderLookup | null> | null = null;
// Backoff: 15 polls × 8s (2 min) + 16 polls × 30s (8 min) = 31 polls (~10 min total)
const MAX_POLLS = 31;
function pollDelayMs(count: number): number {
  return count < 15 ? 8000 : 30000;
}

// Meta Pixel: chỉ fire Purchase khi đơn ĐÃ thanh toán (paid), 1 lần/mã đơn.
// (InitiateCheckout đã fire lúc bắt đầu thanh toán ở luồng đặt phòng.)
function firePurchaseIfPaid(o: OrderLookup): void {
  if (o.payment_status !== 'paid') return;
  const items = o.items || [];
  const isCombo = items.some((it) => it.booking_type === 'combo');
  const first = items[0];
  const contentName = first
    ? [first.hotel_name, first.room_name || first.name].filter(Boolean).join(' — ')
    : o.code;
  fbTrack('Purchase', {
    value: o.total,
    currency: 'VND',
    content_type: isCombo ? 'combo' : 'room',
    content_name: contentName,
    content_ids: [o.code],
    num_items: items.length || 1,
  }, { dedupKey: `vie_fb_purchase_${o.code}` });
}

function normalizeTransfer(value: OrderLookup['bank_transfer'], source: OrderLookup): TransferInstructions | null {
  if (!value) return null;
  return {
    bank_name: value.bank_name || '',
    bank_code: value.bank_code || null,
    bank_account: value.bank_account || '',
    bank_holder: value.bank_holder || null,
    amount: Number(value.amount ?? Math.max(0, source.total - source.paid_amount)),
    memo: value.memo || source.code,
    qr_url: value.qr_url || null,
    currency: value.currency || 'VND',
  };
}

async function copyTransferField(field: string, value: string | number): Promise<void> {
  const text = String(value ?? '').trim();
  if (!text) return;
  try {
    await navigator.clipboard.writeText(text);
    copiedField.value = field;
    window.setTimeout(() => { if (copiedField.value === field) copiedField.value = ''; }, 1800);
  } catch {
    copiedField.value = '';
  }
}

async function fetchOnce() {
  if (lookupInFlight) return lookupInFlight;

  if (!code || !phone) {
    const message = 'Thiếu mã đơn hoặc số điện thoại. Vui lòng kiểm tra email.';
    if (order.value) refreshError.value = message;
    else error.value = message;
    return null;
  }

  lookupInFlight = (async () => {
    try {
      const data = await api.get<OrderLookup>('orders/lookup', { code, phone });
      order.value = data;
      transfer.value = normalizeTransfer(data.bank_transfer, data);
      error.value = '';
      refreshError.value = '';
      firePurchaseIfPaid(data);
      return data;
    } catch (e: any) {
      const message = e?.errors?.[0]?.message || 'Không tìm thấy đơn';
      // Keep an already loaded order visible when a refresh/poll is temporary
      // (including the API's short rate-limit response).
      if (order.value) refreshError.value = message;
      else error.value = message;
      return null;
    } finally {
      lookupInFlight = null;
    }
  })();

  return lookupInFlight;
}

async function refresh() {
  refreshing.value = true;
  if (order.value) refreshError.value = '';
  try {
    await fetchOnce();
    if (!disposed && order.value && shouldPollOrder(order.value)) {
      restartPolling();
    }
  } finally {
    refreshing.value = false;
  }
}

const paying = ref(false);
const payError = ref('');
async function payNow() {
  if (!order.value || !canPayOrder(order.value)) return;
  payError.value = '';
  paying.value = true;
  try {
    const res = await api.post<OrderCheckoutResponse>('public/orders/checkout', { code, phone });
    if (!res?.transfer) {
      payError.value = 'Chưa lấy được thông tin chuyển khoản. Vui lòng thử lại sau.';
      return;
    }
    transfer.value = res.transfer;
    if (!disposed && order.value && shouldPollOrder(order.value)) {
      restartPolling();
    }
  } catch (e: any) {
    payError.value = e?.errors?.[0]?.message || 'Không lấy được thông tin chuyển khoản';
  } finally {
    paying.value = false;
  }
}

const orderState = computed(() =>
  order.value ? resolveOrderSuccessState(order.value, pollingStopped.value) : null,
);

const statusLabel = computed(() => orderState.value?.statusLabel || '');
const paymentLabel = computed(() => orderState.value?.paymentLabel || '');

/** Tiêu đề + banner đi theo trạng thái THẬT của đơn — không mặc định "thành công". */
const heading = computed(() => orderState.value?.heading || 'Thông tin đơn đặt phòng');
const banner = computed(() => orderState.value?.banner || null);
const remaining = computed(() => orderState.value?.remaining ?? 0);

const customerEmail = computed(() => {
  const email = order.value?.customer_email || order.value?.customer_email_masked;
  return typeof email === 'string' ? email.trim() : '';
});

const pickupAddr = computed(() => order.value?.pickup?.address || '');
const dropoffAddr = computed(() => order.value?.dropoff?.address || '');
const vat = computed(() => {
  const v = order.value?.customer_vat;
  return v && (v.company_name || v.tax_code) ? v : null;
});
const canPay = computed(() => orderState.value?.canPay ?? false);

function stopPolling(markStopped = false): void {
  if (pollTimer) {
    clearTimeout(pollTimer);
    pollTimer = null;
  }
  if (markStopped) {
    pollingStopped.value = true;
  }
}

function schedulePoll(): void {
  if (pollTimer) {
    clearTimeout(pollTimer);
    pollTimer = null;
  }
  if (disposed || !order.value || !shouldPollOrder(order.value)) {
    pollingStopped.value = false;
    return;
  }
  if (pollCount >= MAX_POLLS) {
    pollingStopped.value = true;
    return;
  }
  pollingStopped.value = false;
  const delay = pollDelayMs(pollCount);
  pollTimer = setTimeout(async () => {
    pollTimer = null;
    if (disposed) return;
    pollCount++;
    const next = await fetchOnce();
    if (disposed) return;
    if (next && !shouldPollOrder(next)) {
      stopPolling(false);
      return;
    }
    if (pollCount >= MAX_POLLS) {
      stopPolling(true);
      return;
    }
    schedulePoll();
  }, delay);
}

function restartPolling(): void {
  pollCount = 0;
  pollingStopped.value = false;
  schedulePoll();
}

onMounted(async () => {
  await fetchOnce();
  if (!disposed && order.value && shouldPollOrder(order.value)) {
    restartPolling();
  }
});

onBeforeUnmount(() => {
  disposed = true;
  stopPolling(false);
});
</script>

<template>
  <div class="vh-page">
    <h1>{{ heading }}</h1>

    <div v-if="error" class="vh-error">{{ error }}</div>
    <div v-if="error && !order && code && phone" class="vh-success-actions">
      <button type="button" class="vh-btn vh-btn-secondary" :disabled="refreshing" @click="refresh">
        <i :class="['pi', refreshing ? 'pi-spin pi-spinner' : 'pi-refresh']" aria-hidden="true" />
        {{ refreshing ? 'Đang kiểm tra…' : 'Thử lại' }}
      </button>
    </div>

    <div v-else-if="!order" class="vh-empty">
      <p>Đang tải thông tin đơn hàng…</p>
    </div>

    <template v-else>
      <div v-if="refreshError" class="vh-error">{{ refreshError }}</div>
      <div :class="['vh-success-banner', banner?.cls]" role="status">
        <i :class="['pi', banner?.icon]" aria-hidden="true" />
        <span>{{ banner?.text }}</span>
      </div>

      <div class="vh-success-card">
        <div class="vh-success-head">
          <div>
            <div class="vh-muted">Mã đơn</div>
            <h2 class="vh-success-code">{{ order.code }}</h2>
          </div>
          <div class="vh-success-status">
            <span class="vh-tag">{{ statusLabel }}</span>
            <span class="vh-tag" :class="{
              'vh-tag-ok': order.payment_status === 'paid',
              'vh-tag-warn': order.payment_status === 'pending' || order.payment_status === 'partial',
            }">{{ paymentLabel }}</span>
          </div>
        </div>

        <ul class="vie-public__order-items">
          <li v-for="it in order.items" :key="it.id" class="vie-public__order-item">
            <div><strong>{{ it.room_name || it.name }}</strong><span v-if="it.hotel_name"> — {{ it.hotel_name }}</span></div>
            <div class="vh-muted">
              {{ formatDateVN(it.checkin) }} → {{ formatDateVN(it.checkout) }}
              · {{ it.adults }} người lớn<span v-if="it.children">, {{ it.children }} trẻ em</span>
            </div>
            <div v-if="it.booking_type === 'combo' && (it.billable_seats ?? 0) > 0" class="vh-muted">
              <i class="pi pi-ticket" /> {{ it.billable_seats }} vé khứ hồi<span v-if="(it.free_child_seats ?? 0) > 0"> (miễn {{ it.free_child_seats }} bé)</span>
            </div>
            <div class="vh-muted">{{ formatVND(it.line_total) }}</div>
          </li>
        </ul>

        <div v-if="pickupAddr || dropoffAddr" class="vh-success-extra">
          <div v-if="pickupAddr"><span class="vh-muted">Điểm đón:</span> <strong>{{ pickupAddr }}</strong></div>
          <div v-if="dropoffAddr"><span class="vh-muted">Điểm trả:</span> <strong>{{ dropoffAddr }}</strong></div>
        </div>

        <div v-if="vat" class="vh-success-extra">
          <div><span class="vh-muted">Hóa đơn VAT:</span> <strong>{{ vat.company_name }}</strong></div>
          <div v-if="vat.tax_code"><span class="vh-muted">MST:</span> <strong>{{ vat.tax_code }}</strong></div>
        </div>

        <div class="vh-success-totals">
          <div><span>Tổng cộng</span><strong>{{ formatVND(order.total) }}</strong></div>
          <div><span>Đã thanh toán</span><strong>{{ formatVND(order.paid_amount) }}</strong></div>
          <div v-if="remaining > 0" class="vh-line-warn"><span>Còn lại</span><strong>{{ formatVND(remaining) }}</strong></div>
        </div>

        <div v-if="transfer && canPay" class="vh-success-extra vh-bank-box" aria-live="polite">
          <div><strong>Chuyển khoản ngân hàng</strong> <span class="vh-muted">{{ pollingStopped ? '— bấm "Kiểm tra trạng thái" để cập nhật sau khi chuyển khoản' : '— hệ thống sẽ tự cập nhật sau khi nhận được giao dịch' }}</span></div>
          <div v-if="transfer.qr_url" class="vh-bank-qr">
            <img :src="transfer.qr_url" alt="Mã QR chuyển khoản" loading="lazy" />
          </div>
          <div v-if="transfer.bank_name"><span class="vh-muted">Ngân hàng:</span> <strong>{{ transfer.bank_name }}</strong></div>
          <div v-if="transfer.bank_code"><span class="vh-muted">Mã ngân hàng:</span> <strong>{{ transfer.bank_code }}</strong></div>
          <div class="vh-bank-copy-row"><span class="vh-muted">Số tài khoản:</span> <strong>{{ transfer.bank_account }}</strong> <button type="button" class="vh-copy-btn" @click="copyTransferField('account', transfer.bank_account)">{{ copiedField === 'account' ? 'Đã sao chép' : 'Sao chép' }}</button></div>
          <div v-if="transfer.bank_holder"><span class="vh-muted">Chủ tài khoản:</span> <strong>{{ transfer.bank_holder }}</strong></div>
          <div class="vh-bank-copy-row"><span class="vh-muted">Số tiền:</span> <strong>{{ formatVND(transfer.amount || remaining) }}</strong> <button type="button" class="vh-copy-btn" @click="copyTransferField('amount', transfer.amount || remaining)">{{ copiedField === 'amount' ? 'Đã sao chép' : 'Sao chép' }}</button></div>
          <div class="vh-bank-copy-row"><span class="vh-muted">Nội dung CK:</span> <strong>{{ transfer.memo }}</strong> <button type="button" class="vh-copy-btn" @click="copyTransferField('memo', transfer.memo)">{{ copiedField === 'memo' ? 'Đã sao chép' : 'Sao chép' }}</button></div>
        </div>

        <div v-if="payError" class="vh-error">{{ payError }}</div>

        <p v-if="customerEmail" class="vh-muted">
          Email xác nhận đã gửi đến <strong>{{ customerEmail }}</strong>.
          Vui lòng kiểm tra hộp thư (cả Spam).
        </p>
        <p v-else class="vh-muted">
          Thông tin xác nhận đơn đặt phòng đã được ghi nhận trên hệ thống. Vui lòng lưu lại mã đơn <strong>{{ order.code }}</strong> để tra cứu khi cần.
        </p>

        <div v-if="canPay" class="vh-success-actions">
          <button type="button" class="vh-btn vh-btn-primary" :disabled="paying" @click="payNow">
            <i :class="['pi', paying ? 'pi-spin pi-spinner' : 'pi-credit-card']" aria-hidden="true" />
            {{ paying ? 'Đang lấy thông tin…' : (transfer ? 'Hiện lại thông tin chuyển khoản' : 'Lấy thông tin chuyển khoản') }}
          </button>
          <button type="button" class="vh-btn vh-btn-secondary" :disabled="refreshing" @click="refresh">
            <i :class="['pi', refreshing ? 'pi-spin pi-spinner' : 'pi-refresh']" aria-hidden="true" />
            {{ refreshing ? 'Đang kiểm tra…' : 'Kiểm tra trạng thái' }}
          </button>
        </div>
      </div>
    </template>
  </div>
</template>
