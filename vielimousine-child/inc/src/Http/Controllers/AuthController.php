<?php
declare(strict_types=1);

namespace Vie\Http\Controllers;

use Vie\Container;
use Vie\Cron\SecuritySweep;
use Vie\DTO\LoginRequest;
use Vie\Http\RateLimiter;
use Vie\Service\Auth\AuthService;
use Vie\Service\Auth\InvalidCredentialsException;
use Vie\Service\Auth\InvalidTokenException;
use Vie\Service\Auth\TokenReuseException;
use Vie\Service\Settings\AuthSettings;
use Vie\Support\ClientIp;
use Vie\Support\ResponseEnvelope;
use Vie\Support\Validator;
use Vie\Validation\Schemas\LoginValidation;

final class AuthController
{
    private const LOGIN_MAX_ATTEMPTS             = 10;
    private const LOGIN_WINDOW_SECONDS           = 60;
    private const LOGIN_USER_FAIL_MAX_ATTEMPTS   = 5;
    private const LOGIN_USER_FAIL_WINDOW_SECONDS = 60;
    private const REFRESH_MAX_ATTEMPTS           = 30;
    private const REFRESH_WINDOW_SECONDS         = 60;

    public static function login(\WP_REST_Request $request): \WP_REST_Response
    {
        $ip = ClientIp::clientIp();
        if ($ip !== '' && SecuritySweep::isBlocked($ip)) {
            return ResponseEnvelope::error([
                ['code' => 'ip_blocked', 'field' => null, 'message' => 'Truy cập tạm thời bị khóa do quá nhiều lần đăng nhập sai.'],
            ], 429);
        }

        if ($denied = RateLimiter::check('auth_login', self::LOGIN_MAX_ATTEMPTS, self::LOGIN_WINDOW_SECONDS)) {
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
        if ($denied = self::checkLoginFailureLimit($ip, $username, self::LOGIN_USER_FAIL_MAX_ATTEMPTS)) {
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
            return self::respondWithTokens($tokens, 200);
        } catch (InvalidCredentialsException $e) {
            self::recordLoginFailure($ip, $username, self::LOGIN_USER_FAIL_WINDOW_SECONDS);
            return ResponseEnvelope::error([
                ['code' => 'invalid_credentials', 'field' => null, 'message' => $e->getMessage()],
            ], 401);
        }
    }

    public static function refresh(\WP_REST_Request $request): \WP_REST_Response
    {
        if ($denied = RateLimiter::check('auth_refresh', self::REFRESH_MAX_ATTEMPTS, self::REFRESH_WINDOW_SECONDS)) {
            return $denied;
        }

        $raw = self::readRefreshCookie();
        if ($raw === null) {
            return ResponseEnvelope::error([
                ['code' => 'no_refresh', 'field' => null, 'message' => 'Thiếu refresh token'],
            ], 401);
        }

        try {
            $ip     = ClientIp::clientIp();
            $tokens = Container::get(AuthService::class)->refresh(
                $raw,
                $ip !== '' ? $ip : null,
                $_SERVER['HTTP_USER_AGENT'] ?? null,
            );
            return self::respondWithTokens($tokens, 200);
        } catch (TokenReuseException $e) {
            self::clearRefreshCookie();
            return ResponseEnvelope::error([
                ['code' => 'token_reuse_detected', 'field' => null, 'message' => $e->getMessage()],
            ], 401);
        } catch (InvalidTokenException $e) {
            self::clearRefreshCookie();
            return ResponseEnvelope::error([
                ['code' => 'invalid_token', 'field' => null, 'message' => $e->getMessage()],
            ], 401);
        }
    }

    public static function logout(\WP_REST_Request $request): \WP_REST_Response
    {
        $raw = self::readRefreshCookie();
        if ($raw !== null) {
            try {
                Container::get(AuthService::class)->logout($raw, (int) get_current_user_id());
            } catch (\Throwable $e) {
                // ignore — luôn clear cookie + 200
            }
        }
        self::clearRefreshCookie();
        return ResponseEnvelope::success(['logged_out' => true]);
    }

    public static function me(\WP_REST_Request $request): \WP_REST_Response
    {
        $userId = (int) get_current_user_id();
        if ($userId === 0) {
            return ResponseEnvelope::error([
                ['code' => 'not_authenticated', 'field' => null, 'message' => 'Chưa đăng nhập'],
            ], 401);
        }
        try {
            $data = Container::get(AuthService::class)->me($userId);
            return ResponseEnvelope::success($data);
        } catch (InvalidTokenException $e) {
            return ResponseEnvelope::error([
                ['code' => 'user_not_found', 'field' => null, 'message' => $e->getMessage()],
            ], 401);
        }
    }

    private static function respondWithTokens(array $tokens, int $status): \WP_REST_Response
    {
        $settings = Container::get(AuthSettings::class);
        /** @var \DateTimeImmutable $expiresAt */
        $expiresAt = $tokens['refresh_expires_at'];

        // Set HttpOnly refresh cookie. PHP setcookie() phải gọi trước header — nhưng WP REST cho phép vì response chưa flush.
        if (!headers_sent()) {
            setcookie(
                $settings->refreshCookieName(),
                (string) $tokens['refresh_token_raw'],
                [
                    'expires'  => $expiresAt->getTimestamp(),
                    'path'     => $settings->refreshCookiePath(),
                    'domain'   => '',
                    'secure'   => ClientIp::isSecure(),
                    'httponly' => true,
                    'samesite' => 'Strict',
                ]
            );
        }

        return ResponseEnvelope::success([
            'access_token' => $tokens['access_token'],
            'expires_in'   => $tokens['expires_in'],
            'token_type'   => $tokens['token_type'],
            'user'         => $tokens['user'],
        ], [], $status);
    }

    private static function readRefreshCookie(): ?string
    {
        $settings = Container::get(AuthSettings::class);
        $name     = $settings->refreshCookieName();
        $value    = $_COOKIE[$name] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        return (string) $value;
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

    private static function clearRefreshCookie(): void
    {
        if (headers_sent()) {
            return;
        }
        $settings = Container::get(AuthSettings::class);
        setcookie(
            $settings->refreshCookieName(),
            '',
            [
                'expires'  => time() - 3600,
                'path'     => $settings->refreshCookiePath(),
                'domain'   => '',
                'secure'   => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]
        );
    }
}
