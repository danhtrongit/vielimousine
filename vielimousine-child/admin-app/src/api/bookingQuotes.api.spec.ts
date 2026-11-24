import { beforeEach, describe, expect, it, vi } from 'vitest';

const postMock = vi.hoisted(() => vi.fn());

vi.mock('./client', () => ({
  api: {
    get: vi.fn(),
    post: postMock,
    put: vi.fn(),
  },
}));

import { bookingQuotesApi } from './bookingQuotes.api';

describe('bookingQuotesApi.resolvePaymentReview', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('posts receipt_id and action to payment-review/resolve and unwraps Envelope', async () => {
    const payload = { data: { id: 12, payment_review: false, paid_amount: 1_000_000, payments: [] } };
    postMock.mockResolvedValueOnce({ data: payload });

    const result = await bookingQuotesApi.resolvePaymentReview(12, { receipt_id: 99, action: 'accept' });

    expect(postMock).toHaveBeenCalledWith('/booking-quotes/12/payment-review/resolve', {
      receipt_id: 99,
      action: 'accept',
    });
    expect(result).toEqual(payload);
  });
});
