import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';

const routeState = vi.hoisted(() => ({ name: 'booking-quotes-new', params: {} as Record<string, string> }));
const authState = vi.hoisted(() => ({ canMutate: true }));
const mocks = vi.hoisted(() => ({
  get: vi.fn(),
  create: vi.fn(),
  update: vi.fn(),
  publish: vi.fn(),
  resolvePaymentReview: vi.fn(),
  confirmRequire: vi.fn(),
  success: vi.fn(),
  warn: vi.fn(),
  apiError: vi.fn(),
  replace: vi.fn(),
  push: vi.fn(),
  copy: vi.fn(),
  quote: vi.fn(),
}));

vi.mock('vue-router', () => ({
  useRoute: () => ({ name: routeState.name, params: routeState.params }),
  useRouter: () => ({ replace: mocks.replace, push: mocks.push }),
}));
vi.mock('primevue/useconfirm', () => ({ useConfirm: () => ({ require: mocks.confirmRequire }) }));
vi.mock('@/api/bookingQuotes.api', () => ({
  bookingQuotesApi: {
    get: mocks.get, create: mocks.create, update: mocks.update, publish: mocks.publish,
    resolvePaymentReview: mocks.resolvePaymentReview,
    duplicate: vi.fn(), revoke: vi.fn(), orderDraft: vi.fn(),
  },
}));
vi.mock('@/api/quote.api', () => ({ quoteApi: { quote: mocks.quote } }));
vi.mock('@/composables/useNotify', () => ({
  useNotify: () => ({ success: mocks.success, warn: mocks.warn, apiError: mocks.apiError }),
}));
vi.mock('@/stores/ui.store', () => ({ useUIStore: () => ({ setBreadcrumb: vi.fn() }) }));
vi.mock('@/stores/auth.store', () => ({ useAuthStore: () => ({ can: () => authState.canMutate }) }));
vi.mock('@/stores/lookup.store', () => ({ useLookupStore: () => ({ rooms: [], roomById: () => undefined, hotelById: () => undefined, ensureLoaded: vi.fn() }) }));

import BookingQuoteDetailView from './BookingQuoteDetailView.vue';

const draft = {
  id: 7,
  public_id: 'a'.repeat(32),
  code: 'VQ000007',
  sales_user_id: 3,
  status: 'draft',
  effective_status: 'draft',
  payment_status: 'unpaid',
  customer_name: 'Nguyễn Văn A',
  customer_phone: '0900000000',
  customer_email: '',
  title: 'Xe Hà Nội – Hạ Long',
  image_url: '',
  greeting: 'Xin chào',
  trip_start: null,
  trip_end: null,
  description: '',
  inclusions: '',
  exclusions: '',
  terms: '',
  contact_name: 'Vie Limo',
  contact_phone: '0900000000',
  contact_zalo: '0900000000',
  lines: [{ label: 'Xe riêng', quantity: 1, unit: 'chuyến', unit_price: 2_000_000, line_total: 2_000_000 }],
  discount: 0,
  deposit_type: 'percent',
  deposit_value: 30,
  subtotal: 2_000_000,
  total: 2_000_000,
  deposit_amount: 600_000,
  paid_amount: 0,
  remaining_amount: 2_000_000,
  due_amount: 600_000,
  payment_review: false,
  valid_until: '2026-09-29 23:59:00',
  expires_at: '2026-09-29T23:59:00+07:00',
  can_checkout: false,
  public_url: '',
  brand: null,
  published_at: null,
  created_at: '2026-09-22 10:00:00',
  updated_at: '2026-09-22 10:00:00',
  payments: [],
  items: [],
} as const;

async function mountView(customButtonStub = false) {
  const wrapper = mount(BookingQuoteDetailView, {
    global: {
      directives: { tooltip: () => undefined },
      stubs: {
        PageHeader: { template: '<header><slot /></header>' },
        Button: customButtonStub
          ? { props: ['label', 'disabled', 'loading'], emits: ['click'], template: '<button type="button" :disabled="disabled" :data-loading="loading" @click="$emit(\'click\')">{{ label }}</button>' }
          : true,
        InputText: true, InputNumber: true, Textarea: true,
        DatePicker: true, Select: true, Chips: true, Tag: true, Message: { template: '<div><slot /></div>' },
        ProgressSpinner: true, DataTable: true, Column: true,
        BookingQuotePreview: {
          props: ['model', 'quote', 'amounts', 'lines'],
          template: '<div class="preview-stub">{{ amounts?.subtotal }}|{{ lines?.[0]?.line_total }}</div>',
        },
      },
    },
  });
  await flushPromises();
  return wrapper;
}

describe('BookingQuoteDetailView', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    routeState.name = 'booking-quotes-new';
    routeState.params = {};
    authState.canMutate = true;
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: mocks.copy } });
    mocks.create.mockResolvedValue({ data: { ...draft } });
    mocks.update.mockResolvedValue({ data: { ...draft } });
    mocks.publish.mockResolvedValue({
      data: { ...draft, status: 'published', effective_status: 'published', public_url: 'https://vielimousine.com/booking/' + 'a'.repeat(32) },
    });
    mocks.copy.mockResolvedValue(undefined);
    mocks.quote.mockResolvedValue({ data: {
      num_rooms: 1, nights: 2, effective_adults: 2, effective_children: 0, extra_adult_beds: 0,
      seat_count: 0, billable_seats: 0, free_child_seats: 0, nightly: [], child_assessments: [],
      room_subtotal: 2_000_000, extra_adult_subtotal: 0, child_surcharge_total: 0,
      ticket_subtotal: 0, subtotal: 2_000_000, discount: 0, total: 2_000_000,
      requires_quote: false, messages: [], unavailable_date: null,
    } });
  });

  it('recognizes the named new route when params.id is absent', async () => {
    const wrapper = await mountView();
    expect(wrapper.text()).toContain('Khách hàng');
    expect(wrapper.text()).not.toContain('Không tải được báo giá');
    expect(mocks.get).not.toHaveBeenCalled();
  });

  it('creates a draft using editable fields', async () => {
    const wrapper = await mountView();
    const vm = wrapper.vm as unknown as { form: typeof draft; selection: any; persistDraft: () => Promise<unknown> };
    vm.form.customer_name = draft.customer_name;
    vm.form.title = draft.title;
    vm.selection = { room_id: 9, booking_type: 'room', checkin: '2026-09-25', checkout: '2026-09-27', adults: 2, child_ages: [], user_rooms: 0 };
    await vm.persistDraft();
    expect(mocks.create).toHaveBeenCalledOnce();
    expect(mocks.create.mock.calls[0][0]).not.toHaveProperty('total');
    expect(mocks.replace).toHaveBeenCalledWith('/booking-quotes/7');
  });

  it('publishes the saved draft and copies the server public URL', async () => {
    const wrapper = await mountView();
    const vm = wrapper.vm as unknown as { form: typeof draft; selection: any; persistDraft: () => Promise<unknown>; publishQuote: () => Promise<void> };
    vm.form.customer_name = draft.customer_name;
    vm.form.title = draft.title;
    vm.selection = { room_id: 9, booking_type: 'room', checkin: '2026-09-25', checkout: '2026-09-27', adults: 2, child_ages: [], user_rooms: 0 };
    await vm.persistDraft();
    await vm.publishQuote();
    expect(mocks.update).toHaveBeenCalledOnce();
    expect(mocks.publish).toHaveBeenCalledWith(7);
    expect(mocks.copy).toHaveBeenCalledWith('https://vielimousine.com/booking/' + 'a'.repeat(32));
  });

  it('sends the same item selection fields as Orders to the price preview', async () => {
    const wrapper = await mountView();
    const vm = wrapper.vm as any;
    vm.selection = { room_id: 9, booking_type: 'combo', checkin: '2026-09-25', checkout: '2026-09-27', adults: 2, child_ages: ['5'], user_rooms: 1 };
    await vm.runQuote();
    expect(mocks.quote).toHaveBeenCalledWith({ room_id: 9, booking_type: 'combo', checkin: '2026-09-25', checkout: '2026-09-27', adults: 2, child_ages: [5], user_rooms: 1 });
  });

  it('does not save while a price request is pending', async () => {
    const wrapper = await mountView();
    const vm = wrapper.vm as any;
    vm.pricingPending = true;
    await vm.persistDraft();
    expect(mocks.create).not.toHaveBeenCalled();
  });

  it('ignores a stale price response after the selection changes', async () => {
    const wrapper = await mountView();
    const vm = wrapper.vm as any;
    let resolveFirst!: (value: unknown) => void;
    let resolveSecond!: (value: unknown) => void;
    mocks.quote
      .mockImplementationOnce(() => new Promise((resolve) => { resolveFirst = resolve; }))
      .mockImplementationOnce(() => new Promise((resolve) => { resolveSecond = resolve; }));
    vm.selection = { room_id: 9, booking_type: 'room', checkin: '2026-09-25', checkout: '2026-09-27', adults: 2, child_ages: [], user_rooms: 0 };
    const first = vm.runQuote();
    vm.selection = { room_id: 10, booking_type: 'room', checkin: '2026-09-26', checkout: '2026-09-28', adults: 2, child_ages: [], user_rooms: 0 };
    const second = vm.runQuote();
    resolveFirst({ data: { subtotal: 100, total: 100, messages: [], requires_quote: false } });
    resolveSecond({ data: { subtotal: 200, total: 200, messages: [], requires_quote: false } });
    await Promise.all([first, second]);
    expect(vm.pricing.subtotal).toBe(200);
  });

  it('passes live pricing subtotal and preview lines to BookingQuotePreview on unsaved quote', async () => {
    const wrapper = await mountView();
    const vm = wrapper.vm as any;
    mocks.quote.mockResolvedValueOnce({
      data: {
        num_rooms: 1, nights: 2, effective_adults: 2, effective_children: 0, extra_adult_beds: 0,
        seat_count: 0, billable_seats: 0, free_child_seats: 0, nightly: [], child_assessments: [],
        room_subtotal: 5_000_000, extra_adult_subtotal: 0, child_surcharge_total: 0,
        ticket_subtotal: 0, subtotal: 5_000_000, discount: 0, total: 5_000_000,
        requires_quote: false, messages: [], unavailable_date: null,
      },
    });
    vm.selection = { room_id: 9, booking_type: 'room', checkin: '2026-09-25', checkout: '2026-09-27', adults: 2, child_ages: [], user_rooms: 1 };
    await vm.runQuote();
    vm.viewMode = 'preview';
    await flushPromises();
    expect(wrapper.find('.preview-stub').text()).toBe('5000000|5000000');
  });

  it('renders warning banner and review action buttons only when user can mutate, and resolves accept with confirm + loading + refresh', async () => {
    routeState.name = 'booking-quotes-detail';
    routeState.params = { id: '7' };
    const reviewReceipt = {
      id: 501,
      intent_id: 21,
      invoice: 'VQ123',
      transaction_id: 'TX-REVIEW-1',
      received_amount: 600_000,
      order_amount: 500_000,
      currency: 'VND',
      outcome: 'review' as const,
      reason: 'amount_mismatch',
      paid_at: '2026-09-22 11:00:00',
      created_at: '2026-09-22 11:00:00',
    };
    const publishedWithReview = {
      ...draft,
      status: 'published' as const,
      effective_status: 'published' as const,
      payment_status: 'review_required' as const,
      payment_review: false,
      payments: [
        {
          id: 21,
          invoice: 'VQ123',
          purpose: 'deposit' as const,
          expected_amount: 500_000,
          received_amount: 600_000,
          currency: 'VND' as const,
          status: 'review' as const,
          transaction_id: 'TX-REVIEW-1',
          paid_at: '2026-09-22 11:00:00',
          created_at: '2026-09-22 10:55:00',
          receipts: [reviewReceipt],
        },
      ],
    };
    mocks.get.mockResolvedValueOnce({ data: publishedWithReview });

    const wrapper = await mountView(true);
    expect(wrapper.find('.review-warning').exists()).toBe(true);
    expect(wrapper.text()).toContain('Cần đối soát thanh toán');
    const acceptBtn = wrapper.findAll('button').find((b) => b.text() === 'Chấp nhận');
    const dismissBtn = wrapper.findAll('button').find((b) => b.text() === 'Bỏ qua');
    expect(acceptBtn?.exists()).toBe(true);
    expect(dismissBtn?.exists()).toBe(true);

    let resolveApi!: (value: unknown) => void;
    mocks.resolvePaymentReview.mockImplementationOnce(() => new Promise((resolve) => { resolveApi = resolve; }));

    await acceptBtn!.trigger('click');
    expect(mocks.confirmRequire).toHaveBeenCalledOnce();
    const confirmOpts = mocks.confirmRequire.mock.calls[0][0];
    confirmOpts.accept();
    await flushPromises();

    expect(mocks.resolvePaymentReview).toHaveBeenCalledWith(7, { receipt_id: 501, action: 'accept' });
    expect(acceptBtn!.attributes('data-loading')).toBe('true');

    resolveApi({
      data: {
        ...publishedWithReview,
        payment_status: 'deposit_paid',
        payment_review: false,
        paid_amount: 600_000,
        remaining_amount: 1_400_000,
        payments: [
          {
            ...publishedWithReview.payments[0],
            status: 'paid',
            receipts: [{ ...reviewReceipt, outcome: 'accepted' }],
          },
        ],
      },
    });
    await flushPromises();

    expect(wrapper.find('.review-warning').exists()).toBe(false);
    expect(wrapper.find('.review-receipts').exists()).toBe(false);
    expect(mocks.success).toHaveBeenCalledWith('Đã chấp nhận khoản thanh toán');

    // Read-only user cannot see accept/dismiss buttons
    authState.canMutate = false;
    mocks.get.mockResolvedValueOnce({ data: { ...publishedWithReview, payment_review: true } });
    const roWrapper = await mountView(true);
    expect(roWrapper.find('.review-warning').exists()).toBe(true);
    expect(roWrapper.findAll('button').some((b) => b.text() === 'Chấp nhận' || b.text() === 'Bỏ qua')).toBe(false);
  });

  it('supports dismiss action and displays error toast when resolvePaymentReview fails', async () => {
    routeState.name = 'booking-quotes-detail';
    routeState.params = { id: '7' };
    const reviewReceipt = {
      id: 502,
      intent_id: 22,
      invoice: 'VQ124',
      transaction_id: 'TX-REVIEW-2',
      received_amount: 300_000,
      order_amount: 600_000,
      currency: 'VND',
      outcome: 'review' as const,
      reason: 'amount_mismatch',
      paid_at: '2026-09-22 12:00:00',
      created_at: '2026-09-22 12:00:00',
    };
    const quoteData = {
      ...draft,
      status: 'published' as const,
      effective_status: 'published' as const,
      payment_status: 'review_required' as const,
      payment_review: true,
      payments: [
        {
          id: 22,
          invoice: 'VQ124',
          purpose: 'deposit' as const,
          expected_amount: 600_000,
          received_amount: 300_000,
          currency: 'VND' as const,
          status: 'review' as const,
          transaction_id: 'TX-REVIEW-2',
          paid_at: '2026-09-22 12:00:00',
          created_at: '2026-09-22 11:55:00',
          receipts: [reviewReceipt],
        },
      ],
    };
    mocks.get.mockResolvedValueOnce({ data: quoteData });

    const wrapper = await mountView(true);
    const dismissBtn = wrapper.findAll('button').find((b) => b.text() === 'Bỏ qua')!;

    mocks.resolvePaymentReview.mockRejectedValueOnce(new Error('Network error'));
    await dismissBtn.trigger('click');
    mocks.confirmRequire.mock.calls[0][0].accept();
    await flushPromises();

    expect(mocks.resolvePaymentReview).toHaveBeenCalledWith(7, { receipt_id: 502, action: 'dismiss' });
    expect(mocks.apiError).toHaveBeenCalled();
    expect(dismissBtn.attributes('data-loading')).toBe('false');
    expect(wrapper.find('.review-warning').exists()).toBe(true);
  });

  it('clears stale server lines and blocks publish when selection changes and repricing fails (R2A-5)', async () => {
    routeState.name = 'booking-quotes-detail';
    routeState.params = { id: '7' };
    const savedItem = { room_id: 9, booking_type: 'room' as const, checkin: '2026-09-25', checkout: '2026-09-27', adults: 2, child_ages: [], user_rooms: 0 };
    mocks.get.mockResolvedValueOnce({
      data: {
        ...draft,
        subtotal: 3_000_000,
        total: 3_000_000,
        items: [savedItem],
        lines: [{ label: 'Room A', quantity: 1, unit: 'gói', unit_price: 3_000_000, line_total: 3_000_000 }],
      },
    });

    const wrapper = await mountView();
    const vm = wrapper.vm as any;
    expect(vm.amounts.subtotal).toBe(3_000_000);

    // Unchanged selection keeps saved lines publishable
    expect(vm.validate(true)).toBe(true);

    // Switch room and fail quote -> clears stale form.lines and blocks publish
    mocks.quote.mockRejectedValueOnce(new Error('Quote error'));
    vm.selection = { ...savedItem, room_id: 10 };
    await vm.runQuote();

    expect(vm.pricing).toBeNull();
    expect(vm.form.lines).toEqual([]);
    expect(vm.amounts.subtotal).toBe(0);
    expect(vm.previewLines).toEqual([]);
    expect(vm.validate(true)).toBe(false);
  });
});
