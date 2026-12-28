import type { AxiosError } from 'axios';
import type { ApiError } from '@/types/envelope';

/** Thông báo tiếng Việt cho lỗi tải dữ liệu: ưu tiên lời của máy chủ, không để lộ câu tiếng Anh của axios. */
export function loadErrorMessage(e: unknown): string {
  const err = e as Partial<AxiosError<{ errors?: ApiError[] | null }>> & Error;
  const message = err.response?.data?.errors?.[0]?.message;
  if (message) return message;
  if (err.response) return `Máy chủ trả về lỗi ${err.response.status}. Thử lại sau ít phút.`;
  if (err.isAxiosError) return 'Không kết nối được máy chủ. Kiểm tra mạng rồi thử lại.';
  return err.message;
}
