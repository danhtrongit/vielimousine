import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import BookingQuotePreview from './BookingQuotePreview.vue';
import { createDefaultQuote, quoteToPayload } from './bookingQuoteForm';
import type { BookingQuote } from '@/types/bookingQuote';

function makeQuote(overrides: Partial<BookingQuote> = {}): BookingQuote {
  return {
    id: 10,
    public_id: 'a'.repeat(32),
    code: 'VQ000010',
    sales_user_id: 3,
    customer_id: null,
    status: 'published',
    effective_status: 'published',
    payment_status: 'paid',
    customer_name: 'Nguyễn Văn A',
    customer_phone: '0900000000',
    customer_email: null,
    title: 'Vie Hotel — Deluxe',
    image_url: null,
    greeting: 'Xin chào',
    trip_start: '2026-12-01',
    trip_end: '2026-12-03',
    description: null,
    inclusions: null,
    exclusions: null,
    terms: null,
    contact_name: 'Vie Limo',
    contact_phone: '0900000000',
    contact_zalo: null,
    items: [{ room_id: 1, booking_type: 'room', checkin: '2026-12-01', checkout: '2026-12-03', adults: 2, child_ages: [], user_rooms: 1 }],
    lines: [{ label: 'Vie Hotel - Deluxe', quantity: 1, unit: 'gói lưu trú', unit_price: 5_000_000, line_total: 5_000_000 }],
    discount: 500_000,
    deposit_type: 'percent',
    deposit_value: 30,
    subtotal: 5_000_000,
    total: 4_500_000,
    deposit_amount: 1_500_000,
    paid_amount: 4_500_000,
    remaining_amount: 3_000_000,
    due_amount: 0,
    payment_review: false,
    valid_until: '2026-11-30 23:59:00',
    expires_at: '2026-11-30T23:59:00+07:00',
    can_checkout: false,
    public_url: 'https://vielimousine.com/booking/' + 'a'.repeat(32),
    brand: null,
    published_at: '2026-11-20 10:00:00',
    created_at: '2026-11-20 09:00:00',
    updated_at: '2026-11-20 10:00:00',
    ...overrides,
  };
}

describe('BookingQuotePreview', () => {
  it('shows "Chưa có giá, bấm Tính giá" instead of 0 for a draft with room selected but no pricing or lines', () => {
    const model = createDefaultQuote();
    model.items = [{
      room_id: 5,
      booking_type: 'room',
      checkin: '2026-12-01',
      checkout: '2026-12-03',
      adults: 2,
      child_ages: [],
      user_rooms: 1,
    }];
    model.lines = [];

    const wrapper = mount(BookingQuotePreview, {
      props: {
        model,
        amounts: { subtotal: 0, total: 0, deposit: 0, remaining: 0 },
        lines: [],
      },
      global: { stubs: { Tag: true } },
    });

    expect(wrapper.text()).toContain('Chưa có giá, bấm Tính giá');
    expect(wrapper.text()).not.toContain('0đ');
  });

  it('displays server-stored deposit and totals for non-editable published/paid quotes instead of recomputed form values', () => {
    const serverQuote = makeQuote({
      status: 'published',
      effective_status: 'published',
      payment_status: 'paid',
      subtotal: 5_000_000,
      discount: 500_000,
      total: 4_500_000,
      deposit_amount: 1_500_000,
      remaining_amount: 3_000_000,
    });
    const model = quoteToPayload(serverQuote);
    // Simulate stale/divergent form values or recomputed props.amounts passed by parent
    model.discount = 0;
    model.deposit_type = 'percent';
    model.deposit_value = 50;

    const wrapper = mount(BookingQuotePreview, {
      props: {
        model,
        quote: serverQuote,
        amounts: { subtotal: 5_000_000, total: 4_500_000, deposit: 2_250_000, remaining: 2_250_000 },
      },
      global: { stubs: { Tag: true } },
    });

    const text = wrapper.text();
    expect(text).toContain('5.000.000đ');
    expect(text).toContain('500.000đ');
    expect(text).toContain('4.500.000đ');
    expect(text).toContain('1.500.000đ');
    expect(text).toContain('3.000.000đ');
    expect(text).not.toContain('2.250.000đ');
  });
});
