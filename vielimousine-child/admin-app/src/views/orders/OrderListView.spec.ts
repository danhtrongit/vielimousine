import { describe, it, expect, vi, beforeEach } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';

const caps = vi.hoisted(() => ({ value: [] as string[] }));
const routeQuery = vi.hoisted(() => ({ value: {} as Record<string, string> }));
const mocks = vi.hoisted(() => ({
  list: vi.fn(),
  downloadCsv: vi.fn(),
}));

vi.mock('@/stores/auth.store', () => ({
  useAuthStore: () => ({
    can: (c: string) => caps.value.includes(c),
    canAny: (cs: string[]) => cs.some((c) => caps.value.includes(c)),
  }),
}));
vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  useRoute: () => ({ query: routeQuery.value }),
}));
vi.mock('@/api/orders.api', () => ({
  ordersApi: { list: mocks.list, deleteDraft: vi.fn() },
}));
vi.mock('@/composables/useNotify', () => ({ useNotify: () => ({ success: vi.fn(), apiError: vi.fn() }) }));
vi.mock('@/composables/useCsvExport', () => ({ useCsvExport: () => ({ downloadCsv: mocks.downloadCsv }) }));
vi.mock('@/stores/ui.store', () => ({ useUIStore: () => ({ setBreadcrumb: vi.fn() }) }));
vi.mock('@/stores/lookup.store', () => ({
  ORDER_STATUSES: [], PAYMENT_STATUSES: [], ORDER_SOURCES: [],
  labelOrderStatus: (v: string) => v,
}));

import OrderListView from './OrderListView.vue';

function mountView() {
  return mount(OrderListView, {
    global: {
      stubs: {
        DataTablePanel: { template: '<div><slot /></div>' },
        Column: { props: ['header'], template: '<div class="col">{{ header }}</div>' },
        FilterBar: true,
        StatusTag: true,
        PageHeader: { template: '<div><slot /></div>' },
        Can: { template: '<div><slot /></div>' },
        Button: true,
        RouterLink: true,
      },
    },
  });
}

describe('OrderListView cost/profit columns', () => {
  beforeEach(() => {
    caps.value = [];
    routeQuery.value = {};
    mocks.list.mockReset();
    mocks.list.mockResolvedValue({ data: [] });
    mocks.downloadCsv.mockReset();
  });

  it('hides the cost & profit columns when lacking vie_manage_pricing', () => {
    // hotel_manager: xem đơn/báo cáo nhưng không thấy giá vốn/lợi nhuận
    caps.value = ['vie_view_reports', 'vie_view_all_orders'];
    const html = mountView().html();
    expect(html).not.toContain('Tổng giá vốn');
    expect(html).not.toContain('Lợi nhuận dự kiến');
  });

  it('shows the cost & profit columns when holding vie_manage_pricing (admin)', () => {
    caps.value = ['vie_manage_pricing', 'vie_view_all_orders'];
    const html = mountView().html();
    expect(html).toContain('Tổng giá vốn');
    expect(html).toContain('Lợi nhuận dự kiến');
  });

  it('forwards active route.query filters when exporting CSV', async () => {
    routeQuery.value = { status: 'confirmed', q: 'VIE' };
    mocks.list.mockResolvedValueOnce({
      data: [],
      meta: { pagination: { page: 1, per_page: 1000, total: 0, total_pages: 1, has_next: false, has_prev: false } },
    });
    const wrapper = mountView();
    const vm = wrapper.vm as unknown as { exportAll: () => Promise<void> };
    await vm.exportAll();
    await flushPromises();
    expect(mocks.list).toHaveBeenCalledWith(expect.objectContaining({ status: 'confirmed', q: 'VIE', page: 1 }));
    expect(mocks.downloadCsv).toHaveBeenCalledOnce();
  });
});
