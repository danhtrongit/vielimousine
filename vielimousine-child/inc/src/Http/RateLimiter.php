<?php
declare(strict_types=1);

namespace Vie\Http;

use Vie\Support\ClientIp;
use Vie\Support\ResponseEnvelope;

/**
 * Lightweight transient-backed rate-limiter cho các endpoint public.
 *
 * Cách dùng trong controller:
 *
 *     $denied = RateLimiter::check('quote', 30, 60);
 *     if ($denied !== null) return $denied;
 *
 * Tham số:
 *   - $bucket   : nhãn endpoint, dùng để tách counter (vd 'quote', 'lookup').
 *   - $maxReq   : số request tối đa trong $windowSec.
 *   - $windowSec: cửa sổ thời gian (giây).
 *
 * Counter key dùng `bucket + IP đã resolve qua ClientIp` (tôn trọng trusted
 * proxies). Lưu qua WP transient — Object Cache nếu có, fallback `wp_options`.
 *
 * Lưu ý: rate-limit dựa trên IP có thể bypass bằng proxy pool; đây chỉ là lớp
 * chống abuse cơ bản. Cho protection nặng hơn → Cloudflare WAF.
 */
final class RateLimiter
{
    /**
     * Trả về null nếu trong giới hạn; trả về WP_REST_Response 429 nếu vượt.
     */
    public static function check(string $bucket, int $maxReq, int $windowSec): ?\WP_REST_Response
    {
        $ip = ClientIp::clientIp();
        if ($ip === '') {
            // Không xác định được IP → không rate-limit (đỡ false-positive khi WP-CLI).
            return null;
        }
        $state = self::consume($bucket, $ip, $maxReq, $windowSec);
        return $state['allowed'] ? null : self::deniedResponse($state);
    }

    /**
     * Tính một lượt gọi cho $identity (IP, id khoá API…) và cho biết còn trong giới hạn hay không.
     *
     * @return array{allowed:bool,limit:int,remaining:int,retry_after:int}
     */
    public static function consume(string $bucket, string $identity, int $maxReq, int $windowSec): array
    {
        $key = 'vie_rl_' . md5($bucket . '|' . $identity);
        $now = time();

        $state = get_transient($key);
        if (!is_array($state) || ($state['reset'] ?? 0) <= $now) {
            $state = ['count' => 0, 'reset' => $now + $windowSec];
        }

        $state['count']++;
        $retryAfter = max(1, $state['reset'] - $now);

        // Lưu lại state với TTL còn lại của window.
        set_transient($key, $state, $retryAfter);

        return [
            'allowed'     => $state['count'] <= $maxReq,
            'limit'       => $maxReq,
            'remaining'   => max(0, $maxReq - $state['count']),
            'retry_after' => $retryAfter,
        ];
    }

    /** @param array{limit:int,retry_after:int} $state */
    public static function deniedResponse(array $state): \WP_REST_Response
    {
        $resp = ResponseEnvelope::error([
            ['code' => 'rate_limited', 'field' => null, 'message' => 'Bạn thao tác quá nhanh. Vui lòng thử lại sau ' . $state['retry_after'] . ' giây.'],
        ], 429);
        $resp->header('Retry-After', (string) $state['retry_after']);
        $resp->header('X-RateLimit-Limit', (string) $state['limit']);
        $resp->header('X-RateLimit-Remaining', '0');
        return $resp;
    }
}
