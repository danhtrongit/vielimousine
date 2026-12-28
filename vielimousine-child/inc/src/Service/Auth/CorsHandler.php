<?php
declare(strict_types=1);

namespace Vie\Service\Auth;

use Vie\Container;
use Vie\Service\Settings\AuthSettings;

final class CorsHandler
{
    public static function register(): void
    {
        $self = Container::get(self::class);
        add_filter('rest_pre_serve_request', [$self, 'sendHeaders'], 10, 4);
        // WordPress tự gửi CORS cho REST khi cấu hình CORS riêng đang tắt.
        add_filter('rest_allowed_cors_headers', [self::class, 'allowHeaders']);
        add_filter('rest_exposed_cors_headers', [self::class, 'exposeHeaders']);
    }

    public function __construct(private readonly AuthSettings $settings)
    {
    }

    /** @param string[] $headers */
    public static function allowHeaders(array $headers): array
    {
        return array_values(array_unique([...$headers, 'X-API-Key', 'X-Idempotency-Key']));
    }

    /** @param string[] $headers */
    public static function exposeHeaders(array $headers): array
    {
        return array_values(array_unique([...$headers, 'Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining']));
    }

    public function sendHeaders($served, $result, $request, $server): bool
    {
        if (!$this->settings->corsEnabled()) {
            return (bool) $served;
        }

        $origin  = $_SERVER['HTTP_ORIGIN'] ?? '';
        $allowed = $this->settings->corsAllowedOrigins();

        if ($origin !== '' && in_array($origin, $allowed, true)) {
            header("Access-Control-Allow-Origin: {$origin}");
            header('Access-Control-Allow-Credentials: true');
            header('Access-Control-Allow-Headers: Authorization, Content-Type, X-WP-Nonce, X-Idempotency-Key, X-Sepay-Signature, X-API-Key');
            header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
            header('Vary: Origin');
        }

        return (bool) $served;
    }
}
