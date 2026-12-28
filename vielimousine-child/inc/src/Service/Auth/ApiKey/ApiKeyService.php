<?php
declare(strict_types=1);

namespace Vie\Service\Auth\ApiKey;

use Vie\Repository\ActivityLogRepository;
use Vie\Repository\ApiKeyRepository;
use Vie\Service\Auth\RoleInstaller;
use Vie\Support\ClientIp;

final class ApiKeyService
{
    private const KEY_PATTERN    = '/\Avie_[a-f0-9]{64}\z/';
    private const PREFIX_LENGTH  = 12; // "vie_" + 8 ký tự
    /** last_used_at chỉ cần chính xác tới vài phút; tránh một lệnh UPDATE cho mỗi request. */
    private const TOUCH_INTERVAL = 300;

    public function __construct(
        private readonly ApiKeyRepository $repo,
        private readonly ActivityLogRepository $activityRepo,
    ) {
    }

    /** @return array<int,array<string,mixed>> */
    public function list(): array
    {
        return array_map([$this, 'present'], $this->repo->listAll());
    }

    /**
     * @param string[] $scopes
     * @return array<string,mixed> Thông tin khóa kèm `key` bản rõ — lần duy nhất bản rõ rời khỏi hàm này.
     */
    public function create(string $name, array $scopes, ?string $expiresAt, int $userId): array
    {
        $plain = 'vie_' . bin2hex(random_bytes(32));
        $row   = $this->repo->create([
            'name'       => $name,
            'prefix'     => substr($plain, 0, self::PREFIX_LENGTH),
            'hash'       => self::hash($plain),
            'scopes'     => $scopes,
            'created_by' => $userId,
            'expires_at' => $expiresAt,
        ]);
        $this->log('api_key_created', $row, $userId);

        return $this->present($row) + ['key' => $plain];
    }

    /** Thu hồi khóa (gọi lại nhiều lần không đổi kết quả). Trả null nếu khóa không tồn tại. */
    public function revoke(int $id, int $userId): ?array
    {
        $row = $this->repo->find($id);
        if ($row === null) {
            return null;
        }
        if (empty($row['revoked_at'])) {
            $row = $this->repo->update($id, ['revoked_at' => current_time('mysql')]);
            $this->log('api_key_revoked', $row, $userId);
        }
        return $this->present($row);
    }

    /** @throws ApiKeyException */
    public function authenticate(string $plain): ApiKeyPrincipal
    {
        $row = preg_match(self::KEY_PATTERN, $plain) === 1
            ? $this->repo->findByHash(self::hash($plain))
            : null;
        if ($row === null) {
            throw new ApiKeyException('invalid_api_key', 'Khóa API không hợp lệ');
        }

        $status = self::status($row);
        if ($status === 'revoked') {
            throw new ApiKeyException('api_key_revoked', 'Khóa API đã bị thu hồi');
        }
        if ($status === 'expired') {
            throw new ApiKeyException('api_key_expired', 'Khóa API đã hết hạn');
        }

        // Quyền của khóa bám theo người tạo: bị xóa hoặc mất quyền quản lý API thì khóa ngừng hoạt động.
        $userId = (int) $row['created_by'];
        if ($userId <= 0 || !user_can($userId, RoleInstaller::CAP_MANAGE_API)) {
            throw new ApiKeyException('api_key_owner_inactive', 'Người tạo khóa API không còn quyền quản trị');
        }

        $this->touch($row);

        $scopes = is_array($row['scopes']) ? array_values(array_filter($row['scopes'], 'is_string')) : [];
        return new ApiKeyPrincipal((int) $row['id'], $userId, $scopes);
    }

    private function touch(array $row): void
    {
        $now  = current_time('mysql');
        $last = strtotime((string) ($row['last_used_at'] ?? ''));
        if ($last !== false && strtotime($now) - $last < self::TOUCH_INTERVAL) {
            return;
        }
        $this->repo->touch((int) $row['id'], $now, ClientIp::clientIp() ?: null);
    }

    private static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    private static function status(array $row): string
    {
        if (!empty($row['revoked_at'])) {
            return 'revoked';
        }
        // Khóa dùng được hết ngày expires_at theo múi giờ của website.
        if (!empty($row['expires_at']) && (string) $row['expires_at'] < wp_date('Y-m-d')) {
            return 'expired';
        }
        return 'active';
    }

    /** Liệt kê từng trường để `hash` không bao giờ lọt ra ngoài. */
    private function present(array $row): array
    {
        $creator = get_userdata((int) $row['created_by']);
        return [
            'id'           => (int) $row['id'],
            'name'         => (string) $row['name'],
            'prefix'       => (string) $row['prefix'],
            'scopes'       => is_array($row['scopes']) ? array_values($row['scopes']) : [],
            'status'       => self::status($row),
            'expires_at'   => $row['expires_at'] ?: null,
            'last_used_at' => $row['last_used_at'] ?? null,
            'last_used_ip' => $row['last_used_ip'] ?? null,
            'created_at'   => (string) $row['created_at'],
            'created_by'   => $creator
                ? ['id' => (int) $creator->ID, 'display_name' => (string) $creator->display_name]
                : null,
            'revoked_at'   => $row['revoked_at'] ?? null,
        ];
    }

    private function log(string $action, array $row, int $userId): void
    {
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $this->activityRepo->create([
            'actor_user_id' => $userId,
            'entity_type'   => 'api_key',
            'entity_id'     => (int) $row['id'],
            'action'        => $action,
            'before_json'   => null,
            'after_json'    => [
                'name'       => $row['name'],
                'prefix'     => $row['prefix'],
                'scopes'     => $row['scopes'],
                'expires_at' => $row['expires_at'],
            ],
            'ip'            => ClientIp::clientIp() ?: null,
            'user_agent'    => $ua !== null ? substr((string) $ua, 0, 500) : null,
        ]);
    }
}
