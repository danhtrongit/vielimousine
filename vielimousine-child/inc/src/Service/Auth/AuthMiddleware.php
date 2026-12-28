<?php
declare(strict_types=1);

namespace Vie\Service\Auth;

use Vie\Container;
use Vie\Service\Auth\ApiKey\ApiKeyPrincipal;

/**
 * Xác định danh tính của một request REST.
 *
 * Thông tin xác thực đã gửi lên thì phải hợp lệ: khóa API hoặc Bearer token sai sẽ thành khách
 * (user 0), không rơi về cookie. Danh tính chỉ sống trong phạm vi request: {@see self::release()}
 * trả lại user trước đó để request khác trong cùng tiến trình không thừa hưởng.
 */
final class AuthMiddleware
{
    public const API_KEY_HEADER = 'X-API-Key';

    private ?ApiKeyPrincipal $activeApiKey = null;

    /** @var \WeakMap<\WP_REST_Request,ApiKeyPrincipal> Khóa đã được ApiKeyGate chấp nhận. */
    private \WeakMap $apiKeys;

    /** @var \WeakMap<\WP_REST_Request,array{int,?ApiKeyPrincipal}> Danh tính trước khi request bắt đầu. */
    private \WeakMap $previous;

    public function __construct(private readonly JwtService $jwt)
    {
        $this->apiKeys  = new \WeakMap();
        $this->previous = new \WeakMap();
    }

    public static function register(): void
    {
        $release = static function (mixed $response, mixed $handlerOrServer, \WP_REST_Request $request): mixed {
            Container::get(self::class)->release($request);
            return $response;
        };
        add_filter('rest_request_after_callbacks', $release, PHP_INT_MAX, 3);
        // WordPress gọi lại permission_callback khi tạo header Allow (rest_post_dispatch, priority 10).
        add_filter('rest_post_dispatch', $release, PHP_INT_MAX, 3);
    }

    public static function hasApiKey(\WP_REST_Request $request): bool
    {
        return $request->get_header(self::API_KEY_HEADER) !== null;
    }

    public function bindApiKey(\WP_REST_Request $request, ApiKeyPrincipal $principal): void
    {
        $this->apiKeys[$request] = $principal;
    }

    public function activeApiKey(): ?ApiKeyPrincipal
    {
        return $this->activeApiKey;
    }

    /**
     * Áp danh tính từ X-API-Key hoặc Authorization: Bearer cho request.
     * Trả false nếu không có thông tin xác thực (giữ nguyên user hiện tại) hoặc thông tin đó sai (user 0).
     */
    public function authenticate(\WP_REST_Request $request): bool
    {
        if (self::hasApiKey($request)) {
            $principal = $this->apiKeys[$request] ?? null;
            $this->assume($request, $principal?->userId ?? 0, $principal);
            return $principal !== null;
        }

        $token = self::bearerToken($request);
        if ($token === null) {
            return false;
        }

        try {
            $userId = (int) ($this->jwt->decode($token)['sub'] ?? 0);
        } catch (InvalidTokenException) {
            $userId = 0;
        }
        $this->assume($request, $userId);
        return $userId !== 0;
    }

    public static function requireCap(string $cap): callable
    {
        return self::requireAnyCap($cap);
    }

    public static function requireAnyCap(string ...$caps): callable
    {
        return static function (\WP_REST_Request $request) use ($caps): bool {
            // Không gửi gì thì dùng phiên cookie của WordPress; đã gửi thì phải hợp lệ.
            $presented = self::hasApiKey($request) || self::bearerToken($request) !== null;
            if (!Container::get(self::class)->authenticate($request) && $presented) {
                return false;
            }
            foreach ($caps as $cap) {
                if (current_user_can($cap)) {
                    return true;
                }
            }
            return false;
        };
    }

    public static function requireLogin(): callable
    {
        return static function (\WP_REST_Request $request): bool {
            $self = Container::get(self::class);
            return $self->authenticate($request) && is_user_logged_in();
        };
    }

    /** Chỉ nhận Bearer token: khóa API và cookie đều không quản lý được khóa API. */
    public static function requireTokenCap(string $cap): callable
    {
        return static function (\WP_REST_Request $request) use ($cap): bool {
            return Container::get(self::class)->authenticate($request)
                && !self::hasApiKey($request)
                && current_user_can($cap);
        };
    }

    /** Trả lại danh tính có trước khi request này được xác thực. */
    public function release(\WP_REST_Request $request): void
    {
        if (!isset($this->previous[$request])) {
            return;
        }
        [$userId, $this->activeApiKey] = $this->previous[$request];
        unset($this->previous[$request]);
        wp_set_current_user($userId);
    }

    private function assume(\WP_REST_Request $request, int $userId, ?ApiKeyPrincipal $principal = null): void
    {
        if (!isset($this->previous[$request])) {
            $this->previous[$request] = [(int) get_current_user_id(), $this->activeApiKey];
        }
        $this->activeApiKey = $principal;
        wp_set_current_user($userId);
    }

    private static function bearerToken(\WP_REST_Request $request): ?string
    {
        $auth = (string) $request->get_header('Authorization');
        if ($auth === '') {
            // Một số máy chủ không chuyển Authorization vào request.
            $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        }
        return stripos($auth, 'Bearer ') === 0 ? substr($auth, 7) : null;
    }
}
