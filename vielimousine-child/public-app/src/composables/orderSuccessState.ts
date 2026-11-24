import type { OrderLookup } from '@/api/types';

export type OrderStatus = 'pending' | 'confirmed' | 'completed' | 'cancelled' | 'no_show' | 'draft' | string;
export type PaymentStatus = 'pending' | 'partial' | 'paid' | 'refunded' | string;

export interface SuccessBanner {
  cls: 'vh-success-banner-ok' | 'vh-success-banner-warn' | 'vh-success-banner-err';
  icon: 'pi-check-circle' | 'pi-clock' | 'pi-times-circle' | 'pi-info-circle';
  text: string;
}

export interface OrderSuccessState {
  heading: string;
  banner: SuccessBanner;
  paymentBlocked: boolean;
  canPay: boolean;
  shouldPoll: boolean;
  remaining: number;
  statusLabel: string;
  paymentLabel: string;
}

export const ORDER_STATUS_LABELS: Record<string, string> = {
  pending: 'Chờ xác nhận',
  confirmed: 'Đã xác nhận',
  paid: 'Đã thanh toán',
  cancelled: 'Đã hủy',
  completed: 'Hoàn thành',
  no_show: 'Không đến',
  draft: 'Nháp',
};

export const PAYMENT_STATUS_LABELS: Record<string, string> = {
  pending: 'Chờ thanh toán',
  partial: 'Thanh toán 1 phần',
  paid: 'Đã thanh toán',
  refunded: 'Đã hoàn tiền',
};

const PAYABLE_ORDER_STATUSES = new Set(['pending', 'confirmed']);
const BLOCKED_PAYMENT_STATUSES = new Set(['paid', 'refunded']);

export function getRemainingAmount(order: Pick<OrderLookup, 'total' | 'paid_amount'>): number {
  return Math.max(0, Number(order.total || 0) - Number(order.paid_amount || 0));
}

export function isPaymentBlocked(order: Pick<OrderLookup, 'status' | 'payment_status'>): boolean {
  return !PAYABLE_ORDER_STATUSES.has(order.status) || BLOCKED_PAYMENT_STATUSES.has(order.payment_status);
}

export function canPayOrder(order: Pick<OrderLookup, 'status' | 'payment_status' | 'total' | 'paid_amount'>): boolean {
  return !isPaymentBlocked(order) && getRemainingAmount(order) > 0;
}

export function shouldPollOrder(order: Pick<OrderLookup, 'status' | 'payment_status' | 'total' | 'paid_amount'>): boolean {
  return canPayOrder(order) && (order.payment_status === 'pending' || order.payment_status === 'partial');
}

export function resolveOrderSuccessState(
  order: Pick<OrderLookup, 'status' | 'payment_status' | 'total' | 'paid_amount' | 'customer_name'>,
  pollingStopped = false,
): OrderSuccessState {
  const status = String(order.status || '');
  const paymentStatus = String(order.payment_status || '');
  const paidAmount = Number(order.paid_amount || 0);
  const remaining = getRemainingAmount(order);
  const paymentBlocked = isPaymentBlocked(order);
  const canPay = canPayOrder(order);
  const shouldPoll = shouldPollOrder(order);
  const customerName = (order.customer_name || '').trim() || 'Quý khách';

  const statusLabel = ORDER_STATUS_LABELS[status] || status;
  const paymentLabel = PAYMENT_STATUS_LABELS[paymentStatus] || paymentStatus;

  if (status === 'cancelled') {
    const text = paymentStatus === 'refunded'
      ? 'Đơn đã bị hủy và đã hoàn tiền.'
      : paymentStatus === 'paid' || (paymentStatus === 'partial' && paidAmount > 0)
        ? 'Đơn đã bị hủy. Vui lòng liên hệ Vie Lim nếu cần hỗ trợ về khoản đã thanh toán.'
        : 'Đơn đã bị hủy.';
    return {
      heading: 'Đơn đã bị hủy',
      banner: { cls: 'vh-success-banner-err', icon: 'pi-times-circle', text },
      paymentBlocked,
      canPay,
      shouldPoll,
      remaining,
      statusLabel,
      paymentLabel,
    };
  }

  if (status === 'no_show') {
    const text = paymentStatus === 'refunded'
      ? 'Đơn ở trạng thái không đến nhận phòng và đã được hoàn tiền.'
      : 'Đơn ở trạng thái không đến nhận phòng. Vui lòng liên hệ Vie Lim nếu cần hỗ trợ.';
    return {
      heading: 'Đơn không nhận phòng',
      banner: { cls: 'vh-success-banner-err', icon: 'pi-times-circle', text },
      paymentBlocked,
      canPay,
      shouldPoll,
      remaining,
      statusLabel,
      paymentLabel,
    };
  }

  if (paymentStatus === 'refunded') {
    return {
      heading: 'Đơn đã hoàn tiền',
      banner: {
        cls: 'vh-success-banner-warn',
        icon: 'pi-info-circle',
        text: 'Đơn đặt phòng đã được hoàn tiền. Không cần thanh toán thêm.',
      },
      paymentBlocked,
      canPay,
      shouldPoll,
      remaining,
      statusLabel,
      paymentLabel,
    };
  }

  if (status === 'completed') {
    return {
      heading: 'Đơn đã hoàn thành',
      banner: {
        cls: 'vh-success-banner-ok',
        icon: 'pi-check-circle',
        text: `Đơn đặt phòng đã hoàn thành. Cảm ơn ${customerName}!`,
      },
      paymentBlocked,
      canPay,
      shouldPoll,
      remaining,
      statusLabel,
      paymentLabel,
    };
  }

  if (paymentStatus === 'paid') {
    return {
      heading: 'Đặt phòng thành công',
      banner: {
        cls: 'vh-success-banner-ok',
        icon: 'pi-check-circle',
        text: `Thanh toán thành công. Cảm ơn ${customerName}!`,
      },
      paymentBlocked,
      canPay,
      shouldPoll,
      remaining,
      statusLabel,
      paymentLabel,
    };
  }

  if (PAYABLE_ORDER_STATUSES.has(status) && (paymentStatus === 'pending' || paymentStatus === 'partial')) {
    if (remaining <= 0) {
      return {
        heading: 'Đặt phòng thành công',
        banner: {
          cls: 'vh-success-banner-ok',
          icon: 'pi-check-circle',
          text: 'Đặt phòng thành công!',
        },
        paymentBlocked,
        canPay,
        shouldPoll,
        remaining,
        statusLabel,
        paymentLabel,
      };
    }

    const isPartialWithPaid = paymentStatus === 'partial' && paidAmount > 0;
    const text = isPartialWithPaid
      ? (pollingStopped
        ? 'Đã ghi nhận thanh toán một phần. Bấm "Kiểm tra trạng thái" để cập nhật phần còn lại.'
        : 'Đã ghi nhận thanh toán một phần. Trang này sẽ tự cập nhật khi nhận phần còn lại.')
      : (pollingStopped
        ? 'Đơn đã được ghi nhận, đang chờ thanh toán. Bấm "Kiểm tra trạng thái" để cập nhật.'
        : 'Đơn đã được ghi nhận, đang chờ thanh toán. Trang này sẽ tự cập nhật khi có kết quả.');

    return {
      heading: 'Đã nhận đơn — chờ thanh toán',
      banner: { cls: 'vh-success-banner-warn', icon: 'pi-clock', text },
      paymentBlocked,
      canPay,
      shouldPoll,
      remaining,
      statusLabel,
      paymentLabel,
    };
  }

  return {
    heading: status === 'draft' ? 'Đơn chưa hoàn tất' : 'Thông tin đơn đặt phòng',
    banner: {
      cls: 'vh-success-banner-warn',
      icon: 'pi-info-circle',
      text: status === 'draft' ? 'Đơn đặt phòng chưa được xác nhận.' : 'Đã ghi nhận thông tin đơn đặt phòng.',
    },
    paymentBlocked,
    canPay,
    shouldPoll,
    remaining,
    statusLabel,
    paymentLabel,
  };
}
