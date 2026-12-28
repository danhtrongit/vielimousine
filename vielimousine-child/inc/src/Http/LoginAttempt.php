<?php
declare(strict_types=1);

namespace Vie\Http;

use Vie\Container;
use Vie\Cron\SecuritySweep;
use Vie\DTO\LoginRequest;
use Vie\Service\Auth\AuthService;
use Vie\Service\Auth\InvalidCredentialsException;
use Vie\Support\ClientIp;
use Vie\Support\ResponseEnvelope;
use Vie\Support\Validator;
use Vie\Validation\Schemas\LoginValidation;

/**
 * Đăng nhập bằng username/password kèm mọi lớp chống dò mật khẩu (khóa IP, giới hạn theo IP,
 * giới hạn theo IP + tài khoản). /auth/login và /auth/token cùng đi qua đây nên chung bộ đếm.
 */
final class LoginAttempt
{
    public const MAX_ATTEMPTS             = 10;
    public const WINDOW_SECONDS           = 60;
    public const USER_FAIL_MAX_ATTEMPTS   = 5;
    public const USER_FAIL_WINDOW_SECONDS = 60;

    /** @return array<string,mixed>|\WP_REST_Response Bộ token của AuthService, hoặc response lỗi. */
    public static function run(\WP_REST_Request $request): array|\WP_REST_Response
    {
        $ip = ClientIp::clientIp();
        if ($ip !== '' && SecuritySweep::isBlocked($ip)) {
            return ResponseEnvelope::error([
                ['code' => 'ip_blocked', 'field' => null, 'message' => 'Truy cập tạm thời bị khóa do quá nhiều lần đăng nhập sai.'],
            ], 429);
        }

        if ($denied = RateLimiter::check('auth_login', self::MAX_ATTEMPTS, self::WINDOW_SECONDS)) {
            return $denied;
        }

        $data = $request->get_json_params() ?? [];
        if (!is_array($data)) {
            $data = [];
        }

        $v = Validator::validate($data, LoginValidation::rules());
        if ($v->fails()) {
            return ResponseEnvelope::error($v->errors(), 422);
        }

        $validated = $v->validated();
        $username  = (string) ($validated['username'] ?? '');
        if ($denied = self::checkLoginFailureLimit($ip, $username, self::USER_FAIL_MAX_ATTEMPTS)) {
            return $denied;
        }

        try {
            $req = LoginRequest::fromArray(
                $validated,
                $ip !== '' ? $ip : null,
                $_SERVER['HTTP_USER_AGENT'] ?? null,
            );
            $tokens = Container::get(AuthService::class)->login($req);
            self::clearLoginFailures($ip, $username);
            $resolvedUsername = (string) ($tokens['user']['username'] ?? '');
            if ($resolvedUsername !== '') {
                self::clearLoginFailures($ip, $resolvedUsername);
            }
            return $tokens;
        } catch (InvalidCredentialsException $e) {
            self::recordLoginFailure($ip, $username, self::USER_FAIL_WINDOW_SECONDS);
            return ResponseEnvelope::error([
                ['code' => 'invalid_credentials', 'field' => null, 'message' => $e->getMessage()],
            ], 401);
        }
    }

    private static function checkLoginFailureLimit(string $ip, string $username, int $maxFail): ?\WP_REST_Response
    {
        $key = self::loginFailureKey($ip, $username);
        if ($key === null) {
            return null;
        }

        $now   = time();
        $state = get_transient($key);
        if (!is_array($state) || ($state['reset'] ?? 0) <= $now) {
            return null;
        }

        if ((int) ($state['count'] ?? 0) >= $maxFail) {
            $retryAfter = max(1, (int) $state['reset'] - $now);
            $resp = ResponseEnvelope::error([
                ['code' => 'rate_limited', 'field' => null, 'message' => 'Bạn thao tác quá nhanh. Vui lòng thử lại sau ' . $retryAfter . ' giây.'],
            ], 429);
            $resp->header('Retry-After', (string) $retryAfter);
            $resp->header('X-RateLimit-Limit', (string) $maxFail);
            $resp->header('X-RateLimit-Remaining', '0');
            return $resp;
        }

        return null;
    }

    private static function recordLoginFailure(string $ip, string $username, int $windowSec): void
    {
        $key = self::loginFailureKey($ip, $username);
        if ($key === null) {
            return;
        }

        $now   = time();
        $state = get_transient($key);
        if (!is_array($state) || ($state['reset'] ?? 0) <= $now) {
            $state = ['count' => 0, 'reset' => $now + $windowSec];
        }

        $state['count'] = (int) ($state['count'] ?? 0) + 1;
        $ttl = max(1, (int) $state['reset'] - $now);
        set_transient($key, $state, $ttl);
    }

    private static function clearLoginFailures(string $ip, string $username): void
    {
        $key = self::loginFailureKey($ip, $username);
        if ($key === null || get_transient($key) === false) {
            return;
        }

        if (function_exists('delete_transient')) {
            delete_transient($key);
            return;
        }

        set_transient($key, ['count' => 0, 'reset' => 0], 1);
    }

    private static function loginFailureKey(string $ip, string $username): ?string
    {
        $normalized = self::normalizeUsername($username);
        if ($ip === '' || $normalized === '') {
            return null;
        }

        return 'vie_rl_' . md5('auth_login_fail|' . $ip . '|' . $normalized);
    }

    private static function normalizeUsername(string $username): string
    {
        $trimmed = trim($username);
        if ($trimmed === '') {
            return '';
        }

        return function_exists('mb_strtolower')
            ? mb_strtolower($trimmed, 'UTF-8')
            : strtolower($trimmed);
    }
}
