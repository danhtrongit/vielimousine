import { describe, expect, it } from 'vitest';
import { createDefaultQuote, lineTotal, quoteAmounts, validateQuote } from './bookingQuoteForm';

describe('booking quote form helpers', () => {
  it('creates useful defaults with a future expiry and no manual price lines', () => {
    const quote = createDefaultQuote(new Date('2026-09-22T09:00:00'));
    expect(quote.deposit_type).toBe('percent');
    expect(quote.deposit_value).toBe(30);
    expect(quote.lines).toHaveLength(0);
    expect(quote.items).toHaveLength(0);
    expect(quote.valid_until).toContain('2026-09-29');
  });

  it('calculates totals and clamps deposit to total', () => {
    const quote = createDefaultQuote();
    quote.lines = [{ label: 'Xe', quantity: 2, unit: 'chuyến', unit_price: 1_000_000 }];
    quote.discount = 250_000;
    quote.deposit_type = 'fixed';
    quote.deposit_value = 9_000_000;
    expect(lineTotal(quote.lines[0])).toBe(2_000_000);
    expect(quoteAmounts(quote)).toEqual({ subtotal: 2_000_000, total: 1_750_000, deposit: 1_750_000, remaining: 0 });
  });

  it('requires a room selection only when publishing', () => {
    const quote = createDefaultQuote();
    quote.customer_name = 'Nguyễn Văn A';
    quote.title = 'Xe đi Hạ Long';
    expect(validateQuote(quote)).toEqual([]);
    expect(validateQuote(quote, true)).toContain('Vui lòng chọn ít nhất một phòng và khoảng ngày để phát hành.');
  });

  it('allows an incomplete draft to be saved for later', () => {
    const quote = createDefaultQuote();
    quote.customer_name = '';
    quote.title = '';
    quote.lines = [];
    quote.deposit_value = 0;
    expect(validateQuote(quote)).toEqual([]);
    expect(validateQuote(quote, true)).toContain('Vui lòng nhập tên khách hàng hoặc tên đoàn.');
  });

  it('validates discount against subtotalOverride when lines are empty on new quotes', () => {
    const quote = createDefaultQuote();
    quote.items = [{
      room_id: 9, booking_type: 'room', checkin: '2026-09-25', checkout: '2026-09-27',
      adults: 2, child_ages: [], user_rooms: 1,
    }];
    quote.lines = [];
    quote.discount = 200_000;
    expect(validateQuote(quote, false, 5_000_000)).toEqual([]);
    quote.discount = 6_000_000;
    expect(validateQuote(quote, false, 5_000_000)).toContain('Giảm giá không được vượt quá tạm tính.');
  });
});
