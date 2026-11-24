import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';

const routeState = vi.hoisted(() => ({ query: {} as Record<string, string> }));
const mocks = vi.hoisted(() => ({
  getDraft: vi.fn(),
  quote: vi.fn(),
  validateCoupon: vi.fn(),
  create: vi.fn(),
  push: vi.fn(),
  warn: vi.fn(),
  error: vi.fn(),
  apiError: vi.fn(),
}));

vi.mock('vue-router', () => ({
  useRoute: () => ({ query: routeState.query }),
  useRouter: () => ({ push: mocks.push, replace: vi.fn() }),
}));
vi.mock('@/stores/ui.store', () => ({ useUIStore: () => ({ setBreadcrumb: vi.fn() }) }));
vi.mock('@/stores/lookup.store', () => ({
  ORDER_SOURCES: [{ label: 'Báo giá', value: 'booking_quote' }, { label: 'Admin', value: 'admin' }],
  labelSource: (v: string) => (v === 'booking_quote' ? 'Báo giá' : v),
  useLookupStore: () => ({
    rooms: [
      { id: 1, hotel_id: 10, name: 'Deluxe' },
      { id: 2, hotel_id: 10, name: 'Suite' },
    ],
    hotelById: () => ({ id: 10, name: 'Grand Hotel' }),
    ensureLoaded: vi.fn(),
  }),
}));
vi.mock('@/composables/useNotify', () => ({
  useNotify: () => ({ success: vi.fn(), warn: mocks.warn, error: mocks.error, apiError: mocks.apiError }),
}));
vi.mock('@/api/orders.api', () => ({
  ordersApi: {
    getDraft: mocks.getDraft,
    create: mocks.create,
    saveDraft: vi.fn(),
    updateDraft: vi.fn(),
    deleteDraft: vi.fn(),
  },
}));
vi.mock('@/api/quote.api', () => ({
  quoteApi: { quote: mocks.quote },
  couponsApi: { validate: mocks.validateCoupon },
}));
vi.mock('@/api/customers.api', () => ({
  customersApi: { list: vi.fn().mockResolvedValue({ data: [] }) },
}));

import OrderCreateView from './OrderCreateView.vue';

function makeBreakdown(subtotal: number) {
  return {
    num_rooms: 1, nights: 2, effective_adults: 2, effective_children: 0, extra_adult_beds: 0,
    seat_count: 0, billable_seats: 0, free_child_seats: 0, nightly: [], child_assessments: [],
    room_subtotal: subtotal, extra_adult_subtotal: 0, child_surcharge_total: 0,
    ticket_subtotal: 0, subtotal, discount: 0, total: subtotal,
    requires_quote: false, messages: [], unavailable_date: null,
  };
}

async function mountView() {
  const wrapper = mount(OrderCreateView, {
    global: {
      stubs: {
        PageHeader: { template: '<div><slot /></div>' },
        Steps: true,
        Card: { template: '<div><slot name="content" /><slot name="footer" /></div>' },
        Button: true, InputText: true, InputNumber: true, Select: true,
        DatePicker: true, Textarea: true, Chips: true,
        Message: { template: '<div><slot /></div>' },
        ProgressSpinner: true,
      },
    },
  });
  await flushPromises();
  return wrapper;
}

describe('OrderCreateView', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    routeState.query = {};
  });

  it('quotes all items in multi-item draft, validates coupon on sum, and renders all items on step 4', async () => {
    routeState.query = { draft: '55' };
    const item1 = { room_id: 1, booking_type: 'room', checkin: '2026-10-01', checkout: '2026-10-03', adults: 2, child_ages: [], user_rooms: 1 };
    const item2 = { room_id: 2, booking_type: 'combo', checkin: '2026-10-01', checkout: '2026-10-03', adults: 2, child_ages: [], user_rooms: 1 };
    mocks.getDraft.mockResolvedValueOnce({
      data: {
        id: 55,
        draft_payload: {
          stepIndex: 4,
          wizard: {
            customer: { phone: '0900000001', name: 'Khách A', email: '' },
            item: item1,
            items: [item1, item2],
            couponCode: '',
            source: 'booking_quote',
            customerNote: 'Yêu cầu tầng cao',
          },
        },
      },
    });
    mocks.quote
      .mockResolvedValueOnce({ data: makeBreakdown(3_000_000) })
      .mockResolvedValueOnce({ data: makeBreakdown(4_000_000) });

    const wrapper = await mountView();
    expect(mocks.quote).toHaveBeenCalledTimes(2);
    const html = wrapper.text();
    expect(html).toContain('Deluxe — Grand Hotel');
    expect(html).toContain('Suite — Grand Hotel');
    expect(html).toContain('7.000.000đ');
    expect(html).toContain('Báo giá');
    expect(html).toContain('Ghi chú:');
  });

  it('resets coupon discount when couponCode changes and blocks nextStep from coupon step until validated', async () => {
    const wrapper = await mountView();
    const vm = wrapper.vm as any;
    mocks.quote.mockResolvedValueOnce({ data: makeBreakdown(5_000_000) });
    vm.wizard.customer = { phone: '0900000001', name: 'Khách A', email: '' };
    vm.wizard.item = { room_id: 1, booking_type: 'room', checkin: '2026-10-01', checkout: '2026-10-03', adults: 2, child_ages: [], user_rooms: 1 };
    await vm.runQuote();

    vm.wizard.couponCode = 'SALE500';
    mocks.validateCoupon.mockResolvedValueOnce({ data: { valid: true, discount: 500_000, messages: [] } });
    await vm.validateCoupon();
    expect(vm.couponDiscount).toBe(500_000);
    expect(vm.couponValid).toBe(true);

    // Edit code without re-validating -> resets discount and blocks advancing from step 2
    vm.wizard.couponCode = 'OTHER';
    await flushPromises();
    expect(vm.couponDiscount).toBe(0);
    expect(vm.couponValid).toBeNull();

    vm.stepIndex = 2;
    vm.nextStep();
    expect(vm.stepIndex).toBe(2);
    expect(mocks.warn).toHaveBeenCalled();
  });

  it('sends booking_quote_id, manual_discount, draft_id and displays quote discount, paid amount, and server-matched total', async () => {
    routeState.query = { draft: '88' };
    const item1 = { room_id: 1, booking_type: 'room', checkin: '2026-10-01', checkout: '2026-10-03', adults: 2, child_ages: [], user_rooms: 1 };
    mocks.getDraft.mockResolvedValueOnce({
      data: {
        id: 88,
        booking_quote_id: 42,
        draft_payload: {
          stepIndex: 4,
          booking_quote_id: 42,
          manual_discount: 350_400,
          quote_paid_amount: 1_500_000,
          wizard: {
            booking_quote_id: 42,
            manual_discount: 350_400,
            quote_discount: 350_400,
            quote_paid_amount: 1_500_000,
            sales_user_id: 9,
            customer: { phone: '0900000002', name: 'Khách Báo Giá', email: 'bg@example.com' },
            item: item1,
            items: [item1],
            couponCode: 'SALE500',
            source: 'booking_quote',
            customerNote: 'Tạo từ báo giá VQ000042',
          },
        },
      },
    });
    mocks.quote.mockResolvedValueOnce({ data: makeBreakdown(5_000_000) });
    mocks.validateCoupon.mockResolvedValueOnce({ data: { valid: true, discount: 500_000, messages: [] } });
    mocks.create.mockResolvedValueOnce({ data: { id: 901, code: 'ORD-901' } });

    const wrapper = await mountView();
    const html = wrapper.text();
    // postCoupon = 5_000_000 - 500_000 = 4_500_000; 4_500_000 - 350_400 = 4_149_600 -> roundVND = 4_150_000; effectiveManual = 350_000
    expect(html).toContain('Giảm giá báo giá:');
    expect(html).toContain('-350.000đ');
    expect(html).toContain('4.150.000đ');
    expect(html).toContain('Đã thanh toán qua báo giá:');
    expect(html).toContain('1.500.000đ');

    const vm = wrapper.vm as any;
    await vm.submit();

    expect(mocks.create).toHaveBeenCalledOnce();
    expect(mocks.create.mock.calls[0][0]).toMatchObject({
      booking_quote_id: 42,
      manual_discount: 350_400,
      draft_id: 88,
      sales_user_id: 9,
      coupon_code: 'SALE500',
    });
    expect(mocks.push).toHaveBeenCalledWith('/orders/901');
  });

  it('caps manual_discount at post-coupon subtotal just like OrderService::create()', async () => {
    routeState.query = { draft: '89' };
    const item1 = { room_id: 1, booking_type: 'room', checkin: '2026-10-01', checkout: '2026-10-03', adults: 2, child_ages: [], user_rooms: 1 };
    mocks.getDraft.mockResolvedValueOnce({
      data: {
        id: 89,
        draft_payload: {
          stepIndex: 4,
          wizard: {
            booking_quote_id: 43,
            manual_discount: 500_000,
            quote_paid_amount: 0,
            customer: { phone: '0900000003', name: 'Khách Capped', email: '' },
            item: item1,
            items: [item1],
            couponCode: 'BIG',
            source: 'booking_quote',
            customerNote: '',
          },
        },
      },
    });
    mocks.quote.mockResolvedValueOnce({ data: makeBreakdown(5_000_000) });
    mocks.validateCoupon.mockResolvedValueOnce({ data: { valid: true, discount: 4_800_000, messages: [] } });

    const wrapper = await mountView();
    const html = wrapper.text();
    expect(html).toContain('-200.000đ');
    expect(html).toContain('0đ');
  });

  it('handles 409 duplicate booking_quote order with Vietnamese message and link to existing order', async () => {
    routeState.query = { draft: '90' };
    const item1 = { room_id: 1, booking_type: 'room', checkin: '2026-10-01', checkout: '2026-10-03', adults: 2, child_ages: [], user_rooms: 1 };
    mocks.getDraft.mockResolvedValueOnce({
      data: {
        id: 90,
        draft_payload: {
          stepIndex: 4,
          wizard: {
            booking_quote_id: 44,
            manual_discount: 100_000,
            quote_paid_amount: 500_000,
            customer: { phone: '0900000004', name: 'Khách Trùng', email: '' },
            item: item1,
            items: [item1],
            couponCode: '',
            source: 'booking_quote',
            customerNote: '',
          },
        },
      },
    });
    mocks.quote.mockResolvedValueOnce({ data: makeBreakdown(3_000_000) });
    mocks.create.mockRejectedValueOnce({
      response: {
        status: 409,
        data: {
          errors: [
            {
              code: 'booking_quote_already_converted',
              field: 'booking_quote_id',
              message: 'Báo giá này đã có đơn hàng hoặc đơn nháp đang hoạt động, không thể tạo trùng.',
              meta: { existing_order_id: 777 },
            },
          ],
        },
      },
    });

    const wrapper = await mountView();
    const vm = wrapper.vm as any;
    await vm.submit();
    await flushPromises();

    expect(mocks.error).toHaveBeenCalledWith(
      'Báo giá đã có đơn hàng',
      'Báo giá này đã có đơn hàng hoặc đơn nháp đang hoạt động, không thể tạo trùng.',
    );
    expect(wrapper.text()).toContain('Báo giá này đã có đơn hàng hoặc đơn nháp đang hoạt động, không thể tạo trùng.');
    const link = wrapper.find('.duplicate-order-link');
    expect(link.exists()).toBe(true);
    expect(link.text()).toContain('Xem đơn hàng #777');
    await link.trigger('click');
    expect(mocks.push).toHaveBeenCalledWith('/orders/777');
  });

  it('sends user_email to coupon validate, resets couponValid on email change, and lets staff advance when coupon fails (R2A-2)', async () => {
    const wrapper = await mountView();
    const vm = wrapper.vm as any;
    mocks.quote.mockResolvedValueOnce({ data: makeBreakdown(5_000_000) });
    vm.wizard.customer = { id: null, phone: '0900000001', name: 'Khách A', email: '  khach@example.com  ' };
    vm.wizard.item = { room_id: 1, booking_type: 'room', checkin: '2026-10-01', checkout: '2026-10-03', adults: 2, child_ages: [], user_rooms: 1 };
    await vm.runQuote();

    vm.wizard.couponCode = 'PERUSER';
    mocks.validateCoupon.mockResolvedValueOnce({ data: { valid: true, discount: 200_000, messages: [] } });
    await vm.validateCoupon();

    expect(mocks.validateCoupon).toHaveBeenCalledWith(expect.objectContaining({
      code: 'PERUSER',
      user_email: 'khach@example.com',
    }));
    expect(vm.couponValid).toBe(true);

    // Changing email resets couponValid to null
    vm.wizard.customer.email = 'other@example.com';
    await flushPromises();
    expect(vm.couponValid).toBeNull();
    expect(vm.couponDiscount).toBe(0);

    // Failed coupon shows Vietnamese error + hint, and Step 2 nextStep does NOT hard-block
    vm.wizard.customer.email = '';
    mocks.validateCoupon.mockResolvedValueOnce({
      data: { valid: false, discount: 0, messages: ['Mã yêu cầu email'] },
    });
    await vm.validateCoupon();
    expect(vm.couponValid).toBe(false);
    vm.stepIndex = 2;
    await flushPromises();
    expect(wrapper.text()).toContain('Mã yêu cầu email');
    expect(wrapper.text()).toContain('nhập email khách hàng');

    vm.nextStep();
    expect(vm.stepIndex).toBe(3);
    expect(vm.wizard.couponCode).toBe('');
  });

  it('preserves customer_id and draft_payload quote metadata when saving an order draft (R2A-6)', async () => {
    routeState.query = { draft: '91' };
    const item1 = { room_id: 1, booking_type: 'room', checkin: '2026-10-01', checkout: '2026-10-03', adults: 2, child_ages: [], user_rooms: 1 };
    mocks.getDraft.mockResolvedValueOnce({
      data: {
        id: 91,
        customer_id: 42,
        booking_quote_id: 45,
        draft_payload: {
          stepIndex: 0,
          customer_id: 42,
          quote_code: 'VQ000045',
          quote_public_id: 'pub45',
          quote_receipts: [{ id: 1 }],
          wizard: {
            booking_quote_id: 45,
            customer: { phone: '0900000005', name: 'Khách Quote', email: '' },
            item: item1,
            items: [item1],
            couponCode: '',
            source: 'booking_quote',
            customerNote: '',
          },
        },
      },
    });
    mocks.quote.mockResolvedValueOnce({ data: makeBreakdown(2_000_000) });

    const { ordersApi } = await import('@/api/orders.api');
    const updateSpy = vi.mocked(ordersApi.updateDraft).mockResolvedValueOnce({ data: { id: 91 } as any });

    const wrapper = await mountView();
    const vm = wrapper.vm as any;
    await vm.saveDraft();

    expect(updateSpy).toHaveBeenCalledWith(91, expect.objectContaining({
      customer_id: 42,
      draft_payload: expect.objectContaining({
        customer_id: 42,
        quote_code: 'VQ000045',
        quote_public_id: 'pub45',
        quote_receipts: [{ id: 1 }],
      }),
    }));
  });
});
