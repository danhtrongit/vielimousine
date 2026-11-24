<?php
declare(strict_types=1);

namespace Vie\Validation\Schemas;

final class CouponValidation
{
    public static function createRules(): array
    {
        return [
            'code'                 => 'required|string|max:50|unique:vie_coupon,code',
            'description'          => 'nullable|string',
            'type'                 => 'required|string|in:percentage,fixed',
            'value'                => 'required|float|min:0',
            'min_order'            => 'float|min:0',
            'max_discount'         => 'nullable|float|min:0',
            'usage_limit'          => 'nullable|int|min:0',
            'usage_limit_per_user' => 'nullable|int|min:0',
            'valid_from'           => 'nullable|string',
            'valid_to'             => 'nullable|string',
            'hotel_ids'            => 'nullable|array',
            'hotel_ids.*'          => 'required|int|exists:vie_hotel,id',
            'room_ids'             => 'nullable|array',
            'room_ids.*'           => 'required|int|exists:vie_room,id',
            'booking_types'        => 'nullable|array',
            'booking_types.*'      => 'required|string|in:room,combo',
            'is_active'            => 'bool',
            'sales_only'           => 'bool',
        ];
    }

    public static function updateRules(int $id): array
    {
        return [
            'code'                 => 'string|min:1|max:50|unique:vie_coupon,code,' . $id,
            'description'          => 'nullable|string',
            'type'                 => 'string|in:percentage,fixed',
            'value'                => 'float|min:0',
            'min_order'            => 'float|min:0',
            'max_discount'         => 'nullable|float|min:0',
            'usage_limit'          => 'nullable|int|min:0',
            'usage_limit_per_user' => 'nullable|int|min:0',
            'valid_from'           => 'nullable|string',
            'valid_to'             => 'nullable|string',
            'hotel_ids'            => 'nullable|array',
            'hotel_ids.*'          => 'required|int|exists:vie_hotel,id',
            'room_ids'             => 'nullable|array',
            'room_ids.*'           => 'required|int|exists:vie_room,id',
            'booking_types'        => 'nullable|array',
            'booking_types.*'      => 'required|string|in:room,combo',
            'is_active'            => 'bool',
            'sales_only'           => 'bool',
        ];
    }

    /**
     * Ràng buộc chéo cho tạo mới / cập nhật / tạo hàng loạt mã giảm giá (PRC-9 + AUTH-17):
     * - `percentage`: giá trị trong khoảng 1..100
     * - Số tiền (`value`, `min_order`, `max_discount`) >= 0
     * - Lượt dùng (`usage_limit`, `usage_limit_per_user`) >= 0; `usage_limit_per_user <= usage_limit` (khi cả hai > 0)
     * - `usage_limit >= used_count` (khi cập nhật mã đã có lượt dùng)
     * - `valid_from` / `valid_to` đúng định dạng ngày giờ và `valid_to >= valid_from`
     *
     * @return array<int, array{code: string, field: ?string, message: string}>
     */
    public static function crossValidate(array $data, ?array $existing = null, string $fieldPrefix = ''): array
    {
        $errors    = [];
        $effective = $existing !== null ? array_merge($existing, $data) : $data;

        $type      = (string) ($effective['type'] ?? '');
        $hasValue  = array_key_exists('value', $effective) && $effective['value'] !== null && $effective['value'] !== '';
        $value     = $hasValue ? (float) $effective['value'] : null;

        if ($value !== null && $value < 0) {
            $errors[] = [
                'code'    => 'validation_error',
                'field'   => $fieldPrefix . 'value',
                'message' => 'Giá trị giảm giá không được nhỏ hơn 0',
            ];
        } elseif ($type === 'percentage' && ($value === null || $value < 1 || $value > 100)) {
            $errors[] = [
                'code'    => 'validation_error',
                'field'   => $fieldPrefix . 'value',
                'message' => 'Giảm theo phần trăm phải nằm trong khoảng từ 1 đến 100',
            ];
        }

        if (isset($effective['min_order']) && $effective['min_order'] !== '' && (float) $effective['min_order'] < 0) {
            $errors[] = [
                'code'    => 'validation_error',
                'field'   => $fieldPrefix . 'min_order',
                'message' => 'Đơn tối thiểu không được nhỏ hơn 0',
            ];
        }

        if (isset($effective['max_discount']) && $effective['max_discount'] !== '' && (float) $effective['max_discount'] < 0) {
            $errors[] = [
                'code'    => 'validation_error',
                'field'   => $fieldPrefix . 'max_discount',
                'message' => 'Mức giảm tối đa không được nhỏ hơn 0',
            ];
        }

        $usageLimit = array_key_exists('usage_limit', $effective) && $effective['usage_limit'] !== null && $effective['usage_limit'] !== ''
            ? (int) $effective['usage_limit']
            : null;
        $perUser = array_key_exists('usage_limit_per_user', $effective) && $effective['usage_limit_per_user'] !== null && $effective['usage_limit_per_user'] !== ''
            ? (int) $effective['usage_limit_per_user']
            : null;

        if ($usageLimit !== null && $usageLimit < 0) {
            $errors[] = [
                'code'    => 'validation_error',
                'field'   => $fieldPrefix . 'usage_limit',
                'message' => 'Giới hạn lượt sử dụng không được nhỏ hơn 0',
            ];
        }

        if ($perUser !== null && $perUser < 0) {
            $errors[] = [
                'code'    => 'validation_error',
                'field'   => $fieldPrefix . 'usage_limit_per_user',
                'message' => 'Giới hạn lượt dùng mỗi khách không được nhỏ hơn 0',
            ];
        }

        if ($usageLimit !== null && $usageLimit > 0 && $perUser !== null && $perUser > $usageLimit) {
            $errors[] = [
                'code'    => 'validation_error',
                'field'   => $fieldPrefix . 'usage_limit_per_user',
                'message' => 'Số lượt dùng mỗi khách không được vượt quá tổng số lượt dùng tối đa',
            ];
        }

        $usedCount = (int) ($existing['used_count'] ?? $effective['used_count'] ?? 0);
        if ($usageLimit !== null && $usageLimit < $usedCount) {
            $errors[] = [
                'code'    => 'validation_error',
                'field'   => $fieldPrefix . 'usage_limit',
                'message' => sprintf(
                    'Giới hạn lượt sử dụng (%d) không được nhỏ hơn số lượt đã dùng (%d)',
                    $usageLimit,
                    $usedCount
                ),
            ];
        }

        $fromRaw = $effective['valid_from'] ?? null;
        $toRaw   = $effective['valid_to']   ?? null;
        $fromTs  = null;
        $toTs    = null;

        if (is_string($fromRaw) && trim($fromRaw) !== '') {
            $fromTs = self::parseDateTime(trim($fromRaw), false);
            if ($fromTs === null) {
                $errors[] = [
                    'code'    => 'validation_error',
                    'field'   => $fieldPrefix . 'valid_from',
                    'message' => 'Thời gian bắt đầu hiệu lực không hợp lệ',
                ];
            }
        }

        if (is_string($toRaw) && trim($toRaw) !== '') {
            $toTs = self::parseDateTime(trim($toRaw), true);
            if ($toTs === null) {
                $errors[] = [
                    'code'    => 'validation_error',
                    'field'   => $fieldPrefix . 'valid_to',
                    'message' => 'Thời gian kết thúc hiệu lực không hợp lệ',
                ];
            }
        }

        if ($fromTs !== null && $toTs !== null && $toTs < $fromTs) {
            $errors[] = [
                'code'    => 'validation_error',
                'field'   => $fieldPrefix . 'valid_to',
                'message' => 'Thời gian kết thúc hiệu lực phải sau hoặc bằng thời gian bắt đầu',
            ];
        }

        return $errors;
    }

    private static function parseDateTime(string $value, bool $endOfDayIfDateOnly): ?int
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $parts = explode('-', $value);
            if (!checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0])) {
                return null;
            }
            $value .= $endOfDayIfDateOnly ? ' 23:59:59' : ' 00:00:00';
        }
        $ts = strtotime($value);
        return $ts === false ? null : $ts;
    }
}
