import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import InvoicePreview from './InvoicePreview.vue';

function buildData(overrides: Partial<{
  template: 'receipt' | 'tax_invoice';
  order: Record<string, unknown>;
  items: Array<Record<string, unknown>>;
  vatRate: number;
}> = {}) {
  return {
    template: overrides.template ?? 'tax_invoice',
    amount_in_words: 'Một triệu tám trăm nghìn đồng',
    settings: {
      company_name: 'VieLimousine',
      vat_rate: overrides.vatRate ?? 10,
    },
    order: {
      code: 'VIE001',
      invoice_number: 'HD-001',
      created_at: '2026-11-24 10:00:00',
      customer_name: 'Nguyễn Văn A',
      customer_phone: '0901234567',
      checkin: '2026-12-01',
      checkout: '2026-12-03',
      nights: 2,
      adults: 2,
      children: 0,
      subtotal: 2_000_000,
      discount: 200_000,
      tax: 0,
      total: 1_800_000,
      paid_amount: 1_800_000,
      status: 'confirmed',
      ...(overrides.order ?? {}),
    },
    items: overrides.items ?? [
      {
        id: 1,
        hotel_name: 'Hotel A',
        name: 'Deluxe',
        booking_type: 'combo',
        unit_label: 'đêm',
        quantity: 1,
        nights: 2,
        checkin: '2026-12-01',
        checkout: '2026-12-03',
        line_total: 2_000_000,
      },
    ],
  };
}

describe('InvoicePreview (ADM2-8 / DATA-10)', () => {
  it('computes integer reverse VAT and pre-tax from VAT-inclusive total and shows consistent rows', () => {
    const w = mount(InvoicePreview, {
      props: { data: buildData({ vatRate: 10 }) },
    });
    const totalsText = w.find('.totals').text();
    // subtotal 2,000,000 - discount 200,000 = 1,800,000; preTax = round(1.8M*100/110) = 1,636,364; vat = 163,636
    expect(totalsText).toContain('2.000.000đ');
    expect(totalsText).toContain('200.000đ');
    expect(totalsText).toContain('1.636.364đ');
    expect(totalsText).toContain('163.636đ');
    expect(totalsText).toContain('1.800.000đ');
  });

  it('labels unit by item type: combo -> Phòng, ticket -> Vé, night -> Đêm', () => {
    const w = mount(InvoicePreview, {
      props: {
        data: buildData({
          items: [
            { id: 1, name: 'Combo 1', booking_type: 'combo', unit_label: 'đêm', quantity: 1, nights: 2, line_total: 1000 },
            { id: 2, name: 'Vé xe', booking_type: 'ticket', quantity: 2, nights: 0, line_total: 500 },
            { id: 3, name: 'Đêm phòng', booking_type: 'night', quantity: 3, nights: 3, line_total: 900 },
            { id: 4, name: 'Phòng Deluxe', booking_type: 'room', quantity: 1, nights: 2, line_total: 600 },
          ],
        }),
      },
    });
    const units = w.findAll('td.c-unit').map((el) => el.text());
    expect(units).toEqual(['Phòng', 'Vé', 'Đêm', 'Phòng']);
  });

  it('renders structured customer_vat without raw JSON and shows gross item total matching pre-discount subtotal (R2A-3)', () => {
    const w = mount(InvoicePreview, {
      props: {
        data: buildData({
          vatRate: 10,
          order: {
            subtotal: 2_000_000,
            discount: 200_000,
            total: 1_800_000,
            customer_vat: {
              company_name: 'Công ty TNHH Vie',
              tax_code: '0312345678',
              address: '123 Lê Lợi, Q1',
            },
          },
          items: [
            {
              id: 1,
              hotel_name: 'Hotel A',
              name: 'Deluxe',
              booking_type: 'combo',
              unit_label: 'phòng',
              quantity: 1,
              nights: 2,
              checkin: '2026-12-01',
              checkout: '2026-12-03',
              line_discount: 200_000,
              line_total: 1_800_000,
            },
          ],
        }),
      },
    });
    const text = w.text();
    expect(text).toContain('Công ty TNHH Vie');
    expect(text).toContain('0312345678');
    expect(text).toContain('123 Lê Lợi, Q1');
    expect(text).not.toContain('{');
    expect(text).not.toContain('}');
    expect(w.find('td.c-unit-price').text()).toBe('2.000.000đ');
    expect(w.find('td.c-total').text()).toBe('2.000.000đ');
  });

  it('ignores empty customer_vat object and keeps net line_total on receipt template (R2A-3)', () => {
    const w = mount(InvoicePreview, {
      props: {
        data: buildData({
          template: 'receipt',
          order: {
            subtotal: 2_000_000,
            discount: 200_000,
            total: 1_800_000,
            customer_vat: {},
          },
          items: [
            {
              id: 1,
              hotel_name: 'Hotel A',
              name: 'Deluxe',
              booking_type: 'room',
              quantity: 1,
              nights: 2,
              line_discount: 200_000,
              line_total: 1_800_000,
            },
          ],
        }),
      },
    });
    expect(w.text()).not.toContain('MST khách hàng');
    expect(w.find('td.c-total').text()).toBe('1.800.000đ');
  });
});
