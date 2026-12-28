<?php
declare(strict_types=1);

namespace Vie\Service\Auth\ApiKey;

use Vie\Container;
use Vie\Http\RateLimiter;
use Vie\Service\Auth\AuthMiddleware;
use Vie\Support\ResponseEnvelope;

/**
 * Cửa kiểm soát mọi request vie/v1 có header X-API-Key, chạy trước khi WordPress chọn route.
 *
 * Header đã có mặt thì khóa phải hợp lệ và đủ phạm vi, kể cả với route công khai; không bao giờ
 * quay về cookie hay Bearer token. Route ngoài vie/v1 không đọc header này nên khóa vô tác dụng.
 */
final class ApiKeyGate
{
    private const RATE_LIMIT_MAX    = 120;
    public const RATE_LIMIT_WINDOW  = 60;

    /** @var \WeakMap<\WP_REST_Request,array<string,string>> */
    private \WeakMap $rateHeaders;

    public function __construct(
        private readonly ApiKeyService $keys,
        private readonly AuthMiddleware $auth,
    ) {
        $this->rateHeaders = new \WeakMap();
    }

    public static function register(): void
    {
        // Khởi tạo muộn: chỉ dựng dịch vụ khi thật sự có request REST.
        add_filter('rest_pre_dispatch', static fn($result, $server, $request) => Container::get(self::class)->guard($result, $request), 1, 3);
        add_filter('user_has_cap', static fn($allcaps, $caps, $args, $user) => Container::get(self::class)->restrictCapabilities($allcaps, $user), PHP_INT_MAX, 4);
        add_filter('rest_post_dispatch', static fn($response, $server, $request) => Container::get(self::class)->addRateHeaders($response, $request), 20, 3);
    }

    /** Số lượt gọi tối đa của mỗi khóa trong một cửa sổ. */
    public static function rateLimit(): int
    {
        return max(1, (int) apply_filters('vie_api_key_rate_limit', self::RATE_LIMIT_MAX));
    }

    /** Trả response lỗi để chặn request, hoặc giữ nguyên $result để đi tiếp. */
    public function guard(mixed $result, \WP_REST_Request $request): mixed
    {
        // Preflight không mang danh tính; WordPress tự trả lời.
        if ($request->get_method() === 'OPTIONS'
            || !self::isVieRoute((string) $request->get_route())
            || !AuthMiddleware::hasApiKey($request)
        ) {
            return $result;
        }

        try {
            $principal = $this->keys->authenticate((string) $request->get_header(AuthMiddleware::API_KEY_HEADER));
        } catch (ApiKeyException $e) {
            return self::deny($e->errorCode, $e->getMessage(), 401);
        }

        $rate = RateLimiter::consume(
            'api_key',
            (string) $principal->keyId,
            self::rateLimit(),
            self::RATE_LIMIT_WINDOW,
        );
        if (!$rate['allowed']) {
            return RateLimiter::deniedResponse($rate);
        }
        $this->rateHeaders[$request] = [
            'X-RateLimit-Limit'     => (string) $rate['limit'],
            'X-RateLimit-Remaining' => (string) $rate['remaining'],
        ];

        $scope = ApiScopes::forPath($request->get_method(), (string) $request->get_route());
        if ($scope === null) {
            return self::deny(
                'api_key_route_not_allowed',
                'Đường dẫn này không tồn tại hoặc không dùng được bằng khóa API. Với API công khai, hãy bỏ header X-API-Key.',
                403,
            );
        }
        if (!$principal->hasScope($scope)) {
            return self::deny('insufficient_scope', "Khóa API thiếu phạm vi {$scope}", 403, ['required_scope' => $scope]);
        }

        $this->auth->bindApiKey($request, $principal);
        return $result;
    }

    /**
     * Áp phạm vi của khóa lên cả current_user_can() lẫn user_can($id) trong lúc request đang chạy.
     *
     * @param array<string,bool> $allcaps
     * @return array<string,bool>
     */
    public function restrictCapabilities(array $allcaps, mixed $user): array
    {
        $principal = $this->auth->activeApiKey();
        if ($principal === null || (int) ($user->ID ?? 0) !== $principal->userId) {
            return $allcaps;
        }
        return $principal->restrict($allcaps);
    }

    public function addRateHeaders(mixed $response, \WP_REST_Request $request): mixed
    {
        if ($response instanceof \WP_REST_Response) {
            foreach ($this->rateHeaders[$request] ?? [] as $name => $value) {
                $response->header($name, $value);
            }
        }
        return $response;
    }

    /** WordPress khớp route không phân biệt hoa thường nên ở đây cũng vậy. */
    private static function isVieRoute(string $route): bool
    {
        return stripos(ltrim($route, '/'), VIE_API_NAMESPACE) === 0;
    }

    private static function deny(string $code, string $message, int $status, array $meta = []): \WP_REST_Response
    {
        $error = ['code' => $code, 'field' => null, 'message' => $message];
        if ($meta !== []) {
            $error['meta'] = $meta;
        }
        return ResponseEnvelope::error([$error], $status);
    }
}
