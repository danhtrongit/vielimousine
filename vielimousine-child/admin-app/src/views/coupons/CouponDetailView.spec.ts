import { describe, it, expect, vi, beforeEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { reactive } from 'vue';

const { routeState, replaceMock, createMock, getMock, updateMock, usageListMock, setBreadcrumbMock } = vi.hoisted(() => ({
  routeState: { params: { id: 'new' } },
  replaceMock: vi.fn(),
  createMock: vi.fn(),
  getMock: vi.fn(),
  updateMock: vi.fn(),
  usageListMock: vi.fn().mockResolvedValue({ data: [] }),
  setBreadcrumbMock: vi.fn(),
}));

const reactiveRoute = reactive(routeState);

vi.mock('vue-router', () => ({
  useRoute: () => reactiveRoute,
  useRouter: () => ({ replace: replaceMock }),
}));
vi.mock('@/api/coupons.api', () => ({
  couponsApi: { create: createMock, get: getMock, update: updateMock },
  couponUsageApi: { list: usageListMock },
}));
vi.mock('@/stores/ui.store', () => ({ useUIStore: () => ({ setBreadcrumb: setBreadcrumbMock }) }));
vi.mock('@/stores/lookup.store', () => ({
  useLookupStore: () => ({ hotels: [], rooms: [], ensureLoaded: vi.fn().mockResolvedValue(undefined) }),
}));
vi.mock('@/composables/useNotify', () => ({
  useNotify: () => ({ success: vi.fn(), warn: vi.fn(), apiError: vi.fn() }),
}));

import CouponDetailView from './CouponDetailView.vue';

function mountView() {
  return mount(CouponDetailView, {
    global: {
      stubs: {
        PageHeader: { props: ['title'], template: '<h1>{{ title }}</h1>' },
        Tabs: { template: '<div><slot /></div>' },
        TabList: { template: '<div><slot /></div>' },
        Tab: { props: ['disabled'], template: '<div class="tab" :data-disabled="String(disabled)"><slot /></div>' },
        TabPanels: { template: '<div><slot /></div>' },
        TabPanel: { template: '<div><slot /></div>' },
        Card: { template: '<div><slot name="content" /></div>' },
        InputText: true,
        InputNumber: true,
        Textarea: true,
        DatePicker: true,
        Select: true,
        MultiSelect: true,
        ToggleSwitch: true,
        Button: true,
        DataTable: true,
        Column: true,
        ProgressSpinner: true,
        RouterLink: true,
      },
    },
  });
}

describe('CouponDetailView (PRC-9 / ADM2-19, ADM2-20)', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    reactiveRoute.params.id = 'new';
  });

  it('serializes valid_to as local MySQL datetime without UTC shift and reloads on create', async () => {
    createMock.mockResolvedValueOnce({
      data: { id: 42, code: 'TET2026', type: 'percentage', value: 15, valid_to: '2026-11-30 23:59:00' },
    });
    getMock.mockResolvedValueOnce({
      data: { id: 42, code: 'TET2026', type: 'percentage', value: 15, valid_to: '2026-11-30 23:59:00' },
    });
    replaceMock.mockImplementation(async (path: string) => {
      reactiveRoute.params.id = path.split('/').pop()!;
    });

    const w = mountView();
    await flushPromises();

    const vm = w.vm as unknown as {
      coupon: { code: string; value: number; valid_to: string | null; id?: number };
      validToDate: Date | null;
      save: () => Promise<void>;
    };

    vm.coupon.code = 'TET2026';
    vm.validToDate = new Date(2026, 10, 30, 23, 59, 0);
    expect(vm.coupon.valid_to).toBe('2026-11-30 23:59:00');

    await vm.save();
    await flushPromises();

    expect(createMock).toHaveBeenCalledTimes(1);
    expect(createMock.mock.calls[0][0].valid_to).toBe('2026-11-30 23:59:00');
    expect(replaceMock).toHaveBeenCalledWith('/coupons/42');
    expect(vm.coupon.id).toBe(42);
    expect(w.find('h1').text()).toBe('TET2026');
  });
});
