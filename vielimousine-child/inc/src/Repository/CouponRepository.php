<?php
declare(strict_types=1);

namespace Vie\Repository;

final class CouponRepository extends AbstractRepository
{
    protected function tableName(): string
    {
        return 'vie_coupon';
    }

    protected function fillable(): array
    {
        return [
            'code', 'description', 'type', 'value',
            'min_order', 'max_discount',
            'usage_limit', 'usage_limit_per_user', 'used_count',
            'valid_from', 'valid_to',
            'hotel_ids', 'room_ids', 'booking_types',
            'is_active', 'sales_only', 'created_by',
        ];
    }

    protected function casts(): array
    {
        return [
            'id'                    => 'int',
            'value'                 => 'float',
            'min_order'             => 'float',
            'max_discount'          => 'float',
            'usage_limit'           => 'int',
            'usage_limit_per_user'  => 'int',
            'used_count'            => 'int',
            'hotel_ids'             => 'json',
            'room_ids'              => 'json',
            'booking_types'         => 'json',
            'is_active'             => 'bool',
            'sales_only'            => 'bool',
            'created_by'            => 'int',
        ];
    }

    protected function searchableColumns(): array
    {
        return ['code', 'description'];
    }

    protected function defaultSort(): array
    {
        return ['created_at' => 'DESC'];
    }

    public function availableSorts(): array
    {
        return ['created_at', 'code', 'valid_from', 'valid_to'];
    }

    protected function filterConfig(): array
    {
        return [
            'is_active'  => ['type' => 'bool',  'column' => 'is_active'],
            'sales_only' => ['type' => 'bool',  'column' => 'sales_only'],
            'q'          => ['type' => 'search'],
        ];
    }

    public function create(array $data): array
    {
        return parent::create($this->normalizeBooleans($data));
    }

    public function update(int $id, array $data): array
    {
        return parent::update($id, $this->normalizeBooleans($data));
    }

    public function findForUpdate(int $id): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table()} WHERE id = %d FOR UPDATE", $id),
            ARRAY_A
        );
        return $row !== null ? $this->castRow($row) : null;
    }

    public function findByCode(string $code): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table()} WHERE code = %s LIMIT 1", $code),
            ARRAY_A
        );
        return $row !== null ? $this->castRow($row) : null;
    }

    /**
     * Set mã đã tồn tại trong tập cần kiểm tra (key = code in hoa).
     *
     * Dùng cho sinh mã hàng loạt: 1 query cho cả lô ứng viên thay vì N lần
     * findByCode. Key in hoa vì collation của cột là case-insensitive.
     *
     * @param string[] $codes
     * @return array<string,true>
     */
    public function existingCodes(array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        global $wpdb;
        $placeholders = implode(', ', array_fill(0, count($codes), '%s'));
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT code FROM {$this->table()} WHERE code IN ({$placeholders})",
            ...$codes
        ));

        $map = [];
        foreach ($rows as $code) {
            $map[strtoupper((string) $code)] = true;
        }

        return $map;
    }

    /**
     * @param string[] $codes
     * @return array<int,array<string,mixed>>
     */
    public function findManyByCodes(array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        global $wpdb;
        $placeholders = implode(', ', array_fill(0, count($codes), '%s'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE code IN ({$placeholders}) ORDER BY id ASC",
            ...$codes
        ), ARRAY_A);

        return array_map([$this, 'castRow'], $rows ?: []);
    }

    /**
     * Atomic increment với guard `used_count < usage_limit`. Trả về true nếu thành
     * công (đã claim 1 slot), false nếu mã đã đạt giới hạn sử dụng.
     *
     * Đây là compare-and-swap thay cho SELECT-then-UPDATE — chống race khi 2
     * order song song dùng cùng mã ở slot cuối cùng.
     */
    public function incrementUsedAtomic(int $id): bool
    {
        global $wpdb;
        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table()}
                SET used_count = used_count + 1,
                    updated_at = %s
              WHERE id = %d
                AND (usage_limit IS NULL OR used_count < usage_limit)",
            current_time('mysql'),
            $id
        ));
        if ($affected === false) {
            throw new \RuntimeException('Coupon increment failed: ' . $wpdb->last_error);
        }
        return (int) $affected === 1;
    }

    /**
     * Giảm `used_count` an toàn (không bao giờ âm) khi giải phóng lượt dùng.
     */
    public function decrementUsed(int $id, int $by = 1): void
    {
        $step = max(1, $by);
        global $wpdb;
        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table()}
                SET used_count = CASE WHEN used_count >= %d THEN used_count - %d ELSE 0 END,
                    updated_at = %s
              WHERE id = %d",
            $step,
            $step,
            current_time('mysql'),
            $id
        ));
        if ($affected === false) {
            throw new \RuntimeException('Coupon decrement failed: ' . $wpdb->last_error);
        }
    }

    /**
     * Đếm số bản ghi tham chiếu đến coupon từ `vie_order` và `vie_coupon_usage`.
     */
    public function countReferences(int $id): int
    {
        if ($id <= 0) {
            return 0;
        }
        global $wpdb;
        $orderTable = $wpdb->prefix . 'vie_order';
        $usageTable = $wpdb->prefix . 'vie_coupon_usage';

        $orderCount = (int) $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM {$orderTable} WHERE coupon_id = %d", $id)
        );
        $usageCount = (int) $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM {$usageTable} WHERE coupon_id = %d", $id)
        );

        return $orderCount + $usageCount;
    }

    /**
     * @deprecated Use incrementUsedAtomic() — không có guard, dễ vượt limit.
     */
    public function incrementUsed(int $id): void
    {
        $this->incrementUsedAtomic($id);
    }

    private function normalizeBooleans(array $data): array
    {
        foreach (['is_active', 'sales_only'] as $boolCol) {
            if (array_key_exists($boolCol, $data) && $data[$boolCol] !== null) {
                $data[$boolCol] = ((bool) $data[$boolCol]) ? 1 : 0;
            }
        }
        return $data;
    }
}
