<script setup lang="ts">
import { ref, computed, watch, onMounted } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import Card from 'primevue/card';
import Steps from 'primevue/steps';
import Button from 'primevue/button';
import InputText from 'primevue/inputtext';
import InputNumber from 'primevue/inputnumber';
import Select from 'primevue/select';
import DatePicker from 'primevue/datepicker';
import Textarea from 'primevue/textarea';
import Chips from 'primevue/chips';
import Message from 'primevue/message';
import ProgressSpinner from 'primevue/progressspinner';
import PageHeader from '@/components/PageHeader.vue';
import { useUIStore } from '@/stores/ui.store';
import { useLookupStore, ORDER_SOURCES, labelSource } from '@/stores/lookup.store';
import { useNotify } from '@/composables/useNotify';
import { formatVND, formatDate, ymdLocal } from '@/composables/useFormat';
import { quoteApi, couponsApi, type PriceBreakdown } from '@/api/quote.api';
import { ordersApi } from '@/api/orders.api';
import { customersApi } from '@/api/customers.api';
import type { AxiosError } from 'axios';
import type { CustomerListItem } from '@/types/customer';
import type { ApiError } from '@/types/envelope';
import type { OrderCreatePayload, OrderDraftPayload, OrderWizardItem } from '@/types/order';

const router = useRouter();
const route = useRoute();
const ui = useUIStore();
const lookup = useLookupStore();
const notify = useNotify();

ui.setBreadcrumb([
  { label: 'Đơn hàng', to: '/orders' },
  { label: 'Tạo đơn mới' },
]);

const stepIndex = ref(0);
const steps = [
  { label: 'Khách hàng' },
  { label: 'Sản phẩm' },
  { label: 'Mã giảm giá' },
  { label: 'Thông tin' },
  { label: 'Xác nhận' },
];

function createDefaultWizard() {
  return {
    customer: { id: null as number | null, phone: '', name: '', email: '' },
    item: {
      room_id: null as number | null,
      booking_type: 'room' as 'room' | 'combo',
      checkin: '',
      checkout: '',
      adults: 2,
      child_ages: [] as number[],
      user_rooms: 0,
    },
    // A quote may contain more than one room selection. The first item is
    // editable in this wizard; the remaining selections are preserved and
    // submitted together when the draft originated from a quote.
    items: [] as OrderWizardItem[],
    couponCode: '',
    source: 'admin',
    customerNote: '',
    booking_quote_id: null as number | null,
    manual_discount: 0,
    quote_paid_amount: 0,
    sales_user_id: null as number | null,
  };
}

const wizard = ref(createDefaultWizard());

const quote = ref<PriceBreakdown | null>(null);
const quotes = ref<PriceBreakdown[]>([]);
const couponDiscount = ref(0);
const couponValid = ref<boolean | null>(null);
const couponMessages = ref<string[]>([]);
const submitting = ref(false);
const quoting = ref(false);
let quoteSeq = 0;
const draftId = ref<number | null>(null);
const loadedDraftPayload = ref<Record<string, unknown> | null>(null);
const savingDraft = ref(false);
const duplicateQuoteError = ref<{ message: string; existingOrderId: number | null } | null>(null);
const idempotencyKey = ref(generateUuid());

// UUID v4 thủ công — crypto.randomUUID() chỉ work trong secure context (HTTPS/localhost),
// không work với http://vielimo.local của Local Sites.
function generateUuid(): string {
  const bytes = new Uint8Array(16);
  if (typeof crypto !== 'undefined' && crypto.getRandomValues) {
    crypto.getRandomValues(bytes);
  } else {
    for (let i = 0; i < 16; i++) bytes[i] = Math.floor(Math.random() * 256);
  }
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20, 32)}`;
}

// --- Step 1: Customer phone autocomplete ---
const customerSearch = ref('');
const customerSuggestions = ref<CustomerListItem[]>([]);
let searchTimer: number | null = null;

watch(customerSearch, (val) => {
  if (searchTimer) window.clearTimeout(searchTimer);
  if (!val || val.length < 3) {
    customerSuggestions.value = [];
    return;
  }
  searchTimer = window.setTimeout(async () => {
    try {
      const resp = await customersApi.list({ q: val, per_page: 5 });
      customerSuggestions.value = resp.data;
    } catch { /* ignore */ }
  }, 300);
});

function pickCustomer(c: CustomerListItem) {
  wizard.value.customer.id = c.id;
  wizard.value.customer.phone = c.phone;
  wizard.value.customer.name = c.name;
  wizard.value.customer.email = c.email ?? '';
  customerSuggestions.value = [];
  customerSearch.value = '';
}

// --- Step 2: Items + quote ---
const roomOptions = computed(() =>
  lookup.rooms.map((r) => ({
    label: `${r.name} — ${lookup.hotelById(r.hotel_id)?.name ?? 'Hotel ?'}`,
    value: r.id,
  }))
);

const activeItems = computed<OrderWizardItem[]>(() =>
  wizard.value.items.length > 1
    ? [wizard.value.item, ...wizard.value.items.slice(1)]
    : [wizard.value.item],
);

const combinedSubtotal = computed(() =>
  quotes.value.length > 0
    ? quotes.value.reduce((sum, q) => sum + (q.subtotal ?? 0), 0)
    : (quote.value?.subtotal ?? 0),
);

const anyRequiresQuote = computed(() =>
  quotes.value.length > 0
    ? quotes.value.some((q) => q.requires_quote)
    : (quote.value?.requires_quote ?? false),
);

function normalizeChildAges(ages: Array<number | string>): number[] {
  return (ages ?? [])
    .map((v) => Number(v))
    .filter((n) => Number.isInteger(n) && n >= 0 && n <= 17);
}

function onChildAgesChange() {
  wizard.value.item.child_ages = normalizeChildAges(wizard.value.item.child_ages);
  runQuote();
}

function parseLocalDate(v: string | Date | null | undefined): Date | null {
  if (!v) return null;
  if (v instanceof Date) return v;
  const d = /^\d{4}-\d{2}-\d{2}$/.test(v) ? new Date(`${v}T00:00:00`) : new Date(v);
  return Number.isNaN(d.getTime()) ? null : d;
}

async function runQuote() {
  const seq = ++quoteSeq;
  quote.value = null;
  quotes.value = [];
  const it = wizard.value.item;
  if (!it.room_id || !it.checkin || !it.checkout) {
    quoting.value = false;
    return;
  }
  const itemsToQuote = wizard.value.items.length > 1
    ? [it, ...wizard.value.items.slice(1)]
    : [it];
  quoting.value = true;
  try {
    const responses = await Promise.all(
      itemsToQuote.map((item) =>
        quoteApi.quote({
          room_id: item.room_id!,
          checkin: toDateStr(item.checkin),
          checkout: toDateStr(item.checkout),
          adults: item.adults,
          child_ages: normalizeChildAges(item.child_ages),
          user_rooms: item.user_rooms,
          booking_type: item.booking_type,
        }),
      ),
    );
    if (seq !== quoteSeq) return;
    const results = responses.map((r) => r.data);
    quotes.value = results;
    quote.value = results[0] ?? null;
    if (wizard.value.items.length > 0) {
      wizard.value.items = [wizard.value.item, ...wizard.value.items.slice(1)];
    }
    const warnMsgs = results.filter((r) => r.requires_quote).flatMap((r) => r.messages ?? []);
    if (warnMsgs.length > 0) {
      notify.warn('Liên hệ báo giá', warnMsgs.join(', '));
    }
  } catch (e) {
    if (seq === quoteSeq) {
      quote.value = null;
      quotes.value = [];
      notify.apiError(e, 'Không tính được giá');
    }
  } finally {
    if (seq === quoteSeq) quoting.value = false;
  }
}

function toDateStr(v: string | Date): string {
  if (v instanceof Date) return ymdLocal(v);
  return v;
}

// Reset coupon validation whenever the code, customer email, or quote changes (flush sync so sequential await runQuote -> validateCoupon works).
watch(
  [() => wizard.value.couponCode, () => wizard.value.customer.email, quote],
  () => {
    couponValid.value = null;
    couponDiscount.value = 0;
    couponMessages.value = [];
  },
  { flush: 'sync' },
);

const couponRequiresEmailHint = computed(
  () => couponValid.value === false && couponMessages.value.some((m) => m.toLowerCase().includes('email')),
);

// --- Step 3: Coupon validate ---
async function validateCoupon() {
  if (!wizard.value.couponCode.trim() || !quote.value) return;
  try {
    const email = wizard.value.customer.email.trim();
    const resp = await couponsApi.validate({
      code: wizard.value.couponCode.trim(),
      order_subtotal: combinedSubtotal.value,
      room_id: wizard.value.item.room_id ?? undefined,
      booking_type: wizard.value.item.booking_type,
      user_email: email || undefined,
    });
    couponValid.value = resp.data.valid;
    couponDiscount.value = resp.data.discount;
    couponMessages.value = resp.data.messages;
  } catch (e) {
    couponValid.value = false;
    couponDiscount.value = 0;
    const axiosErr = e as AxiosError<{ errors?: ApiError[] }>;
    const errMsg = axiosErr?.response?.data?.errors?.[0]?.message;
    couponMessages.value = [errMsg || 'Không kiểm tra được mã giảm giá'];
    notify.apiError(e, 'Lỗi kiểm tra mã');
  }
}

// --- Wizard step transitions ---
function nextStep() {
  if (stepIndex.value === 0) {
    if (!wizard.value.customer.phone || !wizard.value.customer.name) {
      notify.warn('Vui lòng nhập SĐT và tên khách hàng');
      return;
    }
  }
  if (stepIndex.value === 1) {
    if (quoting.value || !quote.value || anyRequiresQuote.value) {
      notify.warn('Vui lòng chọn phòng và tính giá hợp lệ');
      return;
    }
  }
  if (stepIndex.value === 2) {
    const code = wizard.value.couponCode.trim();
    if (code && couponValid.value === null) {
      notify.warn('Vui lòng kiểm tra mã giảm giá hoặc xóa mã trước khi tiếp tục');
      return;
    }
    if (code && couponValid.value === false) {
      wizard.value.couponCode = '';
      couponDiscount.value = 0;
      couponValid.value = null;
      couponMessages.value = [];
      notify.warn('Mã giảm giá không hợp lệ đã được bỏ qua', 'Tiếp tục tạo đơn không áp dụng mã.');
    }
  }
  stepIndex.value++;
}

function prevStep() {
  if (stepIndex.value > 0) stepIndex.value--;
}

const postCouponSubtotal = computed(() => {
  if (!quote.value) return 0;
  return Math.max(0, combinedSubtotal.value - couponDiscount.value);
});

const rawManualDiscount = computed(() => {
  const md = Math.max(0, Math.round(Number(wizard.value.manual_discount ?? 0) || 0));
  return Math.min(md, postCouponSubtotal.value);
});

const finalTotal = computed(() => {
  if (!quote.value) return 0;
  return Math.round(Math.max(0, postCouponSubtotal.value - rawManualDiscount.value) / 1000) * 1000;
});

const effectiveManualDiscount = computed(() => {
  if (!quote.value) return 0;
  return Math.max(0, postCouponSubtotal.value - finalTotal.value);
});

function buildDraftBody() {
  const w = wizard.value;
  const customerId = w.customer.id && w.customer.id > 0 ? w.customer.id : null;
  const mergedDraftPayload: Record<string, unknown> = {
    ...(loadedDraftPayload.value ?? {}),
    wizard: w,
    stepIndex: stepIndex.value,
  };
  if (customerId) {
    mergedDraftPayload.customer_id = customerId;
  } else {
    delete mergedDraftPayload.customer_id;
  }
  return {
    customer_id: customerId,
    customer_phone: w.customer.phone,
    customer_name: w.customer.name,
    customer_email: w.customer.email || null,
    source: w.source,
    customer_note: w.customerNote || null,
    coupon_code: w.couponCode.trim() && couponValid.value !== false ? w.couponCode.trim() : null,
    checkin: w.item.checkin ? toDateStr(w.item.checkin) : null,
    checkout: w.item.checkout ? toDateStr(w.item.checkout) : null,
    nights: quote.value?.nights ?? null,
    adults: w.item.adults,
    children: w.item.child_ages.length,
    child_ages: normalizeChildAges(w.item.child_ages),
    subtotal: combinedSubtotal.value,
    discount: couponDiscount.value + effectiveManualDiscount.value,
    total: finalTotal.value,
    booking_quote_id: w.booking_quote_id && w.booking_quote_id > 0 ? w.booking_quote_id : undefined,
    draft_payload: mergedDraftPayload,
  };
}

async function saveDraft() {
  savingDraft.value = true;
  try {
    const body = buildDraftBody();
    if (draftId.value) {
      await ordersApi.updateDraft(draftId.value, body);
    } else {
      const resp = await ordersApi.saveDraft(body);
      draftId.value = resp.data.id;
    }
    notify.success('Đã lưu nháp', 'Có thể tiếp tục sau trong danh sách đơn');
  } catch (e) {
    notify.apiError(e, 'Không lưu được nháp');
  } finally {
    savingDraft.value = false;
  }
}

// --- Step 5: Submit ---
async function submit() {
  if (!quote.value || submitting.value) return;
  duplicateQuoteError.value = null;
  submitting.value = true;
  try {
    const orderItems = wizard.value.items.length > 0
      ? [wizard.value.item, ...wizard.value.items.slice(1)]
      : [wizard.value.item];
    const body: OrderCreatePayload = {
      customer: {
        phone: wizard.value.customer.phone,
        name: wizard.value.customer.name,
        email: wizard.value.customer.email || null,
      },
      source: wizard.value.source,
      customer_note: wizard.value.customerNote || null,
      items: orderItems.map((item) => ({
        room_id: item.room_id,
        booking_type: item.booking_type,
        checkin: toDateStr(item.checkin),
        checkout: toDateStr(item.checkout),
        adults: item.adults,
        child_ages: normalizeChildAges(item.child_ages),
        user_rooms: item.user_rooms,
      })),
      coupon_code: wizard.value.couponCode.trim() && couponValid.value !== false ? wizard.value.couponCode.trim() : null,
    };
    if (wizard.value.booking_quote_id && wizard.value.booking_quote_id > 0) {
      body.booking_quote_id = wizard.value.booking_quote_id;
      body.manual_discount = Math.max(0, Math.round(Number(wizard.value.manual_discount ?? 0) || 0));
    }
    if (draftId.value && draftId.value > 0) {
      body.draft_id = draftId.value;
    }
    if (wizard.value.sales_user_id && wizard.value.sales_user_id > 0) {
      body.sales_user_id = wizard.value.sales_user_id;
    }
    const resp = await ordersApi.create(body, idempotencyKey.value);
    if (draftId.value && !body.draft_id) {
      try { await ordersApi.deleteDraft(draftId.value); } catch { /* nháp mồ côi — xóa tay sau, không chặn */ }
    }
    notify.success('Đã tạo đơn', resp.data.code ?? '');
    router.push(`/orders/${resp.data.id}`);
  } catch (e) {
    const axiosErr = e as AxiosError<{ errors?: ApiError[]; existing_order_id?: number }>;
    const status = axiosErr?.response?.status;
    const errors = axiosErr?.response?.data?.errors;
    const firstErr = Array.isArray(errors) ? errors[0] : undefined;
    const isDuplicateQuote = status === 409 && (
      firstErr?.code === 'booking_quote_already_converted'
      || firstErr?.code === 'quote_already_converted'
      || firstErr?.field === 'booking_quote_id'
      || (Boolean(wizard.value.booking_quote_id) && firstErr?.code !== 'stock_unavailable')
    );
    if (isDuplicateQuote) {
      const rawExisting = firstErr?.meta?.existing_order_id ?? axiosErr?.response?.data?.existing_order_id;
      const existingNum = Number(rawExisting);
      const existingOrderId = Number.isFinite(existingNum) && existingNum > 0 ? existingNum : null;
      const message = firstErr?.message?.trim()
        || 'Báo giá này đã có đơn hàng hoặc đơn nháp đang hoạt động, không thể tạo trùng.';
      duplicateQuoteError.value = { message, existingOrderId };
      notify.error('Báo giá đã có đơn hàng', message);
    } else {
      notify.apiError(e, 'Không tạo được đơn');
    }
  } finally {
    submitting.value = false;
  }
}

onMounted(async () => {
  lookup.ensureLoaded();
  const draftQ = route.query.draft;
  if (!draftQ) return;
  const id = Number(draftQ);
  if (!Number.isFinite(id) || id <= 0) return;
  try {
    const resp = await ordersApi.getDraft(id);
    const payload = resp.data.draft_payload as (OrderDraftPayload & Record<string, unknown>) | null;
    loadedDraftPayload.value = payload ? { ...payload } : null;
    const loadedCustomerId = Number(
      resp.data.customer_id
        ?? payload?.customer_id
        ?? payload?.wizard?.customer?.id
        ?? payload?.wizard?.customer?.customer_id
        ?? 0,
    );
    const normalizedCustomerId = Number.isFinite(loadedCustomerId) && loadedCustomerId > 0 ? loadedCustomerId : null;
    if (payload?.wizard) {
      const w = payload.wizard;
      const quoteId = Number(w.booking_quote_id ?? payload.booking_quote_id ?? resp.data.booking_quote_id ?? 0);
      const manualDiscount = Math.max(0, Math.round(Number(w.manual_discount ?? w.quote_discount ?? payload.manual_discount ?? 0) || 0));
      const quotePaidAmount = Math.max(0, Math.round(Number(w.quote_paid_amount ?? payload.quote_paid_amount ?? 0) || 0));
      const salesUserId = Number(w.sales_user_id ?? payload.sales_user_id ?? 0);
      const defaults = createDefaultWizard();
      wizard.value = {
        ...defaults,
        ...w,
        customer: {
          ...defaults.customer,
          ...(w.customer ?? {}),
          id: normalizedCustomerId,
        },
        booking_quote_id: Number.isFinite(quoteId) && quoteId > 0 ? quoteId : null,
        manual_discount: manualDiscount,
        quote_paid_amount: quotePaidAmount,
        sales_user_id: Number.isFinite(salesUserId) && salesUserId > 0 ? salesUserId : null,
      };
      stepIndex.value = payload.stepIndex ?? 0;
    } else if (normalizedCustomerId) {
      wizard.value.customer.id = normalizedCustomerId;
    }
    draftId.value = id;
    ui.setBreadcrumb([
      { label: 'Đơn hàng', to: '/orders' },
      { label: 'Tiếp tục nháp' },
    ]);
    const it = wizard.value.item;
    if (it.room_id && it.checkin && it.checkout) {
      await runQuote();
      if (wizard.value.couponCode.trim()) await validateCoupon();
    }
  } catch (e) {
    notify.apiError(e, 'Không tải được nháp');
  }
});
</script>

<template>
  <div>
    <PageHeader title="Tạo đơn mới" subtitle="Wizard nhập đơn" icon="pi pi-plus-circle" />

    <Steps :model="steps" :active-step="stepIndex" :readonly="true" class="wizard-steps" />

    <Card class="wizard-card">
      <template #content>

        <!-- Step 0: Customer -->
        <div v-if="stepIndex === 0" class="step-content">
          <h3>Thông tin khách hàng</h3>
          <div class="field">
            <label>Tìm khách (SĐT hoặc tên)</label>
            <InputText v-model="customerSearch" placeholder="Gõ 3+ ký tự để tìm" />
            <div v-if="customerSuggestions.length > 0" class="suggestions">
              <div v-for="c in customerSuggestions" :key="c.id" class="suggestion-item" @click="pickCustomer(c)">
                <strong>{{ c.name }}</strong> — {{ c.phone }}
                <small v-if="c.email">{{ c.email }}</small>
                <small> · {{ c.booking_count }} đơn</small>
              </div>
            </div>
          </div>
          <div class="grid-2">
            <div class="field">
              <label>Số điện thoại <span class="required-mark">*</span></label>
              <InputText v-model="wizard.customer.phone" @input="wizard.customer.id = null" />
            </div>
            <div class="field">
              <label>Họ tên <span class="required-mark">*</span></label>
              <InputText v-model="wizard.customer.name" />
            </div>
            <div class="field grid-span-2">
              <label>Email</label>
              <InputText v-model="wizard.customer.email" />
            </div>
          </div>
        </div>

        <!-- Step 1: Item + Quote -->
        <div v-else-if="stepIndex === 1" class="step-content">
          <h3>Chọn phòng & ngày</h3>
          <div class="grid-2">
            <div class="field">
              <label>Phòng</label>
              <Select
                v-model="wizard.item.room_id"
                :options="roomOptions"
                option-label="label"
                option-value="value"
                filter
                placeholder="Chọn phòng"
                @change="runQuote"
              />
            </div>
            <div class="field">
              <label>Loại đặt</label>
              <Select
                v-model="wizard.item.booking_type"
                :options="[{label:'Phòng', value:'room'},{label:'Combo (phòng + vé)', value:'combo'}]"
                option-label="label"
                option-value="value"
                @change="runQuote"
              />
            </div>
            <div class="field">
              <label>Check-in</label>
              <DatePicker
                :model-value="parseLocalDate(wizard.item.checkin)"
                @update:model-value="(v: any) => { wizard.item.checkin = v instanceof Date ? ymdLocal(v) : ''; runQuote(); }"
                date-format="yy-mm-dd" show-icon
              />
            </div>
            <div class="field">
              <label>Check-out</label>
              <DatePicker
                :model-value="parseLocalDate(wizard.item.checkout)"
                @update:model-value="(v: any) => { wizard.item.checkout = v instanceof Date ? ymdLocal(v) : ''; runQuote(); }"
                date-format="yy-mm-dd" show-icon
              />
            </div>
            <div class="field">
              <label>Số người lớn</label>
              <InputNumber v-model="wizard.item.adults" :min="1" :max="20" show-buttons @input="runQuote" />
            </div>
            <div class="field">
              <label>Tuổi các bé</label>
              <Chips v-model="wizard.item.child_ages" separator="," @add="onChildAgesChange" @remove="onChildAgesChange" />
              <small class="muted">Nhập từng tuổi rồi Enter (vd: 5, 8)</small>
            </div>
            <div class="field">
              <label>Số phòng (0 = auto)</label>
              <InputNumber v-model="wizard.item.user_rooms" :min="0" :max="10" show-buttons @input="runQuote" />
            </div>
          </div>

          <div v-if="quoting" class="quote-loading"><ProgressSpinner style="width: 24px;height: 24px" /></div>

          <div v-else-if="quote" class="quote-panel">
            <h4>Bảng tính giá</h4>
            <Message v-if="quote.requires_quote" severity="warn" :closable="false">
              {{ quote.messages.join('. ') }}
            </Message>
            <div class="quote-grid">
              <div><span>Số phòng:</span> <strong>{{ quote.num_rooms }}</strong></div>
              <div><span>Số đêm:</span> <strong>{{ quote.nights }}</strong></div>
              <div><span>Người lớn quy đổi:</span> <strong>{{ quote.effective_adults }}</strong></div>
              <div><span>Trẻ em quy đổi:</span> <strong>{{ quote.effective_children }}</strong></div>
              <div v-if="wizard.item.booking_type === 'combo'">
                <span>Số vé tính phí / Tổng ghế:</span>
                <strong>{{ quote.billable_seats }} / {{ quote.seat_count }}</strong>
                (miễn {{ quote.free_child_seats }})
              </div>
              <div><span>Tiền phòng:</span> <strong>{{ formatVND(quote.room_subtotal) }}</strong></div>
              <div v-if="quote.extra_adult_subtotal > 0"><span>Giường phụ:</span> <strong>{{ formatVND(quote.extra_adult_subtotal) }}</strong></div>
              <div v-if="quote.child_surcharge_total > 0"><span>Phụ thu bé:</span> <strong>{{ formatVND(quote.child_surcharge_total) }}</strong></div>
              <div v-if="quote.ticket_subtotal > 0"><span>Vé xe:</span> <strong>{{ formatVND(quote.ticket_subtotal) }}</strong></div>
              <div class="total">
                <span>{{ activeItems.length > 1 ? `Tổng tạm tính (${activeItems.length} phòng):` : 'Tổng tạm tính:' }}</span>
                <strong>{{ formatVND(combinedSubtotal) }}</strong>
              </div>
            </div>
            <div v-if="quote.messages.length > 0" class="quote-messages">
              <i class="pi pi-info-circle" />
              <ul><li v-for="(m, i) in quote.messages" :key="i">{{ m }}</li></ul>
            </div>
          </div>
        </div>

        <!-- Step 2: Coupon -->
        <div v-else-if="stepIndex === 2" class="step-content">
          <h3>Mã giảm giá (tùy chọn)</h3>
          <div class="grid-2">
            <div class="field">
              <label>Mã</label>
              <InputText v-model="wizard.couponCode" placeholder="Vd: SUMMER10" />
            </div>
            <div class="field" style="display: flex; align-items: flex-end">
              <Button label="Kiểm tra" icon="pi pi-check" @click="validateCoupon" :disabled="!wizard.couponCode.trim()" />
            </div>
          </div>
          <Message v-if="couponValid === true" severity="success" :closable="false">
            Giảm giá: <strong>{{ formatVND(couponDiscount) }}</strong>
          </Message>
          <Message v-else-if="couponValid === false" severity="error" :closable="false">
            <div>{{ couponMessages.join('. ') }}</div>
            <div v-if="couponRequiresEmailHint" class="muted" style="margin-top: 0.25rem;">
              Quay lại Bước 1 để nhập email khách hàng rồi kiểm tra lại, hoặc bấm "Tiếp" để tiếp tục không dùng mã.
            </div>
          </Message>
          <p class="muted">Bỏ qua bước này nếu không có mã hoặc mã không áp dụng được.</p>
        </div>

        <!-- Step 3: Source + note -->
        <div v-else-if="stepIndex === 3" class="step-content">
          <h3>Nguồn & ghi chú</h3>
          <div class="grid-2">
            <div class="field">
              <label>Nguồn đơn</label>
              <Select
                v-model="wizard.source"
                :options="ORDER_SOURCES"
                option-label="label"
                option-value="value"
              />
            </div>
            <div class="field grid-span-2">
              <label>Ghi chú</label>
              <Textarea v-model="wizard.customerNote" rows="3" />
            </div>
          </div>
        </div>

        <!-- Step 4: Confirm -->
        <div v-else-if="stepIndex === 4" class="step-content">
          <h3>Xác nhận đơn</h3>
          <Card>
            <template #content>
              <div class="confirm-kv"><span>Khách:</span> <strong>{{ wizard.customer.name }}</strong> ({{ wizard.customer.phone }})</div>
              <div v-for="(it, idx) in activeItems" :key="idx" class="confirm-item">
                <div class="confirm-kv">
                  <span>Phòng{{ activeItems.length > 1 ? ` #${idx + 1}` : '' }}:</span>
                  <strong>{{ roomOptions.find(o => o.value === it.room_id)?.label ?? `Phòng #${it.room_id}` }}</strong>
                </div>
                <div class="confirm-kv"><span>Ngày:</span> {{ formatDate(toDateStr(it.checkin)) }} → {{ formatDate(toDateStr(it.checkout)) }}</div>
                <div class="confirm-kv">
                  <span>Khách:</span>
                  <strong>{{ it.adults }} người lớn, {{ it.child_ages.length }} trẻ em</strong>
                </div>
                <div class="confirm-kv"><span>Loại đặt:</span> {{ it.booking_type === 'combo' ? 'Combo (phòng + vé)' : 'Phòng' }}</div>
                <div v-if="activeItems.length > 1 && quotes[idx]" class="confirm-kv">
                  <span>Tạm tính mục #{{ idx + 1 }}:</span>
                  <strong>{{ formatVND(quotes[idx].subtotal) }}</strong>
                </div>
              </div>
              <div class="confirm-kv"><span>Tạm tính:</span> {{ formatVND(combinedSubtotal) }}</div>
              <div v-if="couponDiscount > 0" class="confirm-kv">
                <span>Giảm giá ({{ wizard.couponCode }}):</span> <strong class="discount-amount">-{{ formatVND(couponDiscount) }}</strong>
              </div>
              <div v-if="effectiveManualDiscount > 0" class="confirm-kv">
                <span>Giảm giá báo giá:</span> <strong class="discount-amount">-{{ formatVND(effectiveManualDiscount) }}</strong>
              </div>
              <div class="confirm-kv confirm-total">
                <span>Tổng:</span> <strong>{{ formatVND(finalTotal) }}</strong>
              </div>
              <div v-if="wizard.quote_paid_amount > 0" class="confirm-kv">
                <span>Đã thanh toán qua báo giá:</span> <strong class="quote-paid-amount">{{ formatVND(wizard.quote_paid_amount) }}</strong>
              </div>
              <div class="confirm-kv"><span>Nguồn:</span> {{ labelSource(wizard.source) }}</div>
              <div v-if="wizard.customerNote" class="confirm-kv"><span>Ghi chú:</span> {{ wizard.customerNote }}</div>
            </template>
          </Card>
          <Message v-if="duplicateQuoteError" severity="error" :closable="false" class="duplicate-quote-alert">
            <div class="duplicate-quote-content">
              <span>{{ duplicateQuoteError.message }}</span>
              <a
                v-if="duplicateQuoteError.existingOrderId"
                :href="`/vie-admin/orders/${duplicateQuoteError.existingOrderId}`"
                class="duplicate-order-link"
                @click.prevent="router.push(`/orders/${duplicateQuoteError.existingOrderId}`)"
              >
                Xem đơn hàng #{{ duplicateQuoteError.existingOrderId }}
              </a>
            </div>
          </Message>
        </div>

      </template>

      <template #footer>
        <div class="wizard-footer">
          <div class="wizard-footer-left">
            <Button label="Quay lại" severity="secondary" outlined :disabled="stepIndex === 0 || submitting" @click="prevStep" />
            <Button label="Lưu nháp" icon="pi pi-save" severity="secondary" text :loading="savingDraft" :disabled="submitting || savingDraft" @click="saveDraft" />
          </div>
          <Button
            v-if="stepIndex < steps.length - 1"
            label="Tiếp"
            icon="pi pi-arrow-right"
            icon-pos="right"
            :disabled="stepIndex === 1 && quoting"
            @click="nextStep"
          />
          <Button
            v-else
            label="Tạo đơn"
            icon="pi pi-check"
            :loading="submitting"
            :disabled="submitting || savingDraft"
            severity="success"
            @click="submit"
          />
        </div>
      </template>
    </Card>
  </div>
</template>

<style scoped>
.wizard-steps { margin-bottom: 1.5rem; }
.discount-amount { color: var(--p-red-600); }
.quote-paid-amount { color: var(--p-green-700, #15803d); }
.duplicate-quote-alert { margin-top: 1rem; }
.duplicate-quote-content { display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem; }
.duplicate-order-link { font-weight: 600; text-decoration: underline; color: inherit; }
.wizard-card :deep(.p-card-content) { padding: 0; }
.step-content { padding: 1.5rem; min-height: 320px; }
.step-content h3 { margin: 0 0 1.25rem; font-size: 1.1rem; }
.grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; }
.grid-span-2 { grid-column: span 2; }
.field { display: flex; flex-direction: column; gap: 0.35rem; }
.field label { font-size: 0.85rem; font-weight: 500; }
.suggestions { background: var(--p-surface-50); border: 1px solid var(--p-surface-200); border-radius: 0.375rem; margin-top: 0.25rem; max-height: 200px; overflow: auto; }
.suggestion-item { padding: 0.5rem 0.75rem; cursor: pointer; }
.suggestion-item:hover { background: var(--p-primary-50); }
.suggestion-item small { color: var(--p-text-muted-color); margin-left: 0.5rem; }
.quote-loading { padding: 1rem; text-align: center; }
.quote-panel { margin-top: 1.5rem; padding: 1rem; background: var(--p-surface-50); border-radius: 0.5rem; }
.quote-panel h4 { margin: 0 0 0.75rem; }
.quote-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 0.4rem 1.5rem; font-size: 0.9rem; }
.quote-grid .total { grid-column: span 2; border-top: 1px solid var(--p-surface-200); padding-top: 0.5rem; margin-top: 0.5rem; }
.quote-grid .total strong { font-size: 1.1rem; color: var(--p-primary-700); }
.quote-messages { display: flex; gap: 0.5rem; margin-top: 0.75rem; color: var(--p-text-muted-color); font-size: 0.85rem; }
.quote-messages ul { margin: 0; padding-left: 1rem; }
.muted { color: var(--p-text-muted-color); font-size: 0.85rem; margin-top: 0.5rem; }
.confirm-item { padding-bottom: 0.35rem; margin-bottom: 0.35rem; border-bottom: 1px solid var(--p-surface-200); }
.confirm-kv { padding: 0.4rem 0; display: flex; justify-content: space-between; border-bottom: 1px dashed var(--p-surface-200); }
.confirm-kv:last-child { border-bottom: 0; }
.confirm-total { border-top: 2px solid var(--p-surface-300); padding-top: 0.75rem; margin-top: 0.5rem; font-size: 1.05rem; }
.confirm-total strong { color: var(--p-primary-700); font-size: 1.2rem; }
.wizard-footer { display: flex; justify-content: space-between; padding: 1rem 1.5rem; background: var(--p-surface-50); border-top: 1px solid var(--p-surface-200); }
.wizard-footer-left { display: flex; gap: 0.5rem; }
</style>
