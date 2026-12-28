import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';

const { matrixMock, saveCellsMock, roomBulkMock, ticketBulkMock } = vi.hoisted(() => ({
  matrixMock: vi.fn(),
  saveCellsMock: vi.fn(),
  roomBulkMock: vi.fn(),
  ticketBulkMock: vi.fn(),
}));

vi.mock('vue-router', () => ({ onBeforeRouteLeave: vi.fn() }));
vi.mock('@/api/pricing.api', () => ({
  pricingApi: { matrix: matrixMock, saveCells: saveCellsMock },
}));
vi.mock('@/api/roomPrices.api', () => ({ roomPricesApi: { bulk: roomBulkMock } }));
vi.mock('@/api/ticketPrices.api', () => ({ ticketPricesApi: { bulk: ticketBulkMock } }));
vi.mock('@/composables/useNotify', () => ({
  useNotify: () => ({ success: vi.fn(), info: vi.fn(), warn: vi.fn(), apiError: vi.fn() }),
}));
vi.mock('@/stores/lookup.store', () => ({
  useLookupStore: () => ({
    hotels: [{ id: 1, name: 'Hotel A', star_rating: 4, default_ticket_price: 150000 }],
    rooms: [{ id: 10, hotel_id: 1, name: 'Deluxe', included_adults: 2, max_adults: 2, max_children: 1, base_price: 1000000, extra_adult_price: 200000, is_active: true }],
    surcharges: [],
    ensureLoaded: vi.fn().mockResolvedValue(undefined),
    roomById: () => ({ id: 10, hotel_id: 1, name: 'Deluxe', base_price: 1000000, extra_adult_price: 200000 }),
    hotelById: () => ({ id: 1, name: 'Hotel A', default_ticket_price: 150000 }),
  }),
}));

import UnifiedMatrixView from './UnifiedMatrixView.vue';

function mountView() {
  return mount(UnifiedMatrixView, {
    global: {
      stubs: {
        DatePicker: true,
        MultiSelect: true,
        ProgressSpinner: true,
        QuickUpdateDialog: true,
        PricingCell: true,
        RowActionMenu: true,
        Button: {
          props: ['label'],
          emits: ['click'],
          template: '<button @click="$emit(\'click\')">{{ label }}</button>',
        },
        VirtualScroller: {
          props: ['items'],
          template: '<div><slot v-for="item in items" name="item" :item="item" /></div>',
        },
      },
    },
  });
}

describe('UnifiedMatrixView (ADM2-14, ADM2-16, ADM2-17)', () => {
  // Dữ liệu mẫu nằm trong tháng 11/2026, còn view mặc định theo ngày hiện tại.
  afterEach(() => vi.useRealTimers());
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-11-24T09:00:00') });
    vi.clearAllMocks();
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    matrixMock.mockResolvedValue({
      data: {
        room_prices: [
          { id: 1, room_id: 10, date: '2026-11-24', price: 1000000, extra_adult_price: 250000, stock: 5, is_active: true, source: 'manual' },
        ],
        surcharge_prices: [],
        ticket_prices: [],
        date_from: '2026-11-24',
        date_to: '2026-12-07',
      },
    });
    saveCellsMock.mockResolvedValue({ data: { saved: 1, errors: [] } });
    roomBulkMock.mockResolvedValue({ data: { rows_affected: 1, dates_count: 1, rooms_count: 1, cells_count: 1 } });
    ticketBulkMock.mockResolvedValue({ data: { rows_affected: 1, dates_count: 1, hotels_count: 1, cells_count: 1 } });
  });

  it('enqueues only the changed field and reconciles pendingMap when bulk stock is applied (ADM2-17)', async () => {
    const w = mountView();
    await flushPromises();

    const vm = w.vm as unknown as {
      dateFrom: Date;
      dateTo: Date;
      setRoomPriceField: (room: unknown, date: string, field: 'price' | 'extra_adult_price' | 'stock', value: number) => void;
      applyRangeForRow: (row: unknown, payload: { value: number; from: string; to: string; weekdays: number[] | null }) => Promise<void>;
      flush: () => Promise<void>;
    };

    const room = { id: 10, hotel_id: 1, name: 'Deluxe', base_price: 1000000, extra_adult_price: 200000 };
    // Edit room price cell
    vm.setRoomPriceField(room, '2026-11-24', 'price', 1200000);
    // Edit stock cell, then overwrite stock via range apply
    vm.setRoomPriceField(room, '2026-11-24', 'stock', 2);
    await vm.applyRangeForRow(
      { kind: 'room-stock', key: 'rs-10', hotel: { id: 1 }, room },
      { value: 8, from: '2026-11-24', to: '2026-11-24', weekdays: null },
    );
    await flushPromises();

    // Flush remaining pending price edit -> stock must be the reloaded server value (5 in this mock), never the stale pending 2.
    // Untouched columns are filled from current cell state because PricingCellsService (PRC-1) overwrites missing columns with 0.
    await vm.flush();
    await flushPromises();

    expect(saveCellsMock).toHaveBeenCalledTimes(1);
    const changes = saveCellsMock.mock.calls[0][0] as Array<{ fields: Record<string, unknown> }>;
    expect(changes).toHaveLength(1);
    expect(changes[0].fields).toEqual({
      price: 1200000,
      extra_adult_price: 250000,
      stock: 5,
      is_active: true,
      source: 'manual',
    });
  });

  it('resetRow on extra-adult sends { extra_adult_price: 0 } instead of { is_active: false } (ADM2-14)', async () => {
    const w = mountView();
    await flushPromises();

    const vm = w.vm as unknown as {
      resetRow: (row: unknown) => Promise<void>;
    };
    const room = { id: 10, hotel_id: 1, name: 'Deluxe' };
    await vm.resetRow({ kind: 'extra-adult', key: 'ea-10', hotel: { id: 1, name: 'H' }, room });

    expect(roomBulkMock).toHaveBeenCalledTimes(1);
    expect(roomBulkMock.mock.calls[0][1]).toEqual({ extra_adult_price: 0 });
  });

  it('legend tells users to click Cập nhật instead of claiming 600ms auto-save (ADM2-16)', async () => {
    const w = mountView();
    await flushPromises();
    const legend = w.find('.legend').text();
    expect(legend).not.toContain('600ms');
    expect(legend).toContain('Cập nhật');
  });

  it('treats inactive ticket rows as default, marks inactive room cells as Đóng bán, and reactivates on edit/range/reopen (R2A-1)', async () => {
    matrixMock.mockResolvedValueOnce({
      data: {
        room_prices: [
          { id: 1, room_id: 10, date: '2026-11-24', price: 900000, extra_adult_price: 250000, stock: 3, is_active: false, source: 'manual' },
        ],
        surcharge_prices: [],
        ticket_prices: [
          { id: 2, hotel_id: 1, route_id: 0, date: '2026-11-24', ticket_price: 250000, is_active: false },
        ],
        date_from: '2026-11-24',
        date_to: '2026-12-07',
      },
    });

    const w = mountView();
    await flushPromises();

    const vm = w.vm as unknown as {
      getTicketPrice: (hotel: { id: number; default_ticket_price: number }, date: string) => number;
      hasTicketOverride: (hotel: { id: number }, date: string) => boolean;
      setRoomPriceField: (room: unknown, date: string, field: 'price' | 'extra_adult_price' | 'stock', value: number) => void;
      applyRangeForRow: (row: unknown, payload: { value: number; from: string; to: string; weekdays: number[] | null }) => Promise<void>;
      reopenRow: (row: unknown) => Promise<void>;
      flush: () => Promise<void>;
    };

    const hotel = { id: 1, default_ticket_price: 150000 };
    const room = { id: 10, hotel_id: 1, name: 'Deluxe', base_price: 1000000, extra_adult_price: 200000 };

    // Inactive ticket row falls back to hotel.default_ticket_price
    expect(vm.getTicketPrice(hotel, '2026-11-24')).toBe(150000);
    expect(vm.hasTicketOverride(hotel, '2026-11-24')).toBe(false);

    // Inactive room row renders Đóng bán badge and closed class
    expect(w.text()).toContain('Đóng bán');
    expect(w.find('.cell.closed').exists()).toBe(true);

    // Editing only extra_adult_price keeps is_active: false
    vm.setRoomPriceField(room, '2026-11-24', 'extra_adult_price', 300000);
    await vm.flush();
    expect(saveCellsMock.mock.calls[0][0][0].fields.is_active).toBe(false);

    // Editing price reactivates the cell (is_active: true)
    saveCellsMock.mockClear();
    vm.setRoomPriceField(room, '2026-11-24', 'price', 1100000);
    await vm.flush();
    expect(saveCellsMock.mock.calls[0][0][0].fields.is_active).toBe(true);

    // applyRangeForRow sends is_active: true for ticket and room-price
    await vm.applyRangeForRow(
      { kind: 'ticket', key: 't-1', hotel },
      { value: 180000, from: '2026-11-24', to: '2026-11-24', weekdays: null },
    );
    expect(ticketBulkMock).toHaveBeenCalledWith(
      expect.objectContaining({ hotel_ids: [1] }),
      { ticket_price: 180000, is_active: true },
    );

    await vm.applyRangeForRow(
      { kind: 'room-price', key: 'rp-10', hotel, room },
      { value: 1300000, from: '2026-11-24', to: '2026-11-24', weekdays: null },
    );
    expect(roomBulkMock).toHaveBeenCalledWith(
      expect.objectContaining({ room_ids: [10] }),
      { price: 1300000, is_active: true },
    );

    // Explicit reopenRow sends { is_active: true }
    roomBulkMock.mockClear();
    await vm.reopenRow({ kind: 'room-price', key: 'rp-10', hotel, room });
    expect(roomBulkMock).toHaveBeenCalledWith(
      expect.objectContaining({ room_ids: [10] }),
      { is_active: true },
    );
  });
});
