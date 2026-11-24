import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';

const mocks = vi.hoisted(() => ({
  getCustomer: vi.fn(),
  listOrders: vi.fn(),
  apiError: vi.fn(),
}));

vi.mock('vue-router', () => ({ useRoute: () => ({ params: { id: '42' } }) }));
vi.mock('@/api/customers.api', () => ({ customersApi: { get: mocks.getCustomer } }));
vi.mock('@/api/orders.api', () => ({ ordersApi: { list: mocks.listOrders } }));
vi.mock('@/stores/ui.store', () => ({ useUIStore: () => ({ setBreadcrumb: vi.fn() }) }));
vi.mock('@/composables/useNotify', () => ({ useNotify: () => ({ apiError: mocks.apiError }) }));

import CustomerDetailView from './CustomerDetailView.vue';

async function mountView() {
  const wrapper = mount(CustomerDetailView, {
    global: {
      stubs: {
        PageHeader: { props: ['title'], template: '<div>{{ title }}</div>' },
        Card: { template: '<div><slot name="content" /></div>' },
        DataTable: {
          props: ['value'],
          template: '<div class="dt"><div v-for="row in value" :key="row.id"><slot name="body" /></div></div>',
        },
        Column: true,
        ProgressSpinner: true,
        StatusTag: true,
        Button: true,
        RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' },
      },
    },
  });
  await flushPromises();
  return wrapper;
}

describe('CustomerDetailView', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('keeps customer profile visible when ordersApi.list fails', async () => {
    mocks.getCustomer.mockResolvedValueOnce({
      data: { id: 42, name: 'Nguyễn Văn B', phone: '0901234567', email: null, booking_count: 1 },
    });
    mocks.listOrders.mockRejectedValueOnce(new Error('500'));

    const wrapper = await mountView();
    expect(wrapper.text()).toContain('Nguyễn Văn B');
    expect(wrapper.text()).toContain('Không tải được danh sách đơn hàng của khách này');
  });

  it('renders error state when customersApi.get fails', async () => {
    mocks.getCustomer.mockRejectedValueOnce(new Error('404'));
    const wrapper = await mountView();
    expect(wrapper.text()).toContain('Không tải được hồ sơ khách hàng');
    expect(wrapper.text()).toContain('Về danh sách khách hàng');
  });
});
