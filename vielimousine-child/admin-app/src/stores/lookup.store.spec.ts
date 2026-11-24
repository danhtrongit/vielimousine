import { describe, it, expect, vi, beforeEach } from 'vitest';
import { setActivePinia, createPinia } from 'pinia';

const { hotelsListMock } = vi.hoisted(() => ({
  hotelsListMock: vi.fn(),
}));

vi.mock('@/api/hotels.api', () => ({ hotelsApi: { list: hotelsListMock } }));
vi.mock('@/api/rooms.api', () => ({ roomsApi: { list: vi.fn().mockResolvedValue({ data: [], meta: { pagination: { total_pages: 1 } } }) } }));
vi.mock('@/api/surcharges.api', () => ({ surchargesApi: { list: vi.fn().mockResolvedValue({ data: [], meta: { pagination: { total_pages: 1 } } }) } }));
vi.mock('@/api/users.api', () => ({ usersApi: { list: vi.fn().mockResolvedValue({ data: [] }) } }));
vi.mock('@/api/settings.api', () => ({ settingsApi: { getOrderSources: vi.fn().mockResolvedValue({ data: { sources: [] } }) } }));

import { useLookupStore } from './lookup.store';

describe('useLookupStore concurrent ensureLoaded (ADM2-3)', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    hotelsListMock.mockReset();
  });

  it('deduplicates concurrent ensureLoaded calls and resolves both after hotels are populated', async () => {
    let resolveHotels!: (v: unknown) => void;
    hotelsListMock.mockImplementation(
      () => new Promise((res) => { resolveHotels = res; }),
    );

    const store = useLookupStore();
    const p1 = store.ensureLoaded();
    const p2 = store.ensureLoaded();

    expect(hotelsListMock).toHaveBeenCalledTimes(1);

    resolveHotels({
      data: [{ id: 1, name: 'Hôtel &amp; Spa' }],
      meta: { pagination: { total_pages: 1 } },
    });

    await Promise.all([p1, p2]);
    expect(store.loaded).toBe(true);
    expect(store.hotels).toHaveLength(1);
    expect(store.hotels[0].name).toBe('Hôtel & Spa');
  });
});
