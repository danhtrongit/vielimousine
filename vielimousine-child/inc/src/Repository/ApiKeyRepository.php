<?php
declare(strict_types=1);

namespace Vie\Repository;

final class ApiKeyRepository extends AbstractRepository
{
    protected function tableName(): string
    {
        return 'vie_api_key';
    }

    protected function fillable(): array
    {
        return ['name', 'prefix', 'hash', 'scopes', 'created_by', 'expires_at', 'revoked_at'];
    }

    protected function casts(): array
    {
        return [
            'id'         => 'int',
            'created_by' => 'int',
            'scopes'     => 'json',
        ];
    }

    protected function searchableColumns(): array
    {
        return [];
    }

    protected function defaultSort(): array
    {
        return ['id' => 'DESC'];
    }

    protected function filterConfig(): array
    {
        return [];
    }

    /** @return array<int,array<string,mixed>> Mọi khóa, mới nhất trước. */
    public function listAll(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT * FROM {$this->table()} ORDER BY id DESC", ARRAY_A);
        return array_map([$this, 'castRow'], $rows ?: []);
    }

    public function findByHash(string $hash): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table()} WHERE hash = %s LIMIT 1", $hash),
            ARRAY_A
        );
        return is_array($row) ? $this->castRow($row) : null;
    }

    /** Ghi lần dùng gần nhất; không đụng updated_at vì đây không phải thay đổi cấu hình khóa. */
    public function touch(int $id, string $usedAt, ?string $ip): void
    {
        global $wpdb;
        $wpdb->update($this->table(), ['last_used_at' => $usedAt, 'last_used_ip' => $ip], ['id' => $id]);
    }
}
