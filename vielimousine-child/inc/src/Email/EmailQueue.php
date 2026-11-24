<?php
declare(strict_types=1);

namespace Vie\Email;

/**
 * Shared WP-cron queue helper for transactional emails:
 * - Immediate cron nudge via spawn_cron() for isolated webhook requests.
 * - Bounded retry scheduling when MailService::send returns false or throws.
 * - Independent per-audience tracking ($extra['sent']) to prevent duplicate sends on retry.
 */
final class EmailQueue
{
    public const MAX_RETRY   = 3;
    public const RETRY_DELAY = 300;

    /**
     * @param array<int,mixed> $args
     */
    public static function enqueue(string $hook, array $args): void
    {
        if (function_exists('wp_schedule_single_event')) {
            wp_schedule_single_event(time(), $hook, $args);
        }
        self::nudgeCron();
    }

    /**
     * @param array<int,mixed> $args
     */
    public static function retry(
        string $hook,
        array $args,
        int $attempt,
        int $maxRetry = self::MAX_RETRY,
        int $delay = self::RETRY_DELAY,
    ): bool {
        if ($attempt >= $maxRetry) {
            return false;
        }
        if (function_exists('wp_schedule_single_event')) {
            wp_schedule_single_event(time() + $delay, $hook, $args);
        }
        return true;
    }

    public static function nudgeCron(): void
    {
        if (!function_exists('spawn_cron')) {
            return;
        }
        if (function_exists('wp_doing_cron') && wp_doing_cron()) {
            return;
        }
        spawn_cron();
    }

    /**
     * Run each audience sender unless already recorded in $extra['sent'].
     * Sender return contract:
     *   - null  => skipped (template disabled or no recipient), not a failure
     *   - true  => delivered, recorded in $extra['sent']
     *   - false => delivery failed, eligible for retry
     *
     * @param array<string, callable(): ?bool> $audiences
     * @param array<string, mixed>             $extra
     * @return array{ok: bool, extra: array<string, mixed>}
     */
    public static function runAudiences(array $audiences, array $extra): array
    {
        $sent = [];
        if (isset($extra['sent']) && is_array($extra['sent'])) {
            foreach ($extra['sent'] as $item) {
                if (is_string($item) && $item !== '' && !in_array($item, $sent, true)) {
                    $sent[] = $item;
                }
            }
        }

        $allOk = true;
        foreach ($audiences as $audience => $sender) {
            if (in_array($audience, $sent, true)) {
                continue;
            }
            try {
                $result = $sender();
            } catch (\Throwable) {
                $result = false;
            }
            if ($result === null) {
                continue;
            }
            if ($result === true) {
                $sent[] = $audience;
            } else {
                $allOk = false;
            }
        }

        $extra['sent'] = $sent;
        return ['ok' => $allOk, 'extra' => $extra];
    }

    /**
     * Format a MySQL or ISO timestamp in Asia/Ho_Chi_Minh timezone.
     */
    public static function formatHcmTime(?string $raw = null): string
    {
        $tz = new \DateTimeZone('Asia/Ho_Chi_Minh');
        if (is_string($raw) && trim($raw) !== '') {
            $trimmed = trim($raw);
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $trimmed, $tz);
            if ($dt !== false) {
                return $dt->setTimezone($tz)->format('d/m/Y H:i:s');
            }
            try {
                return (new \DateTimeImmutable($trimmed, $tz))->setTimezone($tz)->format('d/m/Y H:i:s');
            } catch (\Throwable) {
                return $trimmed;
            }
        }
        return (new \DateTimeImmutable('now', $tz))->format('d/m/Y H:i:s');
    }
}
