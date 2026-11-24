<?php
declare(strict_types=1);

namespace Vie\Service\Coupon;

use Vie\Repository\CouponRepository;
use Vie\Repository\CouponUsageRepository;

final class CouponService
{
    public function __construct(
        private readonly CouponRepository $couponRepo,
        private readonly CouponUsageRepository $usageRepo,
    ) {
    }

    public static function normalizeEmail(?string $email): string
    {
        $trimmed = trim((string) ($email ?? ''));
        if ($trimmed === '') {
            return '';
        }
        return function_exists('mb_strtolower')
            ? mb_strtolower($trimmed, 'UTF-8')
            : strtolower($trimmed);
    }

    /**
     * Validate coupon for a preview/single-item context. Never increments usage.
     *
     * @return array{valid: bool, coupon: ?array, discount: int, messages: string[]}
     */
    public function validate(
        string $code,
        int $subtotal,
        ?int $hotelId,
        ?int $roomId,
        ?string $bookingType,
        ?string $userEmail,
        bool $isStaff = false,
    ): array {
        $coupon = $this->couponRepo->findByCode(trim($code));

        if ($coupon === null) {
            return [
                'valid'    => false,
                'coupon'   => null,
                'discount' => 0,
                'messages' => ['Mã giảm giá không tồn tại'],
            ];
        }

        $messages = array_merge(
            $this->checkCouponLevelRules($coupon, $subtotal, $userEmail, $isStaff),
            $this->checkItemRestrictions($coupon, $hotelId, $roomId, $bookingType)
        );

        if ($messages !== []) {
            return [
                'valid'    => false,
                'coupon'   => $coupon,
                'discount' => 0,
                'messages' => $messages,
            ];
        }

        $discount = $this->calc($coupon, $subtotal);

        return [
            'valid'    => true,
            'coupon'   => $coupon,
            'discount' => $discount,
            'messages' => ['Áp dụng thành công'],
        ];
    }

    /**
     * Đánh giá mã giảm giá cho đơn nhiều sản phẩm (ORD-11):
     * - Kiểm tra điều kiện cấp đơn (is_active, sales_only, thời hạn, min_order trên tổng đơn,
     *   usage_limit, usage_limit_per_user theo email đã chuẩn hoá).
     * - Kiểm tra phạm vi áp dụng (hotel_ids, room_ids, booking_types) trên TỪNG sản phẩm.
     * - Chỉ cộng tạm tính của các sản phẩm hợp lệ để tính mức giảm. Nếu không có sản phẩm nào
     *   hợp lệ → trả `valid = false`.
     *
     * @param array<int, array{hotel_id: ?int, room_id: ?int, booking_type: ?string, subtotal: int}> $itemsContext
     * @return array{valid: bool, coupon: ?array, discount: int, eligible_indices: int[], eligible_subtotal: int, messages: string[]}
     */
    public function evaluateForOrder(
        string $code,
        int $orderSubtotal,
        array $itemsContext,
        ?string $userEmail,
        bool $isStaff = false,
    ): array {
        $coupon = $this->couponRepo->findByCode(trim($code));

        if ($coupon === null) {
            return [
                'valid'             => false,
                'coupon'            => null,
                'discount'          => 0,
                'eligible_indices'  => [],
                'eligible_subtotal' => 0,
                'messages'          => ['Mã giảm giá không tồn tại'],
            ];
        }

        $messages = $this->checkCouponLevelRules($coupon, $orderSubtotal, $userEmail, $isStaff);

        $eligibleIndices  = [];
        $eligibleSubtotal = 0;
        $restrictionMsgs  = [];

        foreach ($itemsContext as $idx => $ctx) {
            $itemErrors = $this->checkItemRestrictions(
                $coupon,
                $ctx['hotel_id'] ?? null,
                $ctx['room_id'] ?? null,
                $ctx['booking_type'] ?? null
            );
            if ($itemErrors === []) {
                $eligibleIndices[] = (int) $idx;
                $eligibleSubtotal += max(0, (int) ($ctx['subtotal'] ?? 0));
            } else {
                foreach ($itemErrors as $err) {
                    $restrictionMsgs[$err] = true;
                }
            }
        }

        if ($eligibleIndices === []) {
            if ($restrictionMsgs !== []) {
                $messages = array_merge($messages, array_keys($restrictionMsgs));
            } else {
                $messages[] = 'Không có sản phẩm nào trong đơn đủ điều kiện áp dụng mã giảm giá';
            }
        }

        if ($messages !== []) {
            return [
                'valid'             => false,
                'coupon'            => $coupon,
                'discount'          => 0,
                'eligible_indices'  => [],
                'eligible_subtotal' => 0,
                'messages'          => $messages,
            ];
        }

        $discount = $this->calc($coupon, $eligibleSubtotal);

        return [
            'valid'             => true,
            'coupon'            => $coupon,
            'discount'          => $discount,
            'eligible_indices'  => $eligibleIndices,
            'eligible_subtotal' => $eligibleSubtotal,
            'messages'          => ['Áp dụng thành công'],
        ];
    }

    public function isEligible(array $coupon, ?int $hotelId, ?int $roomId, ?string $bookingType): bool
    {
        return $this->checkItemRestrictions($coupon, $hotelId, $roomId, $bookingType) === [];
    }

    /**
     * @return string[]
     */
    public function checkItemRestrictions(
        array $coupon,
        ?int $hotelId,
        ?int $roomId,
        ?string $bookingType,
    ): array {
        $messages = [];

        $hotelIds = $coupon['hotel_ids'] ?? null;
        if (is_array($hotelIds) && $hotelIds !== []) {
            $allowedHotels = array_map('intval', $hotelIds);
            if ($hotelId === null || !in_array($hotelId, $allowedHotels, true)) {
                $messages[] = 'Mã giảm giá không áp dụng cho khách sạn này';
            }
        }

        $roomIds = $coupon['room_ids'] ?? null;
        if (is_array($roomIds) && $roomIds !== []) {
            $allowedRooms = array_map('intval', $roomIds);
            if ($roomId === null || !in_array($roomId, $allowedRooms, true)) {
                $messages[] = 'Mã giảm giá không áp dụng cho phòng này';
            }
        }

        $bookingTypes = $coupon['booking_types'] ?? null;
        if (is_array($bookingTypes) && $bookingTypes !== []) {
            $allowedTypes = array_map('strval', $bookingTypes);
            if ($bookingType === null || $bookingType === '' || !in_array($bookingType, $allowedTypes, true)) {
                $messages[] = 'Mã giảm giá không áp dụng cho loại đặt này';
            }
        }

        return $messages;
    }

    public function calc(array $coupon, int $subtotal): int
    {
        if ($subtotal <= 0) {
            return 0;
        }

        $type  = (string) ($coupon['type'] ?? 'fixed');
        $value = (float) ($coupon['value'] ?? 0);

        if ($type === 'percent' || $type === 'percentage') {
            $discount = (int) floor($subtotal * $value / 100);
            $cap = $coupon['max_discount'] ?? null;
            if ($cap !== null && (int) $cap > 0) {
                $discount = min($discount, (int) $cap);
            }
            return max(0, min($discount, $subtotal));
        }

        return max(0, (int) min($value, $subtotal));
    }

    /**
     * Ghi nhận coupon được dùng cho đơn một cách nguyên tử (PRC-2):
     * 1. Khóa dòng `vie_coupon` (`SELECT ... FOR UPDATE`) trong transaction hiện tại
     *    để tuần tự hóa cả kiểm tra `usage_limit_per_user` lẫn `usage_limit`.
     * 2. Chuẩn hoá email (trim + lowercase), kiểm tra lại giới hạn theo email.
     * 3. Tăng `used_count` có điều kiện (`incrementUsedAtomic`).
     * 4. Ghi bản ghi `vie_coupon_usage`.
     *
     * @throws CouponException khi hết lượt tổng hoặc hết lượt theo email.
     */
    public function recordUsage(int $couponId, int $orderId, ?string $email, int $discount): void
    {
        $coupon = $this->couponRepo->findForUpdate($couponId);
        if ($coupon === null) {
            throw new CouponException(['Mã giảm giá không tồn tại']);
        }

        $normEmail = self::normalizeEmail($email);
        $perUser   = $coupon['usage_limit_per_user'] ?? null;
        if ($perUser !== null && (int) $perUser > 0) {
            if ($normEmail === '') {
                throw new CouponException(['Mã yêu cầu email']);
            }
            // Locking read: under REPEATABLE READ a plain SELECT would read the transaction's
            // snapshot (possibly taken before the coupon lock was granted) and miss a concurrent usage.
            $usedByEmail = $this->countUsageForEmail($couponId, $normEmail, true);
            if ($usedByEmail >= (int) $perUser) {
                throw new CouponException(['Bạn đã sử dụng hết lượt cho mã này']);
            }
        }

        $claimed = $this->couponRepo->incrementUsedAtomic($couponId);
        if (!$claimed) {
            throw new CouponException(['Mã giảm giá đã hết lượt sử dụng.']);
        }

        $this->usageRepo->create([
            'coupon_id'  => $couponId,
            'order_id'   => $orderId,
            'user_email' => $normEmail !== '' ? $normEmail : null,
            'discount'   => $discount,
        ]);
    }

    /**
     * Hoàn lại lượt dùng mã giảm giá khi đơn hủy hoặc no-show (ORD-9).
     * Idempotent: chỉ giảm `used_count` khi thực sự xóa được dòng `vie_coupon_usage`
     * của đơn đó (gọi lặp lần 2 sẽ trả về false và không giảm thêm).
     */
    public function releaseUsage(int $orderId): bool
    {
        if ($orderId <= 0) {
            return false;
        }

        $rows = $this->usageRepo->findByOrderId($orderId);
        if ($rows === []) {
            return false;
        }

        $released = false;
        foreach ($rows as $row) {
            $usageId  = (int) ($row['id'] ?? 0);
            $couponId = (int) ($row['coupon_id'] ?? 0);
            if ($usageId <= 0 || $couponId <= 0) {
                continue;
            }
            if ($this->usageRepo->deleteById($usageId)) {
                $this->couponRepo->decrementUsed($couponId, 1);
                $released = true;
            }
        }

        return $released;
    }

    /**
     * Đếm số lượt đã dùng của một email cho một coupon, chuẩn hoá chữ thường + cắt khoảng trắng,
     * chỉ tính các đơn hiệu lực (loại trừ `cancelled`, `no_show`, `draft`).
     */
    public function countUsageForEmail(int $couponId, string $email, bool $forUpdate = false): int
    {
        $normEmail = self::normalizeEmail($email);
        if ($couponId <= 0 || $normEmail === '') {
            return 0;
        }

        global $wpdb;
        $usageTable = $wpdb->prefix . 'vie_coupon_usage';
        $orderTable = $wpdb->prefix . 'vie_order';
        $lockSql    = $forUpdate ? ' FOR UPDATE' : '';

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*)
               FROM {$usageTable} u
               LEFT JOIN {$orderTable} o ON o.id = u.order_id
              WHERE u.coupon_id = %d
                AND LOWER(TRIM(u.user_email)) = %s
                AND (o.id IS NULL OR o.status NOT IN ('cancelled', 'no_show', 'draft')){$lockSql}",
            $couponId,
            $normEmail
        ));
    }

    /**
     * @return string[]
     */
    private function checkCouponLevelRules(
        array $coupon,
        int $subtotal,
        ?string $userEmail,
        bool $isStaff,
    ): array {
        $messages = [];

        if (!($coupon['is_active'] ?? false)) {
            $messages[] = 'Mã giảm giá đã bị vô hiệu hóa';
        }

        if (!empty($coupon['sales_only']) && !$isStaff) {
            $messages[] = 'Mã chỉ dành cho kênh sales';
        }

        $now = current_time('mysql');
        if (!empty($coupon['valid_from']) && (string) $coupon['valid_from'] > $now) {
            $messages[] = 'Mã giảm giá chưa đến thời gian áp dụng';
        }
        if (!empty($coupon['valid_to'])) {
            $validTo = self::effectiveValidTo((string) $coupon['valid_to']);
            if ($validTo < $now) {
                $messages[] = 'Mã giảm giá đã hết hạn';
            }
        }

        $minOrder = (int) ($coupon['min_order'] ?? 0);
        if ($minOrder > 0 && $subtotal < $minOrder) {
            $messages[] = sprintf('Đơn tối thiểu %sđ để áp mã', number_format($minOrder, 0, ',', '.'));
        }

        $usageLimit = $coupon['usage_limit'] ?? null;
        if ($usageLimit !== null && (int) ($coupon['used_count'] ?? 0) >= (int) $usageLimit) {
            $messages[] = 'Mã giảm giá đã hết lượt sử dụng';
        }

        $perUser = $coupon['usage_limit_per_user'] ?? null;
        if ($perUser !== null && (int) $perUser > 0) {
            $normEmail = self::normalizeEmail($userEmail);
            if ($normEmail === '') {
                $messages[] = 'Mã yêu cầu email';
            } else {
                $used = $this->countUsageForEmail((int) $coupon['id'], $normEmail);
                if ($used >= (int) $perUser) {
                    $messages[] = 'Bạn đã sử dụng hết lượt cho mã này';
                }
            }
        }

        return $messages;
    }

    private static function effectiveValidTo(string $validTo): string
    {
        $trimmed = trim($validTo);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
            return $trimmed . ' 23:59:59';
        }
        return $trimmed;
    }
}
