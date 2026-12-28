import { flushPromises, mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

const { api, credential, guards } = vi.hoisted(() => ({
  guards: {} as Record<'leave' | 'update', () => boolean>,
  api: { list: vi.fn(), scopes: vi.fn(), create: vi.fn(), revoke: vi.fn() },
  credential: { mode: 'session', apiKey: '', tokens: null },
}));
vi.mock('@/api/apiKeys.api', () => ({ apiKeysApi: api }));
vi.mock('vue-router', () => ({
  onBeforeRouteLeave: (g: () => boolean) => { guards.leave = g; },
  onBeforeRouteUpdate: (g: () => boolean) => { guards.update = g; },
}));
vi.mock('@/composables/useNotify', () => ({ useNotify: () => ({ success: vi.fn(), error: vi.fn() }) }));
vi.mock('@/composables/useApiDocsSession', () => ({ useApiDocsSession: () => ({ credential: reactive(credential) }) }));

import ApiKeyPanel from './ApiKeyPanel.vue';

const KEY = 'vie_AbC1secretsecretsecret';
const row = {
  id: 1, name: 'Kế toán', prefix: 'vie_AbC1', scopes: ['orders:read'], status: 'active', expires_at: null,
  last_used_at: null, last_used_ip: null, created_at: '2026-01-01 08:00:00', created_by: null, revoked_at: null,
};
vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn() }));

const Dialog = { props: ['visible', 'header'], template: '<div v-if="visible" class="dialog"><h4>{{ header }}</h4><slot /><slot name="footer" /></div>' };

function mountPanel() {
  const w = mount(ApiKeyPanel, {
    global: { plugins: [PrimeVue], stubs: { Dialog, DataTable: { props: ['value'], template: '<i class="table">{{ value.length }}</i>' }, Column: true }, directives: { tooltip: {} } },
  });
  const button = (label: string, scope = '') => w.findAll(`${scope} button`).find((b) => b.text() === label)!;
  return { w, button };
}

describe('ApiKeyPanel', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    Object.assign(credential, { mode: 'session', apiKey: '' });
    api.list.mockResolvedValue({ data: [] });
    api.scopes.mockResolvedValue({
      data: [{ key: 'orders:read', resource: 'orders', access: 'read', label: 'Xem đơn hàng', description: '', sensitive: true }],
    });
  });

  async function createKey() {
    api.create.mockResolvedValue({ data: { ...row, key: KEY } });
    const panel = mountPanel();
    await flushPromises();
    await panel.button('Tạo khóa').trigger('click');
    await flushPromises();
    await panel.w.find('#key-name').setValue('  Kế toán ');
    await panel.w.find('input[type="checkbox"]').setValue(true);
    await panel.w.find('#key-create').trigger('submit');
    await flushPromises();
    return panel;
  }

  it('validates before calling the server', async () => {
    const { w, button } = mountPanel();
    await flushPromises();
    await button('Tạo khóa').trigger('click');
    await flushPromises();
    await w.find('#key-create').trigger('submit');
    await flushPromises();
    expect(w.text()).toContain('Nhập tên khóa.');
    expect(w.text()).toContain('Chọn ít nhất một quyền.');
    expect(api.create).not.toHaveBeenCalled();
  });

  it('shows the plaintext once and wipes it after closing', async () => {
    const { w, button } = await createKey();
    expect(api.create.mock.calls[0][0]).toMatchObject({ name: 'Kế toán', scopes: ['orders:read'] });
    expect(api.create.mock.calls[0][0].expires_at).toMatch(/^\d{4}-\d\d-\d\d$/);
    expect(w.text()).toContain(KEY);
    expect(button('Xong').attributes('disabled')).toBeDefined();
    await w.find('#key-saved').setValue(true);
    api.list.mockResolvedValue({ data: [row] });
    await button('Xong').trigger('click');
    await flushPromises();
    expect(w.html()).not.toContain(KEY);
    expect(JSON.stringify((w.vm as unknown as { keys: unknown }).keys)).not.toContain(KEY);
  });

  it('warns before leaving or switching tab while the key is on screen or being created', async () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    let resolve!: (v: unknown) => void;
    const { w, button } = mountPanel();
    await flushPromises();
    expect(guards.update()).toBe(true);
    api.create.mockReturnValue(new Promise((r) => { resolve = r; }));
    await button('Tạo khóa').trigger('click');
    await flushPromises();
    await w.find('#key-name').setValue('A');
    await w.find('input[type="checkbox"]').setValue(true);
    await w.find('#key-create').trigger('submit');
    expect(guards.update()).toBe(false);
    resolve({ data: { ...row, key: KEY } });
    await flushPromises();
    expect(guards.update()).toBe(false);
    expect(guards.leave()).toBe(false);
    await w.find('#key-saved').setValue(true);
    await button('Xong').trigger('click');
    await flushPromises();
    expect(guards.update()).toBe(true);
    expect(confirm).toHaveBeenCalledTimes(3);
  });

  it('hands a new key to the console only when asked', async () => {
    const { w, button } = await createKey();
    await w.find('#key-saved').setValue(true);
    await button('Dùng thử khóa này').trigger('click');
    expect(credential).toMatchObject({ mode: 'apiKey', apiKey: KEY });
    expect(w.emitted('tryKey')).toHaveLength(1);
  });

  it('puts server field errors under the form instead of closing it', async () => {
    api.create.mockRejectedValue({ response: { data: { errors: [{ code: 'x', field: 'name', message: 'Tên đã dùng' }] } } });
    const { w, button } = mountPanel();
    await flushPromises();
    await button('Tạo khóa').trigger('click');
    await flushPromises();
    await w.find('#key-name').setValue('A');
    await w.find('input[type="checkbox"]').setValue(true);
    await w.find('#key-create').trigger('submit');
    await flushPromises();
    expect(w.find('.dialog').text()).toContain('Tên đã dùng');
  });

  it('offers a retry when the list fails to load', async () => {
    api.list.mockRejectedValueOnce({ message: 'x', response: { data: { errors: [{ message: 'Máy chủ bận' }] } } });
    const { w, button } = mountPanel();
    await flushPromises();
    expect(w.text()).toContain('Máy chủ bận');
    await button('Thử lại').trigger('click');
    await flushPromises();
    expect(w.text()).toContain('Chưa có khóa API');
  });
});
