<?php
declare(strict_types=1);

namespace Vie\Http;

use Vie\Support\ResponseEnvelope;

/**
 * Lỗi do chính WordPress sinh ra cho vie/v1 (thiếu quyền, sai route, JSON hỏng) có định dạng riêng
 * của WP. Chuyển về ResponseEnvelope để client chỉ phải đọc một định dạng.
 */
final class RestErrorEnvelope
{
    private const MESSAGES = [
        'rest_forbidden:401'    => 'Chưa đăng nhập hoặc phiên đăng nhập không còn hợp lệ',
        'rest_forbidden:403'    => 'Bạn không có quyền thực hiện thao tác này',
        'rest_no_route:404'     => 'Đường dẫn hoặc phương thức không tồn tại',
        'rest_invalid_json:400' => 'Nội dung JSON không hợp lệ',
    ];

    public static function register(): void
    {
        // Sau rest_send_allow_header (10) nhưng trước khi trả lại user (PHP_INT_MAX).
        add_filter('rest_post_dispatch', [self::class, 'wrap'], 15, 3);
    }

    public static function wrap(mixed $response, mixed $server, \WP_REST_Request $request): mixed
    {
        if (!$response instanceof \WP_REST_Response
            || stripos(ltrim((string) $request->get_route(), '/'), VIE_API_NAMESPACE) !== 0
        ) {
            return $response;
        }
        $data   = $response->get_data();
        $status = (int) $response->get_status();
        if ($status < 400 || !is_array($data) || !isset($data['code'], $data['message']) || isset($data['success'])) {
            return $response;
        }

        $code     = (string) $data['code'];
        $envelope = ResponseEnvelope::error([[
            'code'    => $code,
            'field'   => null,
            'message' => self::MESSAGES["{$code}:{$status}"] ?? (string) $data['message'],
        ]], $status);
        $response->set_data($envelope->get_data());
        return $response;
    }
}
