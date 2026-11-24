import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import MediaThumb from './MediaThumb.vue';

describe('MediaThumb accessibility (ADM2-9)', () => {
  it('supports keyboard focus, ARIA button/pressed state, and Enter/Space activation when clickable', async () => {
    const w = mount(MediaThumb, {
      props: {
        item: {
          id: 1,
          title: 'Ảnh phòng',
          alt: 'Phòng biển',
          caption: '',
          url: '/img.jpg',
          mime: 'image/jpeg',
          width: 100,
          height: 100,
          filesize: 1000,
          sizes: {},
        },
        clickable: true,
        selected: true,
      },
    });

    const el = w.find('.thumb');
    expect(el.attributes('tabindex')).toBe('0');
    expect(el.attributes('role')).toBe('button');
    expect(el.attributes('aria-pressed')).toBe('true');

    await el.trigger('keydown.enter');
    await el.trigger('keydown.space');
    expect(w.emitted('click')).toHaveLength(2);
  });
});
