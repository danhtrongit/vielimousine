<script setup lang="ts">
import { ref, computed, reactive, watch } from 'vue';
import Button from 'primevue/button';
import InputText from 'primevue/inputtext';
import Textarea from 'primevue/textarea';
import Select from 'primevue/select';
import SelectButton from 'primevue/selectbutton';
import Checkbox from 'primevue/checkbox';
import { api, uuidv4 } from '@/api/client';
import type {
  CreateOrderRequest,
  CreateOrderResponse,
  CouponValidateResponse,
  QuoteInquiryRequest,
  QuoteInquiryResponse,
} from '@/api/types';
import { search, selection, hotel, getQuote, isLoading, getError, clearSelectionBack, appliedCoupon, resetCoupon, DROPOFF_OPTIONS, setSelection, type BookingType } from '@/composables/useBookingState';
import { fetchQuoteForRoom } from '@/composables/useQuotes';
import { afterTrackingFlush, fbTrack } from '@/composables/useFbPixel';
import { pushBookingComboSuccess } from '@/composables/useDataLayer';
import { formatVND, formatDateVN } from '@/composables/useFormat';

const props = defineProps<{ rooms: Array<{ id: number; name: string }> }>();

const idemKey = ref(uuidv4());
const submitting = ref(false);
const couponLoading = ref(false);
const errorMsg = ref('');
const couponStatus = ref<{ text: string; kind: 'ok' | 'err' } | null>(null);
const inquirySent = ref(false);

const form = reactive({
  name: '',
  phone: '',
  email: '',
  customer_note: '',
  coupon_code: '',
  payment_method: 'bank_transfer' as 'bank_transfer',
  pickupAddress: '',
  dropoffAddress: '',
  vat: { company_name: '', tax_code: '', address: '', email: '' },
});
const vatEnabled = ref(false);

const room = computed(() => props.rooms.find((r) => r.id === selection.roomId));
const quote = computed(() => (selection.roomId ? getQuote(selection.roomId, selection.bookingType) : null));
// Hết phòng → chuyển sang FORM LIÊN HỆ ĐẶT PHÒNG thay vì chặn. Hai nguồn:
//  (1) quote báo unavailable_date (biết trước khi đặt)
//  (2) tạo đơn bị backend trả stock_unavailable (chỉ lộ ra lúc submit) → stockUnavailable
const stockUnavailable = ref(false);
const quoteForcedInquiry = ref(false);
const isSoldOut = computed(() => !!quote.value?.unavailable_date || stockUnavailable.value);
const isQuoteMode = computed(() => quote.value?.requires_quote === true || quoteForcedInquiry.value || isSoldOut.value);
const quoteBusy = computed(() => (selection.roomId ? isLoading(selection.roomId, selection.bookingType) : false));
const quoteLoadError = computed(() => (selection.roomId ? getError(selection.roomId, selection.bookingType) || '' : ''));
const quoteMissing = computed(() => !quote.value && !stockUnavailable.value && !quoteForcedInquiry.value);

async function retryQuote() {
  if (!selection.roomId) return;
  await fetchQuoteForRoom(selection.roomId, selection.bookingType);
}

watch(isQuoteMode, (qm) => {
  if (qm) vatEnabled.value = false;
});

watch(
  () => appliedCoupon.code,
  (code) => {
    if (!code && couponStatus.value?.kind === 'ok') {
      couponStatus.value = null;
      form.coupon_code = '';
    }
  },
);

// Đổi phòng/loại/ngày → reset cờ hết-phòng, trạng thái inquiry, coupon UI và idempotency key.
watch(
  () => [selection.roomId, selection.bookingType, search.checkin, search.checkout],
  () => {
    stockUnavailable.value = false;
    quoteForcedInquiry.value = false;
    inquirySent.value = false;
    errorMsg.value = '';
    couponStatus.value = null;
    form.coupon_code = '';
    idemKey.value = uuidv4();
  }
);
const isCombo = computed(() => selection.bookingType === 'combo');

// Đổi nhanh loại đặt (phòng ↔ combo) ngay trong form, không phải quay lại danh sách phòng.
const typeOptions = [
  { label: 'Chỉ phòng', value: 'room' as BookingType },
  { label: 'Combo (phòng + vé)', value: 'combo' as BookingType },
];
async function switchType(type: BookingType | null) {
  if (!type || !selection.roomId || type === selection.bookingType) return;
  const rid = selection.roomId;
  setSelection(rid, type);          // cập nhật loại đặt + tự reset mã giảm giá
  couponStatus.value = null;
  form.coupon_code = '';
  if (!getQuote(rid, type)) await fetchQuoteForRoom(rid, type); // nạp quote nếu chưa cache
}

async function applyCoupon(): Promise<boolean> {
  if (couponLoading.value) return false;
  couponStatus.value = null;
  const code = form.coupon_code.trim();
  if (!code) { resetCoupon(); return true; }
  if (!selection.roomId || !quote.value) {
    couponStatus.value = { text: 'Chọn phòng + chờ tính giá trước.', kind: 'err' };
    return false;
  }
  // Giới hạn "N lượt/khách" của mã đếm theo email — gửi kèm để preview khớp với
  // lúc tạo đơn (OrderService), tránh cảnh mã hết lượt vẫn hiện "hợp lệ".
  couponLoading.value = true;
  try {
    const data = await api.post<CouponValidateResponse>('coupons/validate', {
      code,
      order_subtotal: quote.value.subtotal,
      hotel_id: hotel.id || undefined,
      room_id: selection.roomId,
      booking_type: selection.bookingType,
      user_email: form.email.trim() || undefined,
    });
    // Endpoint trả HTTP 200 kèm valid=false (mã hết lượt / hết hạn / đã bị dùng).
    // Không đọc `valid` thì mã đã dùng vẫn hiện "Đã áp dụng: −0đ" (discount=0) và
    // chỉ bị chặn ở bước tạo đơn.
    if (!data.valid) {
      resetCoupon();
      couponStatus.value = { text: data.messages.join('. ') || 'Mã không hợp lệ', kind: 'err' };
      return false;
    }
    appliedCoupon.code = code;
    appliedCoupon.discount = data.discount;
    couponStatus.value = { text: 'Đã áp dụng: −' + formatVND(data.discount), kind: 'ok' };
    return true;
  } catch (e: any) {
    resetCoupon();
    couponStatus.value = { text: e?.errors?.[0]?.message || 'Mã không hợp lệ', kind: 'err' };
    return false;
  } finally {
    couponLoading.value = false;
  }
}

function removeCoupon() {
  resetCoupon();
  couponStatus.value = null;
  form.coupon_code = '';
}

function changeRoom() {
  inquirySent.value = false;
  errorMsg.value = '';
  idemKey.value = uuidv4();
  clearSelectionBack();
  document.querySelector('.vh-rooms')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function validateContact(forOrder = !isQuoteMode.value): string | null {
  if (!selection.roomId) return 'Vui lòng chọn phòng.';
  if (!form.name.trim() || !form.phone.trim()) {
    return 'Vui lòng nhập họ tên và số điện thoại.';
  }
  if (forOrder && isCombo.value && (!form.pickupAddress.trim() || !form.dropoffAddress.trim())) {
    return 'Đơn combo cần nhập điểm đón và chọn điểm trả.';
  }
  if (forOrder && vatEnabled.value && (!form.vat.company_name.trim() || !form.vat.tax_code.trim())) {
    return 'Vui lòng nhập tên công ty và mã số thuế để xuất hóa đơn VAT.';
  }
  return null;
}

async function submitOrder(ev: Event) {
  ev.preventDefault();
  if (submitting.value || couponLoading.value) return;
  errorMsg.value = '';

  if (isQuoteMode.value) {
    await submitInquiry();
    return;
  }

  if (!quote.value) {
    errorMsg.value = quoteLoadError.value || 'Chưa tải được giá. Vui lòng thử lại.';
    return;
  }

  const err = validateContact(true);
  if (err) { errorMsg.value = err; return; }

  submitting.value = true;
  try {
    const typedCoupon = form.coupon_code.trim();
    if (typedCoupon !== (appliedCoupon.code || '')) {
      if (!typedCoupon) {
        resetCoupon();
        couponStatus.value = null;
      } else {
        const couponOk = await applyCoupon();
        if (!couponOk) {
          submitting.value = false;
          return;
        }
      }
    }

    const body: CreateOrderRequest = {
      customer: {
        phone: form.phone.trim(),
        name: form.name.trim(),
        email: form.email.trim() || null,
      },
      items: [{
        room_id: selection.roomId!,
        booking_type: selection.bookingType,
        checkin: search.checkin,
        checkout: search.checkout,
        adults: search.adults,
        child_ages: search.childAges.slice(),
        user_rooms: search.userRooms,
      }],
      customer_note: form.customer_note.trim() || null,
      // Direct bank transfer is the only supported payment flow. Keep the request
      // field for compatibility with older API clients and normalize the value.
      payment_method: 'bank_transfer',
    };
    if (appliedCoupon.code) body.coupon_code = appliedCoupon.code;
    if (isCombo.value) {
      body.pickup = { address: form.pickupAddress.trim() };
      body.dropoff = { address: form.dropoffAddress.trim() };
    }
    if (vatEnabled.value) {
      body.customer.vat = {
        company_name: form.vat.company_name.trim() || null,
        tax_code: form.vat.tax_code.trim() || null,
        address: form.vat.address.trim() || null,
        email: form.vat.email.trim() || null,
      };
    }

    const data = await api.post<CreateOrderResponse>('public/orders', body, { idempotencyKey: idemKey.value });
    idemKey.value = uuidv4();

    // GTM: đơn combo đã được server xác nhận (201) → booking_combo_success, 1 lần/mã đơn.
    const pushed = isCombo.value && pushBookingComboSuccess({
      orderCode: data.code,
      hotelSlug: hotel.slug,
      hotelName: hotel.name,
      value: Number(data.total || 0),
    });

    // Direct bank transfer: the success page renders the server-provided
    // account/QR instructions and polls payment_status for the webhook result.
    // Payment details are fetched from the order lookup as bank-transfer instructions.
    // Chuyển khoản / đơn 0đ → về trang xem đơn (chờ beacon kịp gửi nếu vừa bắn event).
    // Kèm slug khách sạn để trang thành công giữ được danh tính sản phẩm cho tracking.
    // KHÔNG dùng tên `hotel`: WP coi `?hotel=<slug>` là query var của CPT hotel →
    // redirect_canonical 301 thẳng sang trang khách sạn, trang thành công không load.
    const successUrl = window.VieRest?.successUrl || '/dat-phong-thanh-cong/';
    const params: Record<string, string> = { code: data.code, phone: form.phone.trim() };
    if (hotel.slug) params.hotel_slug = hotel.slug;
    const target = successUrl + '?' + new URLSearchParams(params).toString();
    afterTrackingFlush(pushed, () => { window.location.href = target; });
  } catch (e: any) {
    const errs = e?.errors || [];
    // Mã bị server từ chối ở bước tạo đơn (hết lượt / vừa bị dùng) → bỏ mã và
    // tính lại tổng, không để khách nhìn thấy mức giá 0đ của mã không còn hiệu lực.
    if (errs.some((er: any) => er.code === 'coupon_invalid')) {
      resetCoupon();
      couponStatus.value = {
        text: errs
          .filter((er: any) => er.code === 'coupon_invalid')
          .map((er: any) => er.message)
          .join('. '),
        kind: 'err',
      };
    }
    // Hết phòng lúc tạo đơn → KHÔNG báo lỗi cụt, chuyển form sang "yêu cầu đặt phòng"
    // (giữ nguyên thông tin khách đã nhập). Lần bấm tiếp theo sẽ gửi qua quote-inquiry.
    if (errs.some((er: any) => er.code === 'stock_unavailable')) {
      stockUnavailable.value = true;
      errorMsg.value = '';
      submitting.value = false;
      return;
    }
    if (errs.some((er: any) => er.code === 'requires_quote')) {
      quoteForcedInquiry.value = true;
      errorMsg.value = '';
      submitting.value = false;
      return;
    }
    errorMsg.value = errs.map((er: any) => er.message).join('. ') || 'Đặt phòng thất bại';
    submitting.value = false;
  }
}

async function submitInquiry() {
  if (submitting.value) return;
  const err = validateContact(false);
  if (err) { errorMsg.value = err; return; }

  const body: QuoteInquiryRequest = {
    customer: {
      phone: form.phone.trim(),
      name: form.name.trim(),
      email: form.email.trim() || null,
    },
    note: form.customer_note.trim() || null,
    item: {
      room_id: selection.roomId!,
      booking_type: selection.bookingType,
      checkin: search.checkin,
      checkout: search.checkout,
      adults: search.adults,
      child_ages: search.childAges.slice(),
      user_rooms: search.userRooms,
    },
  };

  submitting.value = true;
  try {
    await api.post<QuoteInquiryResponse>('public/quote-inquiries', body);
    inquirySent.value = true;
    // Meta Pixel: khách gửi yêu cầu báo giá → Lead.
    fbTrack('Lead', {
      content_category: 'quote_inquiry',
      content_name: room.value?.name || '',
      content_type: selection.bookingType === 'combo' ? 'combo' : 'room',
    });
  } catch (e: any) {
    errorMsg.value = (e?.errors || []).map((er: any) => er.message).join('. ') || 'Gửi yêu cầu thất bại';
  } finally {
    submitting.value = false;
  }
}
</script>

<template>
  <section v-if="room" class="vh-checkout" data-vh-checkout>
    <!-- Thank-you state after inquiry submitted -->
    <div v-if="inquirySent" class="vh-inquiry-success">
      <i class="pi pi-check-circle vh-inquiry-success-icon" />
      <h2 class="vh-section-title vh-inquiry-success-title">{{ isSoldOut ? 'Đã gửi yêu cầu đặt phòng' : 'Đã gửi yêu cầu báo giá' }}</h2>
      <p>Cảm ơn <strong>{{ form.name }}</strong>! Vie Lim sẽ liên hệ lại số <strong>{{ form.phone }}</strong> trong thời gian sớm nhất để {{ isSoldOut ? 'sắp xếp phòng hoặc gợi ý phương án phù hợp' : 'tư vấn và báo giá chi tiết' }}.</p>
      <p class="vh-muted">Đặt phòng khác hoặc đóng trình duyệt — bạn không cần thao tác thêm.</p>
      <Button label="Chọn phòng khác" icon="pi pi-arrow-left" severity="secondary" outlined @click="changeRoom" />
    </div>

    <template v-else>
      <h2 class="vh-section-title">
        <i :class="['pi', isQuoteMode ? 'pi-comments' : 'pi-check-circle']" />
        {{ isSoldOut ? 'Liên hệ đặt phòng' : (isQuoteMode ? 'Gửi yêu cầu báo giá' : 'Hoàn tất đặt phòng') }}
      </h2>
      <div class="vh-progress">
        <span class="vh-step vh-step-done">1. Phòng đã chọn</span>
        <span class="vh-step vh-step-active">
          2. {{ isQuoteMode ? 'Thông tin liên hệ' : 'Thông tin &amp; Thanh toán' }}
        </span>
      </div>

      <div class="vh-picked">
        <div class="vh-picked-info">
          <strong>
            <i :class="['pi', selection.bookingType === 'combo' ? 'pi-car' : 'pi-key']" />
            {{ room.name }} · {{ selection.bookingType === 'combo' ? 'Combo' : 'Chỉ phòng' }}
          </strong>
          <span>{{ formatDateVN(search.checkin) }} → {{ formatDateVN(search.checkout) }} · {{ search.adults }} người lớn{{ search.childAges.length ? ', ' + search.childAges.length + ' trẻ em' : '' }}</span>
        </div>
        <Button label="Đổi phòng" icon="pi pi-pencil" severity="secondary" text size="small" @click="changeRoom" />
      </div>

      <!-- Đổi nhanh loại đặt phòng/combo ngay tại đây -->
      <div class="vh-type-switch">
        <SelectButton
          :model-value="selection.bookingType"
          :options="typeOptions"
          option-label="label"
          option-value="value"
          :allow-empty="false"
          @update:model-value="switchType"
        />
      </div>

      <div v-if="isQuoteMode" class="vh-inquiry-note">
        <i class="pi pi-info-circle" />
        <span v-if="isSoldOut">Phòng đã hết cho ngày bạn chọn — để lại thông tin, Vie Lim sẽ liên hệ sắp xếp hoặc gợi ý phương án phù hợp.</span>
        <span v-else>Cấu hình bạn chọn vượt giá niêm yết — vui lòng để lại thông tin, Vie Lim sẽ liên hệ báo giá phù hợp.</span>
      </div>

      <div v-if="quoteMissing" class="vh-inquiry-note" role="status">
        <i :class="['pi', quoteBusy ? 'pi-spin pi-spinner' : 'pi-exclamation-triangle']" />
        <span v-if="quoteBusy">Đang tính giá cho lựa chọn của bạn…</span>
        <span v-else>{{ quoteLoadError || 'Chưa tải được giá cho lựa chọn này. Vui lòng thử lại hoặc đổi loại đặt.' }}</span>
        <Button
          v-if="!quoteBusy && selection.roomId"
          type="button"
          label="Tính lại giá"
          icon="pi pi-refresh"
          severity="secondary"
          size="small"
          outlined
          @click="retryQuote"
        />
      </div>

      <form v-else class="vh-checkout-form" novalidate @submit="submitOrder">
        <fieldset class="vh-fieldset">
          <legend><i class="pi pi-user" /> Thông tin liên hệ</legend>
          <div class="vh-form-row">
            <div class="vh-field">
              <label for="vh-cust-name">Họ và tên <em>*</em></label>
              <InputText id="vh-cust-name" v-model="form.name" autocomplete="name" fluid />
            </div>
            <div class="vh-field">
              <label for="vh-cust-phone">Số điện thoại <em>*</em></label>
              <InputText id="vh-cust-phone" v-model="form.phone" autocomplete="tel" inputmode="tel" fluid />
            </div>
          </div>
          <div class="vh-field">
            <label for="vh-cust-email">Email <small>(để nhận xác nhận)</small></label>
            <InputText id="vh-cust-email" v-model="form.email" autocomplete="email" fluid />
          </div>
          <div class="vh-field">
            <label for="vh-cust-note">Ghi chú</label>
            <Textarea
              id="vh-cust-note"
              v-model="form.customer_note"
              rows="2"
              :placeholder="isQuoteMode ? 'Mô tả thêm nhu cầu của bạn (số khách thực tế, dịch vụ kèm theo…)' : 'Yêu cầu đặc biệt...'"
              fluid
            />
          </div>
        </fieldset>

        <!-- Đưa đón: chỉ hiện cho đơn combo (đã gồm xe limousine khứ hồi) -->
        <fieldset v-if="!isQuoteMode && isCombo" class="vh-fieldset">
          <legend><i class="pi pi-car" /> Thông tin đưa đón</legend>
          <div class="vh-field">
            <label for="vh-pickup-address">Điểm đón <em>*</em></label>
            <InputText
              id="vh-pickup-address"
              v-model="form.pickupAddress"
              placeholder="Địa chỉ đón khách (số nhà, đường, phường, tỉnh/thành)"
              fluid
            />
          </div>
          <div class="vh-field">
            <label for="vh-dropoff-address">Điểm trả <em>*</em></label>
            <Select
              input-id="vh-dropoff-address"
              v-model="form.dropoffAddress"
              :options="DROPOFF_OPTIONS"
              placeholder="Chọn điểm trả"
              fluid
            />
          </div>
        </fieldset>

        <!-- Hóa đơn VAT: tích để mở phần điền thông tin -->
        <fieldset v-if="!isQuoteMode" class="vh-fieldset">
          <legend><i class="pi pi-file-edit" /> Hóa đơn VAT</legend>
          <label for="vh-vat-toggle" class="vh-check-row" style="display:flex;align-items:center;gap:8px;cursor:pointer;">
            <Checkbox v-model="vatEnabled" :binary="true" input-id="vh-vat-toggle" />
            <span>Tôi cần xuất hóa đơn VAT (tích để điền thông tin)</span>
          </label>
          <template v-if="vatEnabled">
            <div class="vh-form-row" style="margin-top:12px;">
              <div class="vh-field">
                <label for="vh-vat-company">Tên công ty <em>*</em></label>
                <InputText id="vh-vat-company" v-model="form.vat.company_name" fluid />
              </div>
              <div class="vh-field">
                <label for="vh-vat-tax">Mã số thuế <em>*</em></label>
                <InputText id="vh-vat-tax" v-model="form.vat.tax_code" inputmode="numeric" fluid />
              </div>
            </div>
            <div class="vh-field">
              <label for="vh-vat-address">Địa chỉ công ty</label>
              <InputText id="vh-vat-address" v-model="form.vat.address" fluid />
            </div>
            <div class="vh-field">
              <label for="vh-vat-email">Email nhận hóa đơn</label>
              <InputText id="vh-vat-email" v-model="form.vat.email" autocomplete="email" fluid />
            </div>
          </template>
        </fieldset>

        <!-- Coupon + Payment chỉ hiện khi không phải chế độ báo giá -->
        <fieldset v-if="!isQuoteMode" class="vh-fieldset">
          <legend><i class="pi pi-tag" /> Mã giảm giá</legend>
          <div class="vh-inline-group">
            <InputText
              id="vh-coupon-code"
              v-model="form.coupon_code"
              aria-label="Mã giảm giá"
              placeholder="Nhập mã (nếu có)"
              :disabled="couponLoading"
              fluid
              @keydown.enter.prevent="applyCoupon"
            />
            <Button
              type="button"
              label="Áp dụng"
              severity="secondary"
              outlined
              :loading="couponLoading"
              :disabled="couponLoading"
              @click="applyCoupon"
            />
            <Button
              v-if="appliedCoupon.code || form.coupon_code.trim()"
              type="button"
              label="Bỏ mã"
              severity="secondary"
              text
              :disabled="couponLoading"
              @click="removeCoupon"
            />
          </div>
          <div v-if="couponStatus" class="vh-coupon-status" :class="couponStatus.kind === 'ok' ? 'vh-coupon-ok' : 'vh-coupon-err'">
            <i :class="['pi', couponStatus.kind === 'ok' ? 'pi-check' : 'pi-times']" />
            {{ couponStatus.text }}
          </div>
        </fieldset>

        <fieldset v-if="!isQuoteMode" class="vh-fieldset">
          <legend><i class="pi pi-credit-card" /> Phương thức thanh toán</legend>
          <div class="vh-pay-option vh-pay-picked" role="status">
            <i class="pi pi-qrcode" aria-hidden="true" />
            <span>
              <strong>Chuyển khoản ngân hàng qua QR</strong>
              <small>Thông tin tài khoản và mã QR sẽ hiển thị ngay sau khi đặt phòng.</small>
            </span>
          </div>
        </fieldset>

        <div v-if="errorMsg" class="vh-error">
          <i class="pi pi-exclamation-triangle" /> {{ errorMsg }}
        </div>

        <div class="vh-submit-row">
          <Button
            type="submit"
            :label="submitting
              ? 'Đang xử lý…'
              : (isSoldOut ? 'Gửi yêu cầu đặt phòng' : (isQuoteMode ? 'Gửi yêu cầu báo giá' : 'Xác nhận & Thanh toán'))"
            :icon="isQuoteMode ? 'pi pi-send' : 'pi pi-arrow-right'"
            icon-pos="right"
            size="large"
            :loading="submitting"
            :disabled="submitting"
          />
        </div>
      </form>
    </template>
  </section>
</template>
