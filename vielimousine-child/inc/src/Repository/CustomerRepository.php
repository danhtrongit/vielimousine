<?php
declare(strict_types=1);

namespace Vie\Repository;

final class CustomerRepository extends AbstractRepository
{
    protected function tableName(): string
    {
        return 'vie_customer';
    }

    protected function fillable(): array
    {
        return [
            'phone', 'name', 'email', 'note',
            'vat_company_name', 'vat_tax_code', 'vat_address', 'vat_email',
            'booking_count',
        ];
    }

    protected function casts(): array
    {
        return [
            'id'            => 'int',
            'booking_count' => 'int',
        ];
    }

    protected function searchableColumns(): array
    {
        return ['phone', 'name', 'email'];
    }

    protected function defaultSort(): array
    {
        return ['created_at' => 'DESC'];
    }

    public function availableSorts(): array
    {
        return ['created_at', 'name', 'booking_count'];
    }

    protected function filterConfig(): array
    {
        return [
            'has_vat'   => ['type' => 'bool', 'column' => 'vat_tax_code'],
            'date_from' => ['type' => 'date_from', 'column' => 'created_at'],
            'date_to'   => ['type' => 'date_to',   'column' => 'created_at'],
            'q'         => ['type' => 'search'],
        ];
    }

    public function findByPhone(string $phone): ?array
    {
        $normalized = self::normalizePhone($phone);
        if ($normalized === '') {
            return null;
        }

        global $wpdb;
        $candidates = self::phoneLookupCandidates($normalized);
        $placeholders = implode(', ', array_fill(0, count($candidates), '%s'));

        // 1. Fast indexed lookup across canonical & legacy unspaced representations (0xxx / +84xxx / 84xxx).
        $params = array_merge($candidates, [$normalized]);
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$this->table()}
                  WHERE phone IN ({$placeholders})
                  ORDER BY CASE WHEN phone = %s THEN 0 ELSE 1 END, id ASC
                  LIMIT 1",
                ...$params
            ),
            ARRAY_A
        );
        if ($row !== null) {
            return $this->castRow($row);
        }

        // 2. Fallback for legacy rows containing spaces or punctuation (e.g. '+84 90 123 4567', '090-123-4567').
        $cleanExpr = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')";
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$this->table()}
                  WHERE {$cleanExpr} IN ({$placeholders})
                  ORDER BY id ASC",
                ...$candidates
            ),
            ARRAY_A
        ) ?: [];

        foreach ($rows as $candidateRow) {
            if (self::normalizePhone((string) ($candidateRow['phone'] ?? '')) === $normalized) {
                return $this->castRow($candidateRow);
            }
        }

        return null;
    }

    /**
     * @return string[]
     */
    public static function phoneLookupCandidates(string $normalized): array
    {
        if (preg_match('/^0(\d{9})$/', $normalized, $m) === 1) {
            return ['0' . $m[1], '+84' . $m[1], '84' . $m[1]];
        }
        return [$normalized];
    }

    public function findOrCreateByPhone(string $phone, array $data): array
    {
        $normalized = self::normalizePhone($phone);
        $existing   = $this->findByPhone($normalized);

        if ($existing !== null) {
            $update = [];
            if (!empty($data['name']) && empty($existing['name'])) {
                $update['name'] = (string) $data['name'];
            }
            if (!empty($data['email']) && empty($existing['email'])) {
                $update['email'] = (string) $data['email'];
            }
            if ($update !== []) {
                return $this->update((int) $existing['id'], $update);
            }
            return $existing;
        }

        return $this->create([
            'phone'         => $normalized,
            'name'          => (string) ($data['name']  ?? ''),
            'email'         => $data['email'] ?? null,
            'booking_count' => 0,
        ]);
    }

    public static function normalizePhone(string $phone): string
    {
        $phone   = trim($phone);
        $hasPlus = str_starts_with($phone, '+');
        $digits  = preg_replace('/\D+/', '', $phone) ?? '';
        if ($digits === '') {
            return '';
        }
        if (preg_match('/^84(\d{9})$/', $digits, $m) === 1) {
            return '0' . $m[1];
        }
        return $hasPlus ? '+' . $digits : $digits;
    }

    public function countOrders(int $customerId): int
    {
        if ($customerId <= 0) {
            return 0;
        }
        global $wpdb;
        $orderTbl = $wpdb->prefix . 'vie_order';
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$orderTbl} WHERE customer_id = %d",
                $customerId
            )
        );
    }

    /**
     * Đếm đơn của customer từ `vie_order` (loại trừ đơn đã hủy, nháp, hoặc no-show),
     * cập nhật cột `booking_count` và trả về số mới.
     */
    public function recomputeBookingCount(int $customerId): int
    {
        if ($customerId <= 0) {
            return 0;
        }
        global $wpdb;
        $orderTbl = $wpdb->prefix . 'vie_order';
        $count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$orderTbl} WHERE customer_id = %d AND status NOT IN ('cancelled', 'draft', 'no_show')",
                $customerId
            )
        );
        $wpdb->update(
            $this->table(),
            ['booking_count' => $count],
            ['id' => $customerId],
            ['%d'],
            ['%d']
        );
        return $count;
    }

    /**
     * Backfill: recompute booking_count cho tất cả customer.
     * Dùng cho one-shot migration sau khi fix bug counter.
     */
    public function recomputeAllBookingCounts(): int
    {
        global $wpdb;
        $orderTbl = $wpdb->prefix . 'vie_order';
        // Update bằng JOIN — 1 query duy nhất, scale tốt.
        $sql = "UPDATE {$this->table()} c
                LEFT JOIN (
                    SELECT customer_id, COUNT(*) AS cnt
                      FROM {$orderTbl}
                     WHERE status NOT IN ('cancelled', 'draft', 'no_show')
                     GROUP BY customer_id
                ) AS o ON o.customer_id = c.id
                   SET c.booking_count = COALESCE(o.cnt, 0)";
        return (int) $wpdb->query($sql);
    }
}
