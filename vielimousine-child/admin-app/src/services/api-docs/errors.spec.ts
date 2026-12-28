import { AxiosError } from 'axios';
import { describe, expect, it } from 'vitest';
import { loadErrorMessage } from './errors';

describe('loadErrorMessage', () => {
  it('prefers the server message and never shows the English axios text', () => {
    expect(loadErrorMessage({ response: { status: 403, data: { errors: [{ message: 'Không đủ quyền' }] } } })).toBe('Không đủ quyền');
    expect(loadErrorMessage({ message: 'Request failed', response: { status: 500, data: '<html>' } })).toContain('lỗi 500');
    expect(loadErrorMessage(new AxiosError('Network Error'))).toContain('Không kết nối được');
  });
});
