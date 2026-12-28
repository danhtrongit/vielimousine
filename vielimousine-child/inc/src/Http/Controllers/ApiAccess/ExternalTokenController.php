<?php
declare(strict_types=1);

namespace Vie\Http\Controllers\ApiAccess;

use Vie\Container;
use Vie\Http\Controllers\AuthController;
use Vie\Http\LoginAttempt;
use Vie\Http\RateLimiter;
use Vie\Service\Auth\AuthService;
use Vie\Service\Auth\InvalidTokenException;
use Vie\Service\Auth\TokenReuseException;
use Vie\Support\ClientIp;
use Vie\Support\ResponseEnvelope;

/** Cấp token cho ứng dụng/hệ thống bên ngoài: refresh token nằm trong body, không đặt cookie. */
final class ExternalTokenController
{
    public static function issue(\WP_REST_Request $request): \WP_REST_Response
    {
        $tokens = LoginAttempt::run($request);
        return $tokens instanceof \WP_REST_Response ? $tokens : self::respond($tokens);
    }

    public static function refresh(\WP_REST_Request $request): \WP_REST_Response
    {
        $raw = self::readRefreshToken($request);
        if ($raw instanceof \WP_REST_Response) {
            return $raw;
        }
        try {
            return self::respond(Container::get(AuthService::class)->refresh($raw, self::ip(), self::userAgent()));
        } catch (TokenReuseException $e) {
            return self::unauthorized('token_reuse_detected', $e->getMessage());
        } catch (InvalidTokenException $e) {
            return self::unauthorized('invalid_token', $e->getMessage());
        }
    }

    /** Luôn trả revoked=true để không tiết lộ token có tồn tại hay không. */
    public static function revoke(\WP_REST_Request $request): \WP_REST_Response
    {
        $raw = self::readRefreshToken($request);
        if ($raw instanceof \WP_REST_Response) {
            return $raw;
        }
        Container::get(AuthService::class)->revokeRefresh($raw, self::ip(), self::userAgent());
        return ResponseEnvelope::success(['revoked' => true]);
    }

    private static function respond(array $tokens): \WP_REST_Response
    {
        /** @var \DateTimeImmutable $expiresAt */
        $expiresAt = $tokens['refresh_expires_at'];

        return ResponseEnvelope::success([
            'access_token'       => $tokens['access_token'],
            'refresh_token'      => $tokens['refresh_token_raw'],
            'token_type'         => $tokens['token_type'],
            'expires_in'         => $tokens['expires_in'],
            'refresh_expires_in' => max(0, $expiresAt->getTimestamp() - time()),
            'user'               => $tokens['user'],
        ]);
    }

    private static function readRefreshToken(\WP_REST_Request $request): string|\WP_REST_Response
    {
        if ($denied = RateLimiter::check('auth_refresh', AuthController::REFRESH_MAX_ATTEMPTS, AuthController::REFRESH_WINDOW_SECONDS)) {
            return $denied;
        }
        $body = $request->get_json_params();
        $raw  = is_array($body) ? ($body['refresh_token'] ?? null) : null;
        if (!is_string($raw) || $raw === '') {
            return ResponseEnvelope::error([
                ['code' => 'validation_error', 'field' => 'refresh_token', 'message' => 'refresh_token là bắt buộc'],
            ], 422);
        }
        return $raw;
    }

    private static function unauthorized(string $code, string $message): \WP_REST_Response
    {
        return ResponseEnvelope::error([['code' => $code, 'field' => null, 'message' => $message]], 401);
    }

    private static function ip(): ?string
    {
        return ClientIp::clientIp() ?: null;
    }

    private static function userAgent(): ?string
    {
        return $_SERVER['HTTP_USER_AGENT'] ?? null;
    }
}
