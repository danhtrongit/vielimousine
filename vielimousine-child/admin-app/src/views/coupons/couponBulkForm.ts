import type { CouponTemplate } from '@/api/coupons.api';

// Các trần dưới đây PHẢI khớp backend:
// inc/src/Service/Coupon/CouponBulkService.php + CouponCodeGenerator.php
export const MAX_QUANTITY = 500;
export const MIN_RANDOM_LENGTH = 4;
export const MAX_RANDOM_LENGTH = 16;
export const CODE_MAX_LENGTH = 50;

/** Ký tự cho phép ở tiền tố/hậu tố — khớp CouponCodeGenerator::AFFIX_PATTERN. */
const AFFIX_RE = /^[A-Z0-9_-]*$/;

/** Mã lưu dạng in hoa; chuẩn hoá y như CouponCodeGenerator::normalizeAffix(). */
export function normalizeAffix(affix: string | null | undefined): string {
  return (affix ?? '').trim().toUpperCase();
}

/**
 * Định dạng Date theo giờ địa phương thành 'YYYY-MM-DD HH:mm:ss' (tránh toISOString() bị lệch UTC-7).
 */
export function toLocalMysql(d: Date | null): string | null {
  if (!d || Number.isNaN(d.getTime())) return null;
  const pad = (n: number) => String(n).padStart(2, '0');
  return (
    `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ` +
    `${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`
  );
}

/**
 * Parse chuỗi 'YYYY-MM-DD HH:mm:ss' (hoặc 'YYYY-MM-DD') thành Date theo giờ địa phương.
 */
export function parseLocalMysql(s: string | null | undefined): Date | null {
  if (!s) return null;
  const m = s.trim().match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?/);
  if (m) {
    return new Date(
      Number(m[1]),
      Number(m[2]) - 1,
      Number(m[3]),
      Number(m[4] ?? 0),
      Number(m[5] ?? 0),
      Number(m[6] ?? 0),
    );
  }
  const d = new Date(s);
  return Number.isNaN(d.getTime()) ? null : d;
}

export type CouponFieldsInput = Partial<
  Pick<
    CouponTemplate,
    'type' | 'value' | 'min_order' | 'max_discount' | 'usage_limit' | 'usage_limit_per_user' | 'valid_from' | 'valid_to'
  >
>;

/**
 * Cross-field validation dùng chung cho CouponDetailView và CouponBulkView.
 */
export function validateCouponFields(c: CouponFieldsInput): string | null {
  const val = c.value;
  if (c.type === 'percentage') {
    if (val === null || val === undefined || Number.isNaN(Number(val)) || Number(val) < 1 || Number(val) > 100) {
      return 'Giảm theo phần trăm phải từ 1 đến 100.';
    }
  } else if (c.type === 'fixed') {
    if (val === null || val === undefined || Number.isNaN(Number(val)) || Number(val) <= 0) {
      return 'Giá trị giảm cố định phải lớn hơn 0.';
    }
  }

  if (c.min_order !== null && c.min_order !== undefined && Number(c.min_order) < 0) {
    return 'Đơn tối thiểu không được âm.';
  }
  if (c.max_discount !== null && c.max_discount !== undefined && Number(c.max_discount) < 0) {
    return 'Giảm tối đa không được âm.';
  }
  if (c.usage_limit !== null && c.usage_limit !== undefined && Number(c.usage_limit) < 0) {
    return 'Số lượt dùng tối đa không được âm.';
  }
  if (c.usage_limit_per_user !== null && c.usage_limit_per_user !== undefined && Number(c.usage_limit_per_user) < 0) {
    return 'Số lượt dùng / user không được âm.';
  }
  if (
    c.usage_limit !== null &&
    c.usage_limit !== undefined &&
    Number(c.usage_limit) > 0 &&
    c.usage_limit_per_user !== null &&
    c.usage_limit_per_user !== undefined &&
    Number(c.usage_limit_per_user) > Number(c.usage_limit)
  ) {
    return 'Số lượt dùng / user không được vượt quá tổng số lượt dùng tối đa.';
  }

  if (c.valid_from && c.valid_to && c.valid_to < c.valid_from) {
    return 'Hiệu lực đến phải sau hiệu lực từ.';
  }

  return null;
}

export interface BulkFormInput {
  quantity?: number | null;
  prefix: string;
  suffix: string;
  randomLength: number | null;
  template: CouponFieldsInput;
}

/**
 * Chặn sớm ở client những gì CouponBulkValidation::crossValidate() sẽ từ chối —
 * trả về thông báo lỗi đầu tiên, hoặc null nếu hợp lệ.
 */
export function validateBulkForm(input: BulkFormInput): string | null {
  if (input.quantity !== undefined) {
    const q = input.quantity;
    if (q === null || Number.isNaN(Number(q)) || !Number.isInteger(q) || q < 1 || q > MAX_QUANTITY) {
      return `Số lượng mã phải từ 1 đến ${MAX_QUANTITY}.`;
    }
  }

  const randLen = input.randomLength;
  if (
    randLen === null ||
    randLen === undefined ||
    Number.isNaN(Number(randLen)) ||
    randLen < MIN_RANDOM_LENGTH ||
    randLen > MAX_RANDOM_LENGTH
  ) {
    return `Độ dài phần ngẫu nhiên phải từ ${MIN_RANDOM_LENGTH} đến ${MAX_RANDOM_LENGTH}.`;
  }

  const prefix = normalizeAffix(input.prefix);
  const suffix = normalizeAffix(input.suffix);

  if (!AFFIX_RE.test(prefix) || !AFFIX_RE.test(suffix)) {
    return 'Tiền tố / hậu tố chỉ được chứa chữ, số, gạch ngang và gạch dưới.';
  }

  const length = prefix.length + Math.max(0, randLen) + suffix.length;
  if (length > CODE_MAX_LENGTH) {
    return `Tổng độ dài mã ${length} ký tự — tối đa ${CODE_MAX_LENGTH}.`;
  }

  return validateCouponFields(input.template);
}
