import { describe, it, expect, vi, beforeEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';

const { tablesMock, restoreMock, lookupRefreshMock, loadSourcesMock } = vi.hoisted(() => ({
  tablesMock: vi.fn(),
  restoreMock: vi.fn(),
  lookupRefreshMock: vi.fn().mockResolvedValue(undefined),
  loadSourcesMock: vi.fn().mockResolvedValue(undefined),
}));

vi.mock('@/api/backup.api', () => ({
  backupApi: {
    tables: tablesMock,
    export: vi.fn(),
    restore: restoreMock,
  },
}));
vi.mock('@/composables/useNotify', () => ({ useNotify: () => ({ success: vi.fn(), apiError: vi.fn() }) }));
vi.mock('@/stores/ui.store', () => ({ useUIStore: () => ({ setBreadcrumb: vi.fn() }) }));
vi.mock('@/stores/lookup.store', () => ({
  useLookupStore: () => ({ refresh: lookupRefreshMock }),
  loadOrderSources: loadSourcesMock,
}));

import BackupView from './BackupView.vue';

function mountView() {
  return mount(BackupView, {
    global: {
      stubs: {
        PageHeader: { template: '<div><slot /></div>' },
        DataTable: { props: ['value'], template: '<div class="dt"><span v-for="r in value" :key="r.name" class="row">{{ r.name }}</span></div>' },
        Column: true, Checkbox: true, Button: true, InputText: true, FileUpload: true,
        Card: { template: '<div><slot name="title"/><slot name="content"/></div>' },
        Message: { props: ['severity'], template: '<div class="msg" :data-severity="severity"><slot /></div>' },
      },
    },
  });
}

describe('BackupView', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    tablesMock.mockResolvedValue({
      data: [
        { name: 'wpte_vie_order', rows: 2121, size_mb: 2.61 },
        { name: 'wpte_vie_coupon', rows: 3, size_mb: 0.11 },
      ],
    });
  });

  it('loads and renders the table list', async () => {
    const w = mountView();
    await flushPromises();
    expect(w.html()).toContain('wpte_vie_order');
    expect(w.html()).toContain('wpte_vie_coupon');
  });

  it('restore is blocked until the confirm text is exactly RESTORE', async () => {
    const w = mountView();
    await flushPromises();
    const vm = w.vm as unknown as { confirmText: string; canRestore: boolean; restoreSql: string };
    vm.restoreSql = 'DROP TABLE x;';
    vm.confirmText = 'restore';
    expect((w.vm as unknown as { canRestore: boolean }).canRestore).toBe(false);
    vm.confirmText = 'RESTORE';
    expect((w.vm as unknown as { canRestore: boolean }).canRestore).toBe(true);
  });

  it('shows persistent error message and refreshes tables/lookup after restore (ADM2-24)', async () => {
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    restoreMock.mockResolvedValueOnce({
      data: {
        snapshot_file: 'snap.sql',
        tables_restored: ['wpte_vie_order'],
        errors: ['Duplicate entry 1'],
      },
    });

    const w = mountView();
    await flushPromises();
    const vm = w.vm as unknown as { confirmText: string; restoreSql: string; doRestore: () => Promise<void> };
    vm.restoreSql = 'INSERT INTO wpte_vie_order VALUES (1);';
    vm.confirmText = 'RESTORE';
    await vm.doRestore();
    await flushPromises();

    const errMsg = w.find('.msg[data-severity="error"]');
    expect(errMsg.exists()).toBe(true);
    expect(errMsg.text()).toContain('Duplicate entry 1');
    expect(tablesMock).toHaveBeenCalledTimes(2);
    expect(lookupRefreshMock).toHaveBeenCalledTimes(1);
    expect(loadSourcesMock).toHaveBeenCalledWith(true);
  });
});
