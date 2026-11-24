import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';

const caps = vi.hoisted(() => ({ value: [] as string[] }));
const mocks = vi.hoisted(() => ({
  ordersList: vi.fn(),
  paymentsList: vi.fn(),
  apiError: vi.fn(),
}));

vi.mock('@/stores/auth.store', () => ({
  useAuthStore: () => ({ can: (c: string) => caps.value.includes(c) }),
}));
vi.mock('@/stores/ui.store', () => ({
  useUIStore: () => ({ setBreadcrumb: vi.fn(), theme: 'light' }),
}));
vi.mock('@/composables/useNotify', () => ({
  useNotify: () => ({ apiError: mocks.apiError }),
}));
vi.mock('@/api/orders.api', () => ({ ordersApi: { list: mocks.ordersList } }));
vi.mock('@/api/payments.api', () => ({ paymentsApi: { list: mocks.paymentsList } }));

import DashboardView from './DashboardView.vue';

function mountView() {
  return mount(DashboardView, {
    global: {
      stubs: {
        PageHeader: { template: '<div><slot /></div>' },
        StatCard: { props: ['label', 'value'], template: '<div class="stat">{{ label }}:{{ value }}</div>' },
        SectionCard: { template: '<div><slot /></div>' },
        LoadingState: true,
        Chart: true,
        Button: true,
      },
    },
  });
}

describe('DashboardView', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    caps.value = ['vie_view_all_orders'];
  });

  it('still renders orders KPIs and hides payment KPI card when payments rejects 403', async () => {
    const today = new Date();
    const ymd = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
    mocks.ordersList.mockResolvedValueOnce({
      data: [
        { id: 1, status: 'confirmed', total: 2_000_000, created_at: `${ymd} 10:00:00` },
        { id: 2, status: 'draft', total: 9_000_000, created_at: `${ymd} 10:05:00` },
      ],
    });
    mocks.paymentsList.mockRejectedValueOnce({ response: { status: 403 } });

    const wrapper = mountView();
    await flushPromises();

    const text = wrapper.text();
    expect(text).toContain('Đơn hôm nay:1');
    expect(text).toContain('Doanh thu 30 ngày:2.000.000đ');
    expect(text).not.toContain('Đã thu 30 ngày');
  });

  it('computes net paid 30d subtracting refund and void payments', async () => {
    mocks.ordersList.mockResolvedValueOnce({ data: [] });
    mocks.paymentsList.mockResolvedValueOnce({
      data: [
        { id: 1, order_id: 1, type: 'deposit', amount: 4_000_000 },
        { id: 2, order_id: 1, type: 'refund', amount: 4_000_000 },
      ],
    });

    const wrapper = mountView();
    await flushPromises();
    expect(wrapper.text()).toContain('Đã thu 30 ngày:0đ');
  });
});
