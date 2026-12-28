<?php
declare(strict_types=1);

namespace Vie\Docs;

use Vie\Http\Controllers\AuthController;
use Vie\Http\Controllers\PublicOrderController;
use Vie\Http\LoginAttempt;
use Vie\Service\Auth\ApiKey\ApiKeyGate;

/**
 * Giới hạn tần suất dùng trong tài liệu. Khóa mảng là bucket của RateLimiter::check();
 * unit test đối chiếu từng số với lời gọi thật trong controller.
 */
final class RateLimits
{
    public const BUCKETS = [
        'auth_login'                         => ['Đăng nhập và cấp token, mỗi IP', LoginAttempt::MAX_ATTEMPTS, LoginAttempt::WINDOW_SECONDS],
        'auth_refresh'                       => ['Làm mới và thu hồi token, mỗi IP', AuthController::REFRESH_MAX_ATTEMPTS, AuthController::REFRESH_WINDOW_SECONDS],
        'quote'                              => ['Tính giá công khai, mỗi IP', 30, 60],
        'coupon_validate'                    => ['Kiểm tra mã giảm giá, mỗi IP', 20, 60],
        'order_lookup_15s'                   => ['Tra cứu đơn hàng, mỗi IP', 10, 15],
        'public_order_create'                => ['Đặt phòng công khai, mỗi IP', PublicOrderController::RATE_LIMIT_MAX, PublicOrderController::RATE_LIMIT_WINDOW],
        'order_recheckout'                   => ['Lấy lại thông tin chuyển khoản của đơn, mỗi IP', 10, 300],
        'quote_inquiry'                      => ['Gửi yêu cầu báo giá, mỗi IP', 10, 300],
        'public_room_prices'                 => ['Xem giá phòng công khai, mỗi IP', 60, 60],
        'public_booking_quote_view_15s'      => ['Xem báo giá công khai, mỗi IP', 30, 15],
        'public_booking_quote_checkout_15s'  => ['Thanh toán báo giá, mỗi IP', 10, 15],
    ];

    /** @return array{label:string,limit:int,window_seconds:int} */
    public static function get(string $bucket): array
    {
        [$label, $limit, $window] = self::BUCKETS[$bucket];
        return ['label' => $label, 'limit' => $limit, 'window_seconds' => $window];
    }

    /** @return array<int,array{label:string,limit:int,window_seconds:int}> */
    public static function all(): array
    {
        return [
            ['label' => 'Mỗi khóa API', 'limit' => ApiKeyGate::rateLimit(), 'window_seconds' => ApiKeyGate::RATE_LIMIT_WINDOW],
            ...array_map([self::class, 'get'], array_keys(self::BUCKETS)),
            ['label' => 'Đăng nhập sai, mỗi IP và tài khoản', 'limit' => LoginAttempt::USER_FAIL_MAX_ATTEMPTS, 'window_seconds' => LoginAttempt::USER_FAIL_WINDOW_SECONDS],
        ];
    }
}
