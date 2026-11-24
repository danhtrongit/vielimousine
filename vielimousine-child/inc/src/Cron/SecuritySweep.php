<?php
declare(strict_types=1);

namespace Vie\Cron;

final class SecuritySweep
{
    public const OPTION_BLOCKED_IPS = 'vie_blocked_ips';
    private const THRESHOLD         = 10;    // login_failed/window per IP
    private const WINDOW_SECONDS    = 900;   // 15 minutes

    public static function run(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'vie_activity_log';

        $now       = time();
        $window    = (int) apply_filters('vie_security_sweep_window_seconds', self::WINDOW_SECONDS);
        $since     = wp_date('Y-m-d H:i:s', $now - $window);
        $threshold = (int) apply_filters('vie_security_sweep_threshold', self::THRESHOLD);

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT ip, COUNT(*) AS c
                 FROM {$table}
                 WHERE action = %s
                   AND created_at >= %s
                   AND ip IS NOT NULL AND ip <> ''
                 GROUP BY ip
                 HAVING c > %d",
                'login_failed',
                $since,
                $threshold
            ),
            ARRAY_A
        );

        $existing = get_option(self::OPTION_BLOCKED_IPS, []);
        $blocked  = is_array($existing) ? $existing : [];
        $ttl      = defined('DAY_IN_SECONDS') ? (int) DAY_IN_SECONDS : 86400;

        if (is_array($rows)) {
            foreach ($rows as $row) {
                $ip = (string) ($row['ip'] ?? '');
                if ($ip === '') {
                    continue;
                }
                $existingExp = isset($blocked[$ip]) && is_numeric($blocked[$ip]) ? (int) $blocked[$ip] : 0;
                if ($existingExp <= $now) {
                    $blocked[$ip] = $now + $ttl;
                }
            }
        }

        // Purge expired entries
        $blocked = array_filter(
            $blocked,
            static fn($exp) => is_numeric($exp) && (int) $exp > $now
        );

        update_option(self::OPTION_BLOCKED_IPS, $blocked, false);
    }

    public static function isBlocked(string $ip): bool
    {
        if ($ip === '') return false;
        $blocked = get_option(self::OPTION_BLOCKED_IPS, []);
        if (!is_array($blocked) || !isset($blocked[$ip])) return false;
        return (int) $blocked[$ip] > time();
    }
}
