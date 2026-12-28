<?php
declare(strict_types=1);

namespace Vie\Service\Auth;

use Vie\Container;
use Vie\Repository\ActivityLogRepository;
use Vie\Repository\TokenRepository;
use Vie\Service\HookRegistry;
use Vie\Service\Settings\AuthSettings;

final class TokenService
{
    private static bool $hooksRegistered = false;

    public function __construct(
        private readonly TokenRepository $tokenRepo,
        private readonly AuthSettings $settings,
        private readonly ActivityLogRepository $activityRepo,
    ) {
        self::registerHooks();
    }

    /**
     * Register WordPress user-lifecycle hooks that invalidate active refresh tokens
     * on password reset, profile password update, role change, and user deletion.
     */
    public static function registerHooks(bool $force = false): void
    {
        if (!function_exists('add_action')) {
            return;
        }
        if (
            !$force
            && self::$hooksRegistered
            && (!function_exists('has_action') || has_action('password_reset', [self::class, 'onPasswordReset']) !== false)
        ) {
            return;
        }

        add_action('password_reset', [self::class, 'onPasswordReset'], 10, 1);
        add_action('after_password_reset', [self::class, 'onPasswordReset'], 10, 1);
        add_action('wp_set_password', [self::class, 'onWpSetPassword'], 10, 2);
        add_action('profile_update', [self::class, 'onProfileUpdate'], 10, 3);
        add_action('set_user_role', [self::class, 'onSetUserRole'], 10, 3);
        add_action('delete_user', [self::class, 'onDeleteUser'], 10, 1);

        self::$hooksRegistered = true;
    }

    public static function onPasswordReset(mixed $user): void
    {
        $userId = self::extractUserId($user);
        if ($userId > 0) {
            Container::get(self::class)->revokeAllForUser($userId, 'password_reset');
        }
    }

    public static function onWpSetPassword(string $password, int $userId): void
    {
        if ($userId > 0) {
            Container::get(self::class)->revokeAllForUser($userId, 'password_changed');
        }
    }

    public static function onProfileUpdate(int $userId, mixed $oldUserData = null, mixed $userdata = null): void
    {
        if ($userId <= 0) {
            return;
        }

        $oldPass = is_object($oldUserData) && isset($oldUserData->user_pass)
            ? (string) $oldUserData->user_pass
            : null;

        $passwordChanged = false;
        if ($oldPass !== null) {
            $current = function_exists('get_userdata') ? get_userdata($userId) : false;
            if (is_object($current) && isset($current->user_pass) && (string) $current->user_pass !== $oldPass) {
                $passwordChanged = true;
            } elseif (
                is_array($userdata)
                && array_key_exists('user_pass', $userdata)
                && (string) $userdata['user_pass'] !== ''
                && (string) $userdata['user_pass'] !== $oldPass
            ) {
                $passwordChanged = true;
            }
        } elseif (is_array($userdata) && !empty($userdata['user_pass'])) {
            $passwordChanged = true;
        }

        if ($passwordChanged) {
            Container::get(self::class)->revokeAllForUser($userId, 'password_changed');
        }
    }

    public static function onSetUserRole(int $userId, string $role = '', mixed $oldRoles = null): void
    {
        if ($userId > 0) {
            Container::get(self::class)->revokeAllForUser($userId, 'role_changed');
        }
    }

    public static function onDeleteUser(int $userId): void
    {
        if ($userId > 0) {
            Container::get(self::class)->revokeAllForUser($userId, 'user_deleted');
        }
    }

    private static function extractUserId(mixed $user): int
    {
        if (is_int($user)) {
            return $user;
        }
        if (is_object($user) && isset($user->ID)) {
            return (int) $user->ID;
        }
        return 0;
    }

    public function issueRefresh(int $userId, ?string $ip, ?string $ua, ?string $family = null): array
    {
        $raw     = bin2hex(random_bytes(48));
        $hash    = hash('sha256', $raw);
        $family ??= wp_generate_uuid4();
        $expires = (new \DateTimeImmutable())->modify('+' . $this->settings->refreshTtl() . ' seconds');

        $this->tokenRepo->create([
            'user_id'    => $userId,
            'hash'       => $hash,
            'family'     => $family,
            'ip'         => $ip,
            'ua'         => $ua !== null ? substr($ua, 0, 500) : null,
            'expires_at' => $expires->format('Y-m-d H:i:s'),
            'revoked_at' => null,
        ]);

        return [
            'raw'        => $raw,
            'hash'       => $hash,
            'family'     => $family,
            'expires_at' => $expires,
        ];
    }

    public function rotateRefresh(string $rawRefresh, ?string $ip, ?string $ua): array
    {
        $hash = hash('sha256', $rawRefresh);
        $row  = $this->tokenRepo->findByHash($hash);

        if ($row === null) {
            throw new InvalidTokenException('not_found');
        }

        $userId = (int) $row['user_id'];
        $family = (string) $row['family'];

        if (!empty($row['revoked_at'])) {
            $revokedCount = $this->tokenRepo->revokeFamily($family);
            $this->logActivity('token_reuse_detected', $userId, [
                'family'        => $family,
                'revoked_count' => $revokedCount,
            ], $ip, $ua);
            do_action(HookRegistry::TOKEN_REUSE_DETECTED, $userId, $family);
            throw new TokenReuseException(['family' => $family, 'user_id' => $userId]);
        }

        if (strtotime((string) $row['expires_at']) < time()) {
            throw new InvalidTokenException('expired');
        }

        $this->tokenRepo->revoke((int) $row['id']);
        $new = $this->issueRefresh($userId, $ip, $ua, $family);

        $this->logActivity('refresh_success', $userId, [
            'family' => $family,
        ], $ip, $ua);

        do_action(HookRegistry::TOKEN_REFRESH_ISSUED, $userId, $family);

        return [
            'user_id' => $userId,
            'family'  => $family,
            'new'     => $new,
        ];
    }

    /** @return int|null Chủ của token vừa bị thu hồi, null nếu không có gì để thu hồi. */
    public function revokeOneByRaw(string $rawRefresh, int $actorUserId): ?int
    {
        $hash = hash('sha256', $rawRefresh);
        $row  = $this->tokenRepo->findByHash($hash);
        if ($row === null || !empty($row['revoked_at'])) {
            return null;
        }
        $this->tokenRepo->revoke((int) $row['id']);
        do_action(HookRegistry::TOKEN_REVOKED, (int) $row['user_id'], (string) $row['family'], 'logout');
        return (int) $row['user_id'];
    }

    public function revokeAllForUser(int $userId, string $reason = 'security'): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $active = $this->tokenRepo->listActiveByUser($userId);
        $count  = 0;
        foreach ($active as $row) {
            $this->tokenRepo->revoke((int) $row['id']);
            do_action(HookRegistry::TOKEN_REVOKED, $userId, (string) ($row['family'] ?? ''), $reason);
            $count++;
        }
        if ($count > 0) {
            $this->logActivity('tokens_revoked_all', $userId, [
                'reason'        => $reason,
                'revoked_count' => $count,
            ], null, null);
        }
        return $count;
    }

    private function logActivity(string $action, int $userId, array $after, ?string $ip, ?string $ua): void
    {
        $this->activityRepo->create([
            'actor_user_id' => $userId,
            'entity_type'   => 'auth_token',
            'entity_id'     => 0,
            'action'        => $action,
            'before_json'   => null,
            'after_json'    => $after,
            'ip'            => $ip,
            'user_agent'    => $ua !== null ? substr($ua, 0, 500) : null,
        ]);
    }
}
