import { describe, it, expect, vi, beforeEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';

const { bulkMock, pushMock } = vi.hoisted(() => ({
  bulkMock: vi.fn().mockResolvedValue({ data: { rows_affected: 5, dates_count: 5, rooms_count: 1, cells_count: 5 } }),
  pushMock: vi.fn(),
}));

vi.mock('vue-router', () => ({ useRouter: () => ({ push: pushMock }) }));
vi.mock('@/api/roomPrices.api', () => ({ roomPricesApi: { bulk: bulkMock } }));
vi.mock('@/stores/ui.store', () => ({ useUIStore: () => ({ setBreadcrumb: vi.fn() }) }));
vi.mock('@/stores/lookup.store', () => ({
  useLookupStore: () => ({
    hotels: [{ id: 1, name: 'Hotel A' }],
    roomsByHotel: () => [{ id: 10, hotel_id: 1, name: 'Deluxe', is_active: true }],
    hotelById: () => ({ id: 1, name: 'Hotel A' }),
    ensureLoaded: vi.fn().mockResolvedValue(undefined),
  }),
}));
vi.mock('@/composables/useNotify', () => ({
  useNotify: () => ({ success: vi.fn(), warn: vi.fn(), apiError: vi.fn() }),
}));

import BulkWizardView from './BulkWizardView.vue';

function mountView() {
  return mount(BulkWizardView, {
    global: {
      stubs: {
        PageHeader: true,
        Steps: true,
        Card: { template: '<div><slot name="content" /><slot name="footer" /></div>' },
        Select: true,
        MultiSelect: true,
        DatePicker: true,
        InputNumber: true,
        ToggleSwitch: true,
        Message: true,
        Button: {
          props: ['label'],
          emits: ['click'],
          template: '<button @click="$emit(\'click\')">{{ label }}</button>',
        },
      },
    },
  });
}

describe('BulkWizardView partial field selection (ADM2-18)', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('sends only toggled fields (stock + source) and leaves price/extra_adult_price/is_active out', async () => {
    const w = mountView();
    await flushPromises();

    const vm = w.vm as unknown as {
      scope: { hotel_id: number | null; room_ids: number[] };
      applyFields: { price: boolean; extra_adult_price: boolean; stock: boolean; is_active: boolean };
      values: { price: number | null; extra_adult_price: number | null; stock: number | null; is_active: boolean; source: string };
      nextStep: () => void;
      submit: () => Promise<void>;
    };

    vm.scope.hotel_id = 1;
    vm.scope.room_ids = [10];
    vm.nextStep(); // to step 1

    vm.applyFields.stock = true;
    vm.values.stock = 12;
    vm.nextStep(); // to step 2

    await vm.submit();
    await flushPromises();

    expect(bulkMock).toHaveBeenCalledTimes(1);
    expect(bulkMock.mock.calls[0][1]).toEqual({ stock: 12, source: 'manual' });
  });
});
