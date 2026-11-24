import test from 'node:test';
import assert from 'node:assert/strict';
import {
  canPayOrder,
  isPaymentBlocked,
  resolveOrderSuccessState,
  shouldPollOrder,
} from '../src/composables/orderSuccessState.ts';

function makeOrder(overrides: Record<string, unknown> = {}) {
  return {
    code: 'VIE-TEST',
    customer_name: 'Nguyễn Văn A',
    status: 'pending',
    payment_status: 'pending',
    total: 2_000_000,
    paid_amount: 0,
    items: [],
    ...overrides,
  };
}

test('R2P-1: never allows payment/QR/polling for cancelled, no_show, completed, or refunded across matrix', () => {
  const orderStatuses = ['pending', 'confirmed', 'completed', 'cancelled', 'no_show'] as const;
  const paymentStatuses = ['pending', 'partial', 'paid', 'refunded'] as const;

  for (const status of orderStatuses) {
    for (const paymentStatus of paymentStatuses) {
      const paidAmount = paymentStatus === 'paid' ? 2_000_000 : paymentStatus === 'partial' ? 500_000 : 0;
      const o = makeOrder({ status, payment_status: paymentStatus, paid_amount: paidAmount });
      const state = resolveOrderSuccessState(o);

      const expectedPayable =
        (status === 'pending' || status === 'confirmed') &&
        (paymentStatus === 'pending' || paymentStatus === 'partial');

      assert.equal(state.canPay, expectedPayable, `canPay mismatch for ${status} x ${paymentStatus}`);
      assert.equal(canPayOrder(o), expectedPayable);
      assert.equal(isPaymentBlocked(o), !expectedPayable);
      assert.equal(shouldPollOrder(o), expectedPayable);

      if (status === 'cancelled') {
        assert.equal(state.heading, 'Đơn đã bị hủy');
        assert.equal(state.banner.cls, 'vh-success-banner-err');
      } else if (status === 'no_show') {
        assert.equal(state.heading, 'Đơn không nhận phòng');
        assert.equal(state.banner.cls, 'vh-success-banner-err');
        assert.ok(!state.banner.text.includes('tự cập nhật'));
      } else if (paymentStatus === 'refunded') {
        assert.equal(state.heading, 'Đơn đã hoàn tiền');
        assert.equal(state.banner.cls, 'vh-success-banner-warn');
      } else if (status === 'completed') {
        assert.equal(state.heading, 'Đơn đã hoàn thành');
        assert.equal(state.banner.cls, 'vh-success-banner-ok');
      } else if (paymentStatus === 'paid') {
        assert.equal(state.heading, 'Đặt phòng thành công');
        assert.equal(state.banner.cls, 'vh-success-banner-ok');
      } else {
        assert.equal(state.heading, 'Đã nhận đơn — chờ thanh toán');
        assert.equal(state.banner.cls, 'vh-success-banner-warn');
      }
    }
  }
});

test('R2P-1: zero remaining balance disables payment and shows success banner', () => {
  const o = makeOrder({ status: 'confirmed', payment_status: 'pending', total: 0, paid_amount: 0 });
  const state = resolveOrderSuccessState(o);
  assert.equal(state.canPay, false);
  assert.equal(state.shouldPoll, false);
  assert.equal(state.banner.cls, 'vh-success-banner-ok');
  assert.equal(state.heading, 'Đặt phòng thành công');
});

test('R2P-1: partial payment pollingStopped copy updates cleanly', () => {
  const o = makeOrder({ status: 'confirmed', payment_status: 'partial', total: 2_000_000, paid_amount: 500_000 });
  const active = resolveOrderSuccessState(o, false);
  const stopped = resolveOrderSuccessState(o, true);
  assert.equal(active.canPay, true);
  assert.equal(active.remaining, 1_500_000);
  assert.match(active.banner.text, /tự cập nhật/);
  assert.match(stopped.banner.text, /Kiểm tra trạng thái/);
});
