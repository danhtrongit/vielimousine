import { describe, it, expect, vi, beforeEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';

const caps = vi.hoisted(() => ({ value: [] as string[] }));

const { orderDetail } = vi.hoisted(() => ({
  orderDetail: {
    id: 1, code: 'VIE0001', status: 'pending', payment_status: 'pending',
    subtotal: 100, discount: 0, total: 100, paid_amount: 0,
    cost_total: 60, profit_total: 40,
    customer_name: 'A', customer_phone: '0900000000',
    items: [], payments: [], customer: null,
  },
}));

const mocks = vi.hoisted(() => ({
  get: vi.fn(),
  cancel: vi.fn(),
}));

vi.mock('@/stores/auth.store', () => ({
  useAuthStore: () => ({
    can: (c: string) => caps.value.includes(c),
    canAny: (cs: string[]) => cs.some((c) => caps.value.includes(c)),
  }),
}));
vi.mock('vue-router', () => ({ useRoute: () => ({ params: { id: '1' } }) }));
vi.mock('@/api/orders.api', () => ({
  ordersApi: { get: mocks.get, cancel: mocks.cancel },
}));
vi.mock('@/api/payments.api', () => ({ paymentsApi: {} }));
vi.mock('@/composables/useNotify', () => ({ useNotify: () => ({ success: vi.fn(), apiError: vi.fn() }) }));
vi.mock('@/stores/ui.store', () => ({ useUIStore: () => ({ setBreadcrumb: vi.fn() }) }));
vi.mock('@/stores/lookup.store', () => ({
  labelBookingType: (v: string) => v, labelPaymentMethod: (v: string) => v,
  labelPaymentType: (v: string) => v, labelGateway: (v: string) => v,
}));

import OrderDetailView from './OrderDetailView.vue';

async function mountView() {
  const wrapper = mount(OrderDetailView, {
    global: {
      stubs: {
        Card: { template: '<div><slot name="title" /><slot name="content" /></div>' },
        Tabs: { template: '<div><slot /></div>' }, TabList: true, Tab: true,
        TabPanels: true, TabPanel: true, DataTable: true, Column: true,
        Button: true, Dialog: true, Textarea: true, InputNumber: true,
        InputText: true, Select: true, ProgressSpinner: true, StatusTag: true,
        Can: { template: '<div><slot /></div>' },
        InvoiceDialog: true,
        PageHeader: { template: '<div><slot /></div>' },
        RouterLink: { template: '<a><slot /></a>' },
      },
    },
  });
  await flushPromises();
  return wrapper;
}

describe('OrderDetailView cost/profit card', () => {
  beforeEach(() => {
    caps.value = [];
    mocks.get.mockReset();
    mocks.get.mockResolvedValue({ data: orderDetail });
  });

  it('hides the "Giá vốn & Lợi nhuận" card when lacking vie_manage_pricing', async () => {
    // hotel_manager: xem báo cáo nhưng không thấy giá vốn/lợi nhuận
    caps.value = ['vie_view_reports', 'vie_manage_inventory'];
    const html = (await mountView()).html();
    expect(html).not.toContain('Lợi nhuận');
  });

  it('shows the card when holding vie_manage_pricing (admin)', async () => {
    caps.value = ['vie_manage_pricing'];
    const html = (await mountView()).html();
    expect(html).toContain('Lợi nhuận');
  });

  it('renders an error state with retry when ordersApi.get rejects', async () => {
    mocks.get.mockRejectedValueOnce(new Error('Network error'));
    const wrapper = await mountView();
    expect(wrapper.text()).toContain('Không tải được thông tin đơn hàng');
    expect(wrapper.text()).toContain('Về danh sách đơn');
  });

  it('hides refund input, shows accounting hint, and sends refund_amount = 0 when lacking vie_manage_payments (AUTH-7)', async () => {
    caps.value = ['vie_cancel_orders', 'vie_view_own_orders'];
    mocks.get.mockResolvedValueOnce({ data: { ...orderDetail, paid_amount: 2_000_000 } });
    mocks.cancel.mockResolvedValueOnce({ data: { ...orderDetail, status: 'cancelled' } });

    const wrapper = mount(OrderDetailView, {
      global: {
        stubs: {
          Card: { template: '<div><slot name="title" /><slot name="content" /></div>' },
          Tabs: { template: '<div><slot /></div>' }, TabList: true, Tab: true,
          TabPanels: true, TabPanel: true, DataTable: true, Column: true,
          Button: true,
          Dialog: { props: ['visible', 'header'], template: '<div v-if="visible" :data-header="header"><slot /><slot name="footer" /></div>' },
          Textarea: true, InputNumber: { template: '<input class="input-number-stub" />' },
          InputText: true, Select: true, ProgressSpinner: true, StatusTag: true,
          Can: { template: '<div><slot /></div>' },
          InvoiceDialog: true,
          PageHeader: { template: '<div><slot /></div>' },
          RouterLink: { template: '<a><slot /></a>' },
        },
      },
    });
    await flushPromises();

    const vm = wrapper.vm as unknown as {
      openCancelDialog: () => void;
      cancelReason: string;
      cancelRefundAmount: number;
      doCancel: () => Promise<void>;
    };
    vm.openCancelDialog();
    await flushPromises();

    const cancelDlg = wrapper.find('[data-header="Hủy đơn hàng"]');
    expect(cancelDlg.exists()).toBe(true);
    expect(cancelDlg.text()).toContain('Hoàn tiền do kế toán/quản trị xử lý');
    expect(cancelDlg.text()).not.toContain('Số tiền hoàn (VND)');
    expect(vm.cancelRefundAmount).toBe(0);

    vm.cancelReason = 'Khách đổi lịch';
    vm.cancelRefundAmount = 500_000;
    await vm.doCancel();
    expect(mocks.cancel).toHaveBeenCalledWith(1, 'Khách đổi lịch', 0);
  });

  it('shows refund input and sends entered refund_amount when holding vie_manage_payments (AUTH-7)', async () => {
    caps.value = ['vie_cancel_orders', 'vie_manage_payments'];
    mocks.get.mockResolvedValueOnce({ data: { ...orderDetail, paid_amount: 2_000_000 } });
    mocks.cancel.mockResolvedValueOnce({ data: { ...orderDetail, status: 'cancelled' } });

    const wrapper = mount(OrderDetailView, {
      global: {
        stubs: {
          Card: { template: '<div><slot name="title" /><slot name="content" /></div>' },
          Tabs: { template: '<div><slot /></div>' }, TabList: true, Tab: true,
          TabPanels: true, TabPanel: true, DataTable: true, Column: true,
          Button: true,
          Dialog: { props: ['visible', 'header'], template: '<div v-if="visible" :data-header="header"><slot /><slot name="footer" /></div>' },
          Textarea: true, InputNumber: { template: '<input class="input-number-stub" />' },
          InputText: true, Select: true, ProgressSpinner: true, StatusTag: true,
          Can: { template: '<div><slot /></div>' },
          InvoiceDialog: true,
          PageHeader: { template: '<div><slot /></div>' },
          RouterLink: { template: '<a><slot /></a>' },
        },
      },
    });
    await flushPromises();

    const vm = wrapper.vm as unknown as {
      openCancelDialog: () => void;
      cancelReason: string;
      cancelRefundAmount: number;
      doCancel: () => Promise<void>;
    };
    vm.openCancelDialog();
    await flushPromises();

    const cancelDlg = wrapper.find('[data-header="Hủy đơn hàng"]');
    expect(cancelDlg.text()).toContain('Số tiền hoàn (VND)');
    expect(cancelDlg.text()).not.toContain('Hoàn tiền do kế toán/quản trị xử lý');
    expect(vm.cancelRefundAmount).toBe(2_000_000);

    vm.cancelReason = 'Khách hủy';
    vm.cancelRefundAmount = 1_500_000;
    await vm.doCancel();
    expect(mocks.cancel).toHaveBeenCalledWith(1, 'Khách hủy', 1_500_000);
  });
});
