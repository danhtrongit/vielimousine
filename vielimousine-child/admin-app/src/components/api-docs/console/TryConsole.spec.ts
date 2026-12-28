import { flushPromises, mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';

const { send } = vi.hoisted(() => ({ send: vi.fn() }));
vi.mock('@/stores/auth.store', () => ({
  useAuthStore: () => ({ accessToken: 'dash', expiresAt: Date.now() + 600_000, user: { display_name: 'QA' } }),
}));
vi.mock('@/api/client', () => ({ refreshSession: vi.fn() }));
vi.mock('@/composables/useNotify', () => ({ useNotify: () => ({ error: vi.fn() }) }));
vi.mock('@/api/docs.api', async () => {
  const { openApiFixture } = await import('@/services/api-docs/openapi.fixture');
  return { docsApi: { openapi: vi.fn().mockResolvedValue(openApiFixture) } };
});
vi.mock('@/services/api-docs/consoleClient', async (original) => ({
  ...(await original<typeof import('@/services/api-docs/consoleClient')>()),
  sendConsoleRequest: send,
}));

import { createApiDocsSession, provideApiDocsSession } from '@/composables/useApiDocsSession';
import TryConsole from './TryConsole.vue';

vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn() }));

const Dialog = { props: ['visible', 'header'], template: '<div v-if="visible" class="dialog"><h4>{{ header }}</h4><slot /></div>' };
const ok = {
  ok: true, status: 200, statusText: 'OK', durationMs: 5, size: 2, headers: [], contentType: 'application/json',
  kind: 'json', text: '{}', json: {}, blob: null, filename: null,
};

async function setup(opId: string) {
  const session = createApiDocsSession();
  await session.loadSpec();
  const reference = session.reference.value!;
  const op = reference.operations.find((o) => o.id === opId)!;
  const Host = defineComponent({
    setup() {
      provideApiDocsSession(session);
      return () => h(TryConsole, { reference, op });
    },
  });
  const w = mount(Host, {
    global: { plugins: [PrimeVue], stubs: { Dialog }, directives: { tooltip: {} } },
  });
  const button = (label: string, scope = '') => w.findAll(`${scope} button`).find((b) => b.text() === label)!;
  return { w, session, op, button };
}

describe('TryConsole', () => {
  beforeEach(() => send.mockReset().mockResolvedValue(ok));

  it('sends a GET straight away', async () => {
    const { w, button } = await setup('listOrders');
    await button('Gửi yêu cầu').trigger('click');
    await flushPromises();
    expect(w.find('.dialog').exists()).toBe(false);
    expect(send).toHaveBeenCalledTimes(1);
    expect(w.text()).toContain('200 OK');
  });

  it('asks before a write, also when sent with Ctrl+Enter', async () => {
    const { w, button } = await setup('updateCustomer');
    await w.find('#param-path-id').setValue('5');
    await w.find('#request-body').trigger('keydown', { key: 'Enter', ctrlKey: true });
    await flushPromises();
    expect(w.find('.dialog').text()).toContain('/customers/5');
    expect(send).not.toHaveBeenCalled();
    await button('Hủy', '.dialog').trigger('click');
    expect(send).not.toHaveBeenCalled();
    await button('Gửi yêu cầu').trigger('click');
    await flushPromises();
    await w.find('.dialog form').trigger('submit');
    await flushPromises();
    expect(send).toHaveBeenCalledTimes(1);
  });

  it('needs the exact phrase for a dangerous call and resets it each time', async () => {
    const { w, button } = await setup('deleteCustomer');
    await w.find('#param-path-id').setValue('5');
    await button('Gửi yêu cầu').trigger('click');
    await flushPromises();
    await w.find('#danger-phrase').setValue('delete customers');
    await w.find('.dialog form').trigger('submit');
    expect(send).not.toHaveBeenCalled();
    await w.find('#danger-phrase').setValue('DELETE customers');
    await w.find('.dialog form').trigger('submit');
    await flushPromises();
    expect(send).toHaveBeenCalledTimes(1);
    await button('Gửi yêu cầu').trigger('click');
    await flushPromises();
    expect((w.find('#danger-phrase').element as HTMLInputElement).value).toBe('');
  });

  it('blocks sending while a write has no path id', async () => {
    const { w, button } = await setup('deleteCustomer');
    await button('Gửi yêu cầu').trigger('click');
    await flushPromises();
    expect(w.find('.dialog').exists()).toBe(false);
    expect(w.text()).toContain('Bắt buộc nhập.');
  });

  it('disables Send when the API key cannot be used or is missing', async () => {
    const users = await setup('listUsers');
    users.session.credential.mode = 'apiKey';
    await flushPromises();
    expect(users.button('Gửi yêu cầu').attributes('disabled')).toBeDefined();
    expect(users.w.text()).toContain('Endpoint này không nhận khóa API.');
  });

  it('keeps focus on Send and ignores a second click while a request is running', async () => {
    let resolve!: (v: unknown) => void;
    send.mockReturnValueOnce(new Promise((r) => { resolve = r; }));
    const { button } = await setup('listOrders');
    await button('Gửi yêu cầu').trigger('click');
    await flushPromises();
    expect(button('Gửi yêu cầu').attributes('disabled')).toBeUndefined();
    expect(button('Gửi yêu cầu').attributes('aria-disabled')).toBe('true');
    await button('Gửi yêu cầu').trigger('click');
    resolve(ok);
    await flushPromises();
    expect(send).toHaveBeenCalledTimes(1);
  });

  it('does not let the console touch the dashboard login', async () => {
    const { w, button } = await setup('login');
    expect(button('Gửi yêu cầu').attributes('disabled')).toBeDefined();
    expect(w.text()).toContain('thay đổi phiên đăng nhập trang quản trị');
  });
});
