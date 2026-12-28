import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';

const caps = vi.hoisted(() => ({ value: [] as string[] }));
const mocks = vi.hoisted(() => ({
  byHotel: vi.fn(),
  ordersList: vi.fn(),
  paymentsList: vi.fn(),
  ordersExport: vi.fn(),
  downloadCsv: vi.fn(),
  apiError: vi.fn(),
}));

vi.mock('@/stores/auth.store', () => ({
  useAuthStore: () => ({ can: (c: string) => caps.value.includes(c) }),
}));
vi.mock('@/stores/ui.store', () => ({ useUIStore: () => ({ setBreadcrumb: vi.fn() }) }));
vi.mock('@/stores/lookup.store', () => ({
  ORDER_SOURCES: [{ label: 'Website', value: 'website' }],
  labelSource: (v: string) => v,
  labelPaymentMethod: (v: string) => v,
  labelOrderStatus: (v: string) => v,
  useLookupStore: () => ({
    hotels: [
      { id: 1, name: 'Hotel Alpha' },
      { id: 2, name: 'Hotel Beta' },
      { id: 3, name: 'Vie Hotel' },
      { id: 4, name: 'Vie Hotel 2' },
    ],
    users: [{ id: 10, display_name: 'Sale A', email: 'a@vie.vn' }],
    hotelById: (id: number) => ({
      1: { id: 1, name: 'Hotel Alpha' },
      2: { id: 2, name: 'Hotel Beta' },
      3: { id: 3, name: 'Vie Hotel' },
      4: { id: 4, name: 'Vie Hotel 2' },
    } as Record<number, { id: number; name: string }>)[id],
    userById: (id: number) => (id === 10 ? { id: 10, display_name: 'Sale A', email: 'a@vie.vn' } : undefined),
    displayUser: (id: number) => (id === 10 ? 'Sale A' : `User #${id}`),
    ensureLoaded: vi.fn().mockResolvedValue(undefined),
  }),
}));
vi.mock('@/composables/useNotify', () => ({
  useNotify: () => ({ success: vi.fn(), apiError: mocks.apiError }),
}));
vi.mock('@/composables/useCsvExport', () => ({
  useCsvExport: () => ({ downloadCsv: mocks.downloadCsv }),
}));
vi.mock('@/api/reports.api', () => ({
  reportsApi: { byHotel: mocks.byHotel, ordersExport: mocks.ordersExport },
}));
vi.mock('@/api/orders.api', () => ({ ordersApi: { list: mocks.ordersList } }));
vi.mock('@/api/payments.api', () => ({ paymentsApi: { list: mocks.paymentsList } }));

import RevenueReport from './RevenueReport.vue';
import ByHotelReport from './ByHotelReport.vue';
import ReceivedCashReport from './ReceivedCashReport.vue';
import ReportsView from './ReportsView.vue';
import { countsAsRevenue, netPaidFromPayments } from './reportHelpers';
import type { Order, Payment } from '@/types/order';

const sampleOrders = [
  { id: 1, status: 'confirmed', total: 3_000_000, paid_amount: 1_000_000, cost_total: 0, profit_total: 0, sales_user_id: 10, source: 'website', hotel_names: 'Hotel Alpha', created_at: '2026-11-20 10:00:00' },
  { id: 2, status: 'draft', total: 5_000_000, paid_amount: 0, cost_total: 0, profit_total: 0, sales_user_id: 10, source: 'website', hotel_names: 'Hotel Alpha', created_at: '2026-11-20 11:00:00' },
  { id: 3, status: 'cancelled', total: 2_000_000, paid_amount: 0, cost_total: 0, profit_total: 0, sales_user_id: 10, source: 'website', hotel_names: 'Hotel Beta', created_at: '2026-11-20 12:00:00' },
  { id: 4, status: 'no_show', total: 1_500_000, paid_amount: 0, cost_total: 0, profit_total: 0, sales_user_id: 10, source: 'website', hotel_names: 'Hotel Beta', created_at: '2026-11-20 13:00:00' },
] as unknown as Order[];

describe('Reports fixes', () => {
  // Dữ liệu mẫu nằm trong tháng 11/2026, còn view mặc định theo ngày hiện tại.
  afterEach(() => vi.useRealTimers());
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-11-24T09:00:00') });
    vi.clearAllMocks();
    caps.value = [];
  });

  it('excludes draft, cancelled, and no_show orders from revenue totals (ADM1-17)', () => {
    expect(sampleOrders.filter(countsAsRevenue).map((o) => o.id)).toEqual([1]);

    const wrapper = mount(RevenueReport, {
      props: { orders: sampleOrders },
      global: {
        stubs: {
          Card: { template: '<div><slot name="title" /><slot name="content" /></div>' },
          Chart: true,
          Button: true,
        },
      },
    });
    expect(wrapper.text()).toContain('3.000.000đ');
    expect(wrapper.text()).not.toContain('8.000.000đ');
  });

  it('hides cost and profit UI in RevenueReport and ByHotelReport when lacking vie_manage_pricing (ADM1-16)', async () => {
    caps.value = ['vie_view_reports'];
    const rev = mount(RevenueReport, {
      props: { orders: sampleOrders },
      global: {
        stubs: {
          Card: { template: '<div><slot name="title" /><slot name="content" /></div>' },
          Chart: true,
          Button: true,
        },
      },
    });
    expect(rev.text()).not.toContain('Lợi nhuận');
    expect(rev.text()).not.toContain('Chi phí');

    mocks.byHotel.mockResolvedValueOnce({
      data: [{ hotel_id: 1, hotel_name: 'Hotel Alpha', orders: 1, revenue: 3_000_000, cost: 0, profit: 0 }],
    });
    const byHotel = mount(ByHotelReport, {
      props: { dateFrom: '2026-11-01', dateTo: '2026-11-30', hotelIds: [], salesUserIds: [], sources: [] },
      global: {
        stubs: {
          Card: { template: '<div><slot name="title" /><slot name="content" /></div>' },
          DataTable: { template: '<div><slot /></div>' },
          Column: { props: ['header'], template: '<span>{{ header }}</span>' },
          Chart: true,
          Button: true,
          ProgressSpinner: true,
        },
      },
    });
    await flushPromises();
    expect(byHotel.text()).not.toContain('Lợi nhuận');
    expect(byHotel.text()).not.toContain('Giá vốn');
  });

  it('subtracts refunds and voids in ReceivedCashReport (ADM1-18)', () => {
    const payments = [
      { id: 1, order_id: 1, type: 'deposit', amount: 4_000_000, method: 'bank_transfer', created_at: '2026-11-20 10:00:00' },
      { id: 2, order_id: 1, type: 'refund', amount: 4_000_000, method: 'bank_transfer', created_at: '2026-11-20 11:00:00' },
    ] as unknown as Payment[];
    expect(netPaidFromPayments(payments)).toBe(0);

    const wrapper = mount(ReceivedCashReport, {
      props: { payments },
      global: {
        stubs: {
          Card: { template: '<div><slot name="title" /><slot name="content" /></div>' },
          DataTable: true,
          Column: true,
          Chart: true,
          Button: true,
        },
      },
    });
    expect(wrapper.find('.summary-value').text()).toBe('0đ');
  });

  it('filters sibling orders and payments when selectedHotelIds is set in ReportsView (ADM1-19)', async () => {
    mocks.ordersList.mockResolvedValueOnce({ data: sampleOrders });
    mocks.paymentsList.mockResolvedValueOnce({
      data: [
        { id: 1, order_id: 1, type: 'payment', amount: 1_000_000, method: 'cash', created_at: '2026-11-20 10:00:00' },
        { id: 2, order_id: 3, type: 'payment', amount: 2_000_000, method: 'cash', created_at: '2026-11-20 12:00:00' },
      ],
    });
    mocks.byHotel.mockResolvedValueOnce({ data: [] });

    const wrapper = mount(ReportsView, {
      global: {
        stubs: {
          PageHeader: true,
          Select: true,
          MultiSelect: true,
          DatePicker: true,
          Button: true,
          ProgressSpinner: true,
          Tabs: { template: '<div><slot /></div>' },
          TabList: true,
          Tab: true,
          TabPanels: { template: '<div><slot /></div>' },
          TabPanel: { template: '<div><slot /></div>' },
          OverviewReport: true,
          ReceivableReport: true,
          ReceivedCashReport: true,
        },
      },
    });
    await flushPromises();

    const vm = wrapper.vm as any;
    vm.selectedHotelIds = [1];
    await flushPromises();

    expect(vm.filteredOrders.map((o: Order) => o.id)).toEqual([1, 2]);
    expect(vm.filteredPayments.map((p: Payment) => p.id)).toEqual([1]);
  });

  it('keeps in-range paid_at payments of older orders using payment hotel_ids and drops out-of-range paid_at (NEW-1)', async () => {
    mocks.ordersList.mockResolvedValueOnce({ data: [] });
    mocks.paymentsList.mockResolvedValueOnce({
      data: [
        // Payment in range by paid_at for an older order (id 999 not in orders list), hotel_ids [3]
        { id: 101, order_id: 999, type: 'payment', amount: 2_500_000, method: 'bank_transfer', paid_at: '2026-11-15 10:00:00', created_at: '2026-11-15 10:00:00', hotel_ids: [3] },
        // Payment in range by paid_at for another hotel [4]
        { id: 102, order_id: 998, type: 'payment', amount: 1_500_000, method: 'cash', paid_at: '2026-11-18 12:00:00', created_at: '2026-11-18 12:00:00', hotel_ids: [4] },
        // Payment whose created_at is in range, but paid_at is outside range
        { id: 103, order_id: 997, type: 'payment', amount: 900_000, method: 'cash', paid_at: '2026-10-20 09:00:00', created_at: '2026-11-10 09:00:00', hotel_ids: [3] },
      ],
    });
    mocks.byHotel.mockResolvedValueOnce({ data: [] });

    const wrapper = mount(ReportsView, {
      global: {
        stubs: {
          PageHeader: true,
          Select: true,
          MultiSelect: true,
          DatePicker: true,
          Button: true,
          Message: { template: '<div class="msg-stub"><slot /></div>' },
          ProgressSpinner: true,
          Tabs: { template: '<div><slot /></div>' },
          TabList: true,
          Tab: true,
          TabPanels: { template: '<div><slot /></div>' },
          TabPanel: { template: '<div><slot /></div>' },
          OverviewReport: true,
          ReceivableReport: true,
          ReceivedCashReport: true,
        },
      },
    });
    await flushPromises();

    const vm = wrapper.vm as any;
    vm.dateFrom = new Date('2026-11-01T00:00:00');
    vm.dateTo = new Date('2026-11-30T00:00:00');
    await flushPromises();

    // Without hotel filter: keeps both in-range paid_at payments (101, 102), drops out-of-range paid_at (103)
    expect(vm.filteredPayments.map((p: Payment) => p.id)).toEqual([101, 102]);

    // With hotel filter [3]: keeps payment 101 even though order 999 is not in filteredOrders
    vm.selectedHotelIds = [3];
    await flushPromises();
    expect(vm.filteredPayments.map((p: Payment) => p.id)).toEqual([101]);
  });

  it('matches hotel filter by hotel_ids or exact split name equality without substring false positives (ADM1-19)', async () => {
    const orders = [
      { id: 11, status: 'confirmed', total: 1_000_000, paid_amount: 0, cost_total: 0, profit_total: 0, sales_user_id: 10, source: 'website', hotel_names: 'Vie Hotel', created_at: '2026-11-20 10:00:00' },
      { id: 12, status: 'confirmed', total: 2_000_000, paid_amount: 0, cost_total: 0, profit_total: 0, sales_user_id: 10, source: 'website', hotel_names: 'Vie Hotel 2', created_at: '2026-11-20 11:00:00' },
      { id: 13, status: 'confirmed', total: 3_000_000, paid_amount: 0, cost_total: 0, profit_total: 0, sales_user_id: 10, source: 'website', hotel_names: 'Vie Hotel, Vie Hotel 2', created_at: '2026-11-20 12:00:00' },
      // Order with explicit hotel_ids takes precedence over hotel_names
      { id: 14, status: 'confirmed', total: 4_000_000, paid_amount: 0, cost_total: 0, profit_total: 0, sales_user_id: 10, source: 'website', hotel_ids: [4], hotel_names: 'Vie Hotel', created_at: '2026-11-20 13:00:00' },
    ] as unknown as Order[];
    mocks.ordersList.mockResolvedValueOnce({ data: orders });
    mocks.paymentsList.mockResolvedValueOnce({ data: [] });
    mocks.byHotel.mockResolvedValueOnce({ data: [] });

    const wrapper = mount(ReportsView, {
      global: {
        stubs: {
          PageHeader: true,
          Select: true,
          MultiSelect: true,
          DatePicker: true,
          Button: true,
          Message: { template: '<div class="msg-stub"><slot /></div>' },
          ProgressSpinner: true,
          Tabs: { template: '<div><slot /></div>' },
          TabList: true,
          Tab: true,
          TabPanels: { template: '<div><slot /></div>' },
          TabPanel: { template: '<div><slot /></div>' },
          OverviewReport: true,
          ReceivableReport: true,
          ReceivedCashReport: true,
        },
      },
    });
    await flushPromises();

    const vm = wrapper.vm as any;
    vm.selectedHotelIds = [3]; // "Vie Hotel"
    await flushPromises();

    expect(vm.filteredOrders.map((o: Order) => o.id)).toEqual([11, 13]);
  });

  it('handles 403 per endpoint gracefully without global error toast and renders inline notices', async () => {
    mocks.ordersList.mockRejectedValueOnce({ response: { status: 403 } });
    mocks.paymentsList.mockRejectedValueOnce({ response: { status: 403 } });
    mocks.byHotel.mockResolvedValueOnce({
      data: [{ hotel_id: 1, hotel_name: 'Hotel Alpha', orders: 2, revenue: 6_000_000, cost: 0, profit: 0 }],
    });

    const wrapper = mount(ReportsView, {
      global: {
        stubs: {
          PageHeader: true,
          Select: true,
          MultiSelect: true,
          DatePicker: true,
          Button: true,
          Message: { template: '<div class="msg-stub"><slot /></div>' },
          ProgressSpinner: true,
          Tabs: { template: '<div><slot /></div>' },
          TabList: true,
          Tab: true,
          TabPanels: { template: '<div><slot /></div>' },
          TabPanel: { template: '<div><slot /></div>' },
          RevenueReport: true,
          BySourceReport: true,
          BySalesReport: true,
          Card: { template: '<div><slot name="title" /><slot name="content" /></div>' },
          DataTable: true,
          Column: true,
          Chart: true,
          ReceivableReport: true,
          ReceivedCashReport: true,
        },
      },
    });
    await flushPromises();

    expect(mocks.apiError).not.toHaveBeenCalled();
    expect(wrapper.text()).toContain('Bạn không có quyền xem dữ liệu đơn hàng');
    expect(wrapper.text()).toContain('Bạn không có quyền xem dữ liệu giao dịch thanh toán');
    expect(wrapper.text()).toContain('Theo khách sạn');
  });

  it('handles multi-sales filter client-side and filters payments by payment sales_user_id/source without dropping prior-period orders (R2A-4)', async () => {
    const multiSalesOrders = [
      { id: 1, status: 'confirmed', total: 1_000_000, paid_amount: 0, cost_total: 0, profit_total: 0, sales_user_id: 3, source: 'website', hotel_names: 'Hotel Alpha', created_at: '2026-11-20 10:00:00' },
      { id: 2, status: 'confirmed', total: 2_000_000, paid_amount: 0, cost_total: 0, profit_total: 0, sales_user_id: 7, source: 'admin', hotel_names: 'Hotel Alpha', created_at: '2026-11-20 11:00:00' },
      { id: 3, status: 'confirmed', total: 3_000_000, paid_amount: 0, cost_total: 0, profit_total: 0, sales_user_id: 9, source: 'website', hotel_names: 'Hotel Alpha', created_at: '2026-11-20 12:00:00' },
    ] as unknown as Order[];
    const priorOrderPayments = [
      // Order 888 was created in October (not in ordersList), paid in Nov by sales 3, source website
      { id: 201, order_id: 888, type: 'payment', amount: 1_500_000, method: 'bank_transfer', paid_at: '2026-11-05 10:00:00', created_at: '2026-11-05 10:00:00', sales_user_id: 3, source: 'website' },
      // Payment for sales 9 (excluded when filtering [3, 7])
      { id: 202, order_id: 3, type: 'payment', amount: 500_000, method: 'cash', paid_at: '2026-11-06 10:00:00', created_at: '2026-11-06 10:00:00', sales_user_id: 9, source: 'website' },
    ];

    mocks.ordersList.mockResolvedValue({ data: multiSalesOrders });
    mocks.paymentsList.mockResolvedValue({ data: priorOrderPayments });
    mocks.byHotel.mockResolvedValue({ data: [] });

    const wrapper = mount(ReportsView, {
      global: {
        stubs: {
          PageHeader: true,
          Select: true,
          MultiSelect: true,
          DatePicker: true,
          Button: true,
          Message: { template: '<div class="msg-stub"><slot /></div>' },
          ProgressSpinner: true,
          Tabs: { template: '<div><slot /></div>' },
          TabList: true,
          Tab: true,
          TabPanels: { template: '<div><slot /></div>' },
          TabPanel: { template: '<div><slot /></div>' },
          OverviewReport: true,
          ReceivableReport: true,
          ReceivedCashReport: true,
        },
      },
    });
    await flushPromises();

    const vm = wrapper.vm as any;
    vm.dateFrom = new Date('2026-11-01T00:00:00');
    vm.dateTo = new Date('2026-11-30T00:00:00');
    vm.selectedSalesUserIds = [3, 7];
    vm.selectedSources = ['website'];
    await vm.reload();
    await flushPromises();

    const lastOrderCall = mocks.ordersList.mock.calls.at(-1)?.[0];
    expect(lastOrderCall).not.toHaveProperty('sales_user_id');
    const lastPayCall = mocks.paymentsList.mock.calls.at(-1)?.[0];
    expect(lastPayCall).toMatchObject({ paid_at_from: '2026-11-01', paid_at_to: '2026-11-30' });

    // Sales 3 + source website matches order 1; payment 201 (order 888) is kept via payment.sales_user_id/source
    expect(vm.filteredOrders.map((o: Order) => o.id)).toEqual([1]);
    expect(vm.filteredPayments.map((p: Payment) => p.id)).toEqual([201]);

    // When only source is cleared, both sales 3 & 7 orders are kept
    vm.selectedSources = [];
    await flushPromises();
    expect(vm.filteredOrders.map((o: Order) => o.id)).toEqual([1, 2]);

    // Single sales ID still sends sales_user_id to /orders
    vm.selectedSalesUserIds = [3];
    await vm.reload();
    expect(mocks.ordersList.mock.calls.at(-1)?.[0]).toMatchObject({ sales_user_id: 3 });
  });
});
