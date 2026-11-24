<?php
declare(strict_types=1);

/**
 * Unit tests for AUTH-11 (synchronous rate limiting on /auth/login and /auth/refresh)
 * and PAY-8 (SecuritySweep local-time alignment with ActivityLogRepository + non-extending bans).
 */

namespace {
    if (!defined('VIE_API_NAMESPACE')) {
        define('VIE_API_NAMESPACE', 'vie/v1');
    }
    if (!defined('ARRAY_A')) {
        define('ARRAY_A', 'ARRAY_A');
    }
    if (!defined('DAY_IN_SECONDS')) {
        define('DAY_IN_SECONDS', 86400);
    }

    final class AuthRateSweepClock
    {
        // 2026-11-24T14:00:00+07:00 (07:00:00 UTC)
        private static int $now = 1_795_503_600;

        public static function set(int $ts): void
        {
            self::$now = $ts;
        }

        public static function now(): int
        {
            return self::$now;
        }
    }

    final class WP_REST_Response
    {
        private array $headers = [];

        public function __construct(private array $data = [], private int $status = 200)
        {
        }

        public function header(string $key, string $value): void
        {
            $this->headers[$key] = $value;
        }

        public function get_data(): array
        {
            return $this->data;
        }

        public function get_status(): int
        {
            return $this->status;
        }

        public function get_headers(): array
        {
            return $this->headers;
        }
    }

    final class WP_REST_Request
    {
        private ?array $json = null;

        public function __construct(string $method = 'POST', string $route = '')
        {
        }

        public function set_json_params(?array $json): void
        {
            $this->json = $json;
        }

        public function get_json_params(): ?array
        {
            return $this->json;
        }
    }

    $GLOBALS['ars_transients'] = [];
    $GLOBALS['ars_options']    = [
        'vie_trusted_proxies' => '10.0.0.1',
    ];

    function get_option(string $name, mixed $default = false): mixed
    {
        return array_key_exists($name, $GLOBALS['ars_options'])
            ? $GLOBALS['ars_options'][$name]
            : $default;
    }

    function update_option(string $name, mixed $value, bool $autoload = true): bool
    {
        $GLOBALS['ars_options'][$name] = $value;
        return true;
    }

    function apply_filters(string $tag, mixed $value): mixed
    {
        return $value;
    }

    function wp_generate_uuid4(): string
    {
        return 'req-uuid';
    }

    /**
     * Site timezone Asia/Ho_Chi_Minh (+07:00), matching production WordPress wp_date() & current_time('mysql').
     */
    function wp_date(string $format, ?int $timestamp = null): string
    {
        $dt = (new \DateTimeImmutable('@' . ($timestamp ?? AuthRateSweepClock::now())))
            ->setTimezone(new \DateTimeZone('Asia/Ho_Chi_Minh'));
        return $dt->format($format);
    }

    function current_time(string $type, bool $gmt = false): string
    {
        if ($gmt) {
            return gmdate('Y-m-d H:i:s', AuthRateSweepClock::now());
        }
        return wp_date('Y-m-d H:i:s', AuthRateSweepClock::now());
    }

    function is_ssl(): bool
    {
        return false;
    }

    function get_transient(string $key): mixed
    {
        $store = &$GLOBALS['ars_transients'];
        if (!isset($store[$key])) {
            return false;
        }
        if ($store[$key]['expires'] > 0 && $store[$key]['expires'] <= AuthRateSweepClock::now()) {
            unset($store[$key]);
            return false;
        }
        return $store[$key]['value'];
    }

    function set_transient(string $key, mixed $value, int $expiration = 0): bool
    {
        $GLOBALS['ars_transients'][$key] = [
            'value'   => $value,
            'expires' => $expiration > 0 ? AuthRateSweepClock::now() + $expiration : 0,
        ];
        return true;
    }

    function delete_transient(string $key): bool
    {
        unset($GLOBALS['ars_transients'][$key]);
        return true;
    }

    final class AuthSweepWpdbStub
    {
        public string $prefix     = 'wp_';
        public string $last_error = '';
        /** @var array<int,array{action:string,created_at:string,ip:string}> */
        public array $activityRows = [];

        public function prepare(string $sql, mixed ...$args): array
        {
            return ['sql' => $sql, 'args' => $args];
        }

        public function get_results(mixed $prepared, string $output = 'OBJECT'): array
        {
            [$action, $since, $threshold] = $prepared['args'];
            $counts = [];
            foreach ($this->activityRows as $r) {
                if (
                    $r['action'] === $action
                    && $r['created_at'] >= $since
                    && $r['ip'] !== ''
                ) {
                    $counts[$r['ip']] = ($counts[$r['ip']] ?? 0) + 1;
                }
            }
            $out = [];
            foreach ($counts as $ip => $c) {
                if ($c > (int) $threshold) {
                    $out[] = ['ip' => $ip, 'c' => $c];
                }
            }
            return $out;
        }
    }

    final class FakeAuthServiceForRateTest
    {
        /** @var array<string,string> username => expected password */
        public array $validAccounts = [
            'admin'       => 'CorrectAdminPass!',
            'targetadmin' => 'TargetSecret!',
        ];

        public function login(\Vie\DTO\LoginRequest $req): array
        {
            $norm = strtolower(trim($req->username));
            if (isset($this->validAccounts[$norm]) && $this->validAccounts[$norm] === $req->password) {
                return [
                    'access_token'       => 'jwt-access-stub',
                    'expires_in'         => 900,
                    'token_type'         => 'Bearer',
                    'refresh_token_raw'  => 'refresh-raw-stub',
                    'refresh_expires_at' => new \DateTimeImmutable('@' . (\AuthRateSweepClock::now() + 2592000)),
                    'user'               => ['id' => 1, 'username' => $norm],
                ];
            }
            throw new \Vie\Service\Auth\InvalidCredentialsException();
        }

        public function refresh(string $raw, ?string $ip, ?string $ua): array
        {
            throw new \Vie\Service\Auth\InvalidTokenException('not_found');
        }
    }
}

namespace Vie\Http {
    function time(): int
    {
        return \AuthRateSweepClock::now();
    }
}

namespace Vie\Http\Controllers {
    function time(): int
    {
        return \AuthRateSweepClock::now();
    }

    function headers_sent(): bool
    {
        return true;
    }
}

namespace Vie\Cron {
    function time(): int
    {
        return \AuthRateSweepClock::now();
    }
}

namespace {
    require __DIR__ . '/../../bootstrap.php';

    use Vie\Container;
    use Vie\Cron\SecuritySweep;
    use Vie\Http\Controllers\AuthController;
    use Vie\Service\Auth\AuthService;
    use Vie\Service\Settings\AuthSettings;

    $GLOBALS['wpdb'] = new AuthSweepWpdbStub();

    $ref = new \ReflectionProperty(Container::class, 'instances');
    $ref->setValue(null, [
        AuthSettings::class => new AuthSettings(),
        AuthService::class  => new FakeAuthServiceForRateTest(),
    ]);

    $pass = 0;
    $fail = 0;
    $assert = static function (string $name, bool $cond, string $detail = '') use (&$pass, &$fail): void {
        if ($cond) {
            echo "  ✓ {$name}\n";
            $pass++;
            return;
        }
        echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
        $fail++;
    };

    $loginReq = static function (string $username, string $password = 'wrong'): WP_REST_Request {
        $r = new WP_REST_Request('POST', '/auth/login');
        $r->set_json_params(['username' => $username, 'password' => $password]);
        return $r;
    };

    // --- 1. AUTH-11: /auth/login per-IP rate limiting (reusing ClientIp via trusted proxy) ---
    $GLOBALS['ars_transients'] = [];
    $GLOBALS['ars_options'][SecuritySweep::OPTION_BLOCKED_IPS] = [];
    AuthRateSweepClock::set(1_795_503_600);
    $_SERVER['REMOTE_ADDR']          = '10.0.0.1'; // trusted proxy
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.50';

    $statuses = [];
    for ($i = 0; $i < 10; $i++) {
        $statuses[] = AuthController::login($loginReq('user_' . $i))->get_status();
    }
    $eleventh = AuthController::login($loginReq('user_10'));

    $assert('first 10 logins from same client IP reach auth check (401)', $statuses === array_fill(0, 10, 401));
    $assert('11th login in 60s from same client IP returns 429', $eleventh->get_status() === 429);
    $assert('429 includes Retry-After=60 header', ($eleventh->get_headers()['Retry-After'] ?? '') === '60');
    $assert('429 includes X-RateLimit-Limit=10', ($eleventh->get_headers()['X-RateLimit-Limit'] ?? '') === '10');

    // Different client IP via X-Forwarded-For is NOT blocked by 203.0.113.50's IP bucket.
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.51';
    $otherIpResp = AuthController::login($loginReq('other_staff'));
    $assert('different client IP behind trusted proxy gets separate IP bucket', $otherIpResp->get_status() === 401);

    // Rejected attempt at +20s does not extend window; resets at +60s.
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.50';
    AuthRateSweepClock::set(1_795_503_620);
    $stillLimited = AuthController::login($loginReq('user_x'));
    $assert('rejected login at +20s has Retry-After=40', $stillLimited->get_status() === 429 && ($stillLimited->get_headers()['Retry-After'] ?? '') === '40');

    AuthRateSweepClock::set(1_795_503_660);
    $afterWindow = AuthController::login($loginReq('user_x'));
    $assert('IP login bucket resets at +60s', $afterWindow->get_status() === 401);

    // --- 2. Login failure rate limiting keyed on (trusted client IP + normalized username) ---
    $GLOBALS['ars_transients'] = [];
    AuthRateSweepClock::set(1_795_504_000);
    $_SERVER['REMOTE_ADDR']          = '10.0.0.1';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.10';

    $failStatuses = [];
    for ($i = 1; $i <= 5; $i++) {
        $failStatuses[] = AuthController::login($loginReq('TargetAdmin', 'wrong'))->get_status();
    }
    // 6th attempt from SAME IP for same username (case/whitespace normalized) hits 5-failure cap (< 10 per-IP cap)
    $userLimited = AuthController::login($loginReq('  targetadmin  ', 'TargetSecret!'));
    $userLimitedMsg = (string) ($userLimited->get_data()['errors'][0]['message'] ?? '');
    // Same IP can still attempt another staff username because IP count is only 7 <= 10
    $sameIpOtherUser = AuthController::login($loginReq('second_account', 'wrong'));

    $assert('first 5 failed logins for (IP, username) return 401', $failStatuses === array_fill(0, 5, 401));
    $assert(
        '6th login for same (IP, normalized username) returns 429 with Retry-After and Vietnamese message',
        $userLimited->get_status() === 429
        && ($userLimited->get_headers()['Retry-After'] ?? '') === '60'
        && ($userLimited->get_headers()['X-RateLimit-Limit'] ?? '') === '5'
        && str_contains($userLimitedMsg, 'Bạn thao tác quá nhanh')
    );
    $assert('same IP can still attempt login for a different username below per-IP cap', $sameIpOtherUser->get_status() === 401);

    // Anti-DoS: attackers from multiple IPs spamming bad logins for "admin" MUST NOT lock out real admin IP!
    for ($i = 1; $i <= 5; $i++) {
        $_SERVER['HTTP_X_FORWARDED_FOR'] = "198.51.100.10{$i}";
        for ($f = 0; $f < 5; $f++) {
            AuthController::login($loginReq('admin', 'bad-pass'));
        }
        // Each attacker IP is now locked out on its own (IP, admin) key:
        if (AuthController::login($loginReq('admin', 'bad-pass'))->get_status() !== 429) {
            $assert("attacker IP #{$i} locked out on admin", false);
        }
    }
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.88';
    $realAdminResp = AuthController::login($loginReq('admin', 'CorrectAdminPass!'));
    $assert(
        'real admin on clean IP logs in with 200 despite attacker IPs flooding "admin"',
        $realAdminResp->get_status() === 200
    );

    // Successful logins do NOT count toward failure cap, and reset prior failure counter:
    $GLOBALS['ars_transients'] = [];
    AuthRateSweepClock::set(1_795_504_200);
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.89';
    $successStatuses = [];
    for ($i = 0; $i < 8; $i++) {
        $successStatuses[] = AuthController::login($loginReq('admin', 'CorrectAdminPass!'))->get_status();
    }
    $assert('8 consecutive successful logins do not trip the 5-failure counter', $successStatuses === array_fill(0, 8, 200));

    // Reset on success: 4 wrong attempts + 1 successful login clears failure counter so next 4 wrong attempts still return 401
    $GLOBALS['ars_transients'] = [];
    AuthRateSweepClock::set(1_795_504_400);
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.90';
    for ($i = 0; $i < 4; $i++) {
        AuthController::login($loginReq('admin', 'wrong'));
    }
    $fifthSuccess = AuthController::login($loginReq('  ADMIN ', 'CorrectAdminPass!'));
    $assert('5th attempt with valid password succeeds (200) and resets failure counter', $fifthSuccess->get_status() === 200);

    $postResetStatuses = [];
    for ($i = 0; $i < 4; $i++) {
        $postResetStatuses[] = AuthController::login($loginReq('admin', 'wrong'))->get_status();
    }
    $assert(
        'after reset on success, 4 subsequent failures return 401 instead of 429 (counter was cleared)',
        $postResetStatuses === array_fill(0, 4, 401)
    );

    // --- 3. AUTH-11: /auth/refresh per-IP rate limiting (30 / 60s) ---
    $GLOBALS['ars_transients'] = [];
    AuthRateSweepClock::set(1_795_505_000);
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.77';
    $_COOKIE['vie_refresh']          = 'dummy-refresh-token';

    $refreshStatuses = [];
    for ($i = 0; $i < 30; $i++) {
        $refreshStatuses[] = AuthController::refresh(new WP_REST_Request('POST', '/auth/refresh'))->get_status();
    }
    $refreshDenied = AuthController::refresh(new WP_REST_Request('POST', '/auth/refresh'));

    $assert('first 30 refresh calls in 60s allowed through limiter', $refreshStatuses === array_fill(0, 30, 401));
    $assert(
        '31st refresh call in 60s returns 429 with Retry-After',
        $refreshDenied->get_status() === 429
        && ($refreshDenied->get_headers()['Retry-After'] ?? '') === '60'
        && ($refreshDenied->get_headers()['X-RateLimit-Limit'] ?? '') === '30'
    );

    // --- 4. PAY-8: SecuritySweep compares local time (wp_date) with local activity_log.created_at ---
    $baseTs = 1_795_503_600; // 2026-11-24 14:00:00 +07:00
    AuthRateSweepClock::set($baseTs);
    $GLOBALS['ars_options'][SecuritySweep::OPTION_BLOCKED_IPS] = [];
    $GLOBALS['wpdb']->activityRows = [];

    // Seed 15 failed logins 1 hour ago in site-local time (13:00:00 +07:00).
    // Under the old UTC gmdate() bug, $since was 06:45:00 so 13:00:00 >= 06:45:00 falsely matched!
    $oneHourAgoLocal = wp_date('Y-m-d H:i:s', $baseTs - 3600);
    for ($i = 0; $i < 15; $i++) {
        $GLOBALS['wpdb']->activityRows[] = [
            'action'     => 'login_failed',
            'created_at' => $oneHourAgoLocal,
            'ip'         => '203.0.113.200',
        ];
    }

    // Seed 11 failed logins 5 minutes ago in site-local time (13:55:00 +07:00).
    $fiveMinAgoLocal = wp_date('Y-m-d H:i:s', $baseTs - 300);
    for ($i = 0; $i < 11; $i++) {
        $GLOBALS['wpdb']->activityRows[] = [
            'action'     => 'login_failed',
            'created_at' => $fiveMinAgoLocal,
            'ip'         => '203.0.113.201',
        ];
    }

    SecuritySweep::run();

    $assert('1h-old local login_failed rows (>10) do NOT trigger false block', !SecuritySweep::isBlocked('203.0.113.200'));
    $assert('5m-old local login_failed rows (>10) DO trigger block', SecuritySweep::isBlocked('203.0.113.201'));

    $initialExpiry = (int) ($GLOBALS['ars_options'][SecuritySweep::OPTION_BLOCKED_IPS]['203.0.113.201'] ?? 0);
    $assert('initial block expiry is now + 86400', $initialExpiry === $baseTs + 86400);

    // Advance 5 minutes (rows are now 10m old, still inside 15m window) and re-run sweep:
    // existing unexpired block must NOT be extended.
    AuthRateSweepClock::set($baseTs + 300);
    SecuritySweep::run();
    $secondExpiry = (int) ($GLOBALS['ars_options'][SecuritySweep::OPTION_BLOCKED_IPS]['203.0.113.201'] ?? 0);
    $assert('re-running SecuritySweep does not extend an active unexpired block', $secondExpiry === $initialExpiry);

    echo "\n--- Auth rate limit & SecuritySweep: {$pass} passed, {$fail} failed ---\n";
    exit($fail === 0 ? 0 : 1);
}
