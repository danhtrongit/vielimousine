import { describe, it, expect, vi, beforeEach } from 'vitest';
import { mount } from '@vue/test-utils';
import { ref } from 'vue';

const mockLoading = ref(false);
const mockData = ref<Array<Record<string, unknown>>>([]);

vi.mock('@/composables/useApiList', () => ({
  useApiList: () => ({
    data: mockData,
    pagination: ref({ page: 1, per_page: 20, total: 0, total_pages: 1 }),
    loading: mockLoading,
    error: ref(null),
    updateQuery: vi.fn(),
  }),
}));

import DataTablePanel from './DataTablePanel.vue';

function mountPanel() {
  return mount(DataTablePanel, {
    props: { endpoint: '/orders' },
    global: {
      stubs: {
        DataTable: {
          props: ['value', 'loading'],
          template: '<div class="dt" :data-loading="String(loading)"><slot name="empty" /></div>',
        },
        Paginator: true,
        EmptyState: true,
        LoadingState: { template: '<div class="skeleton" />' },
      },
    },
  });
}

describe('DataTablePanel loading indicator (ADM2-6)', () => {
  beforeEach(() => {
    mockLoading.value = false;
    mockData.value = [];
  });

  it('passes loading=true to DataTable when rows exist and fetch is in flight', () => {
    mockData.value = [{ id: 1 }];
    mockLoading.value = true;
    const w = mountPanel();
    expect(w.find('.dt').attributes('data-loading')).toBe('true');
  });

  it('keeps DataTable overlay loading=false when empty so skeleton renders instead', () => {
    mockData.value = [];
    mockLoading.value = true;
    const w = mountPanel();
    expect(w.find('.dt').attributes('data-loading')).toBe('false');
    expect(w.find('.skeleton').exists()).toBe(true);
  });
});
