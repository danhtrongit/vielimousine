import { describe, it, expect, vi, beforeEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';

const { getMock, updateMock, listRoomsMock, lookupRefreshMock, pushMock } = vi.hoisted(() => ({
  getMock: vi.fn(),
  updateMock: vi.fn(),
  listRoomsMock: vi.fn(),
  lookupRefreshMock: vi.fn().mockResolvedValue(undefined),
  pushMock: vi.fn(),
}));

vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: '7' } }),
  useRouter: () => ({ push: pushMock }),
  onBeforeRouteLeave: vi.fn(),
  RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
}));
vi.mock('@/api/hotels.api', () => ({
  hotelsApi: { get: getMock, update: updateMock },
  roomsApi: { list: listRoomsMock },
}));
vi.mock('@/api/media.api', () => ({ mediaApi: { get: vi.fn() } }));
vi.mock('@/stores/ui.store', () => ({ useUIStore: () => ({ setBreadcrumb: vi.fn() }) }));
vi.mock('@/stores/lookup.store', () => ({ useLookupStore: () => ({ refresh: lookupRefreshMock }) }));
vi.mock('@/stores/auth.store', () => ({ useAuthStore: () => ({ can: () => true }) }));
vi.mock('@/composables/useNotify', () => ({ useNotify: () => ({ success: vi.fn(), apiError: vi.fn() }) }));

import HotelDetailView from './HotelDetailView.vue';

function mountView() {
  return mount(HotelDetailView, {
    global: {
      stubs: {
        PageHeader: { template: '<div><slot /></div>' },
        Tabs: { template: '<div><slot /></div>' },
        TabList: { template: '<div><slot /></div>' },
        Tab: { template: '<div><slot /></div>' },
        TabPanels: { template: '<div><slot /></div>' },
        TabPanel: { template: '<div><slot /></div>' },
        Card: { template: '<div><slot name="content" /></div>' },
        InputText: {
          props: ['modelValue'],
          emits: ['update:modelValue'],
          template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
        },
        InputNumber: true,
        Select: true,
        Textarea: {
          props: ['modelValue'],
          emits: ['update:modelValue'],
          template: '<textarea :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
        },
        Button: {
          props: ['label'],
          emits: ['click'],
          template: '<button @click="$emit(\'click\')">{{ label }}</button>',
        },
        DataTable: true,
        Column: true,
        ProgressSpinner: true,
        MediaPickerDialog: true,
        MediaThumb: true,
        RouterLink: true,
        EmptyState: { props: ['title'], template: '<div class="empty-state">{{ title }}<slot /></div>' },
      },
    },
  });
}

describe('HotelDetailView (ADM2-11, ADM2-12)', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    getMock.mockResolvedValue({
      data: {
        id: 7,
        name: 'Hotel &amp; Resort',
        address: '123 Đường A',
        city: 'Vũng Tàu',
        contact_phone: '0901111111',
        contact_email: 'a@b.vn',
        star_rating: 4,
        breakfast_type: 'buffet',
        default_ticket_price: 200000,
        ticket_free_children_count: 1,
        ticket_free_children_max_age: 5,
        thumbnail_id: null,
        gallery: [],
        pricing_policy: { text: 'Old pricing' },
        cancellation_policy: { text: 'Old cancel' },
      },
    });
    listRoomsMock.mockResolvedValue({ data: [] });
    updateMock.mockResolvedValue({
      data: {
        pricing_policy: { text: 'New pricing' },
        cancellation_policy: { text: 'Old cancel' },
      },
    });
  });

  it('savePolicy preserves unsaved Info edits and does not re-fetch the hotel', async () => {
    const w = mountView();
    await flushPromises();

    // Edit phone number (4th InputText: name, city, address, phone, email)
    const inputs = w.findAll('input');
    await inputs[3].setValue('0999888777');

    // Click "Lưu chính sách"
    const savePolicyBtn = w.findAll('button').find((b) => b.text() === 'Lưu chính sách');
    expect(savePolicyBtn).toBeDefined();
    await savePolicyBtn!.trigger('click');
    await flushPromises();

    expect(getMock).toHaveBeenCalledTimes(1);
    expect((w.findAll('input')[3].element as HTMLInputElement).value).toBe('0999888777');
  });

  it('saveInfo calls lookup.refresh()', async () => {
    const w = mountView();
    await flushPromises();

    const saveInfoBtn = w.findAll('button').find((b) => b.text() === 'Lưu thông tin');
    await saveInfoBtn!.trigger('click');
    await flushPromises();

    expect(lookupRefreshMock).toHaveBeenCalledTimes(1);
  });

  it('renders EmptyState when loading the hotel fails', async () => {
    getMock.mockRejectedValueOnce(new Error('404'));
    const w = mountView();
    await flushPromises();
    expect(w.find('.empty-state').exists()).toBe(true);
    expect(w.text()).toContain('Không tìm thấy khách sạn');
  });
});
