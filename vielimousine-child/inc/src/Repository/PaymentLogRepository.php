<?php
declare(strict_types=1);

namespace Vie\Repository;

use Vie\Support\QueryBuilder;

final class PaymentLogRepository extends AbstractRepository
{
    protected function tableName(): string
    {
        return 'vie_payment_log';
    }

    /** Báo cáo cần kéo toàn bộ giao dịch trong khoảng (client tự tổng hợp) — nâng trần per_page. */
    protected function maxPerPage(): int
    {
        return 10000;
    }

    protected function fillable(): array
    {
        // SYSTEM-MANAGED FIELDS:
        //   - 'raw_payload' → chỉ SepayWebhook ghi (toàn bộ Webhook payload).
        //                     PaymentEntryValidation KHÔNG list raw_payload → manual entries
        //                     từ admin sẽ bị Validator strip → không thể giả mạo gateway data.
        // 'gateway' + 'transaction_id' admin CÓ THỂ set (vd: ghi manual deposit kèm mã GD ngân hàng);
        // UNIQUE(gateway, transaction_id) constraint + idempotency pre-check trong PaymentLedger
        // chặn collision/replay.
        return [
            'order_id', 'type', 'amount', 'method',
            'gateway', 'transaction_id', 'note',
            'paid_at', 'created_by', 'raw_payload', 'webhook_event_id',
        ];
    }

    protected function casts(): array
    {
        return [
            'id'          => 'int',
            'order_id'    => 'int',
            'amount'      => 'float',
            'created_by'  => 'int',
            'raw_payload' => 'json',
            'webhook_event_id' => 'int',
        ];
    }

    protected function searchableColumns(): array
    {
        return ['transaction_id'];
    }

    protected function defaultSort(): array
    {
        return ['created_at' => 'DESC'];
    }

    public function availableSorts(): array
    {
        return ['created_at', 'paid_at', 'amount'];
    }

    /**
     * Supported date range filters:
     * - `date_from` / `date_to`: filter by `created_at` (backward-compatible default).
     * - `paid_at_from` / `paid_at_to` (aliases: `paid_from` / `paid_to`): filter by
     *   effective payment timestamp `COALESCE(NULLIF(paid_at, ''), created_at)` in
     *   `YYYY-MM-DD` (inclusive full day `00:00:00`..`23:59:59`) or `YYYY-MM-DD HH:MM:SS`.
     */
    protected function filterConfig(): array
    {
        return [
            'order_id'  => ['type' => 'exact',     'column' => 'order_id'],
            'type'      => ['type' => 'in',        'column' => 'type'],
            'method'    => ['type' => 'in',        'column' => 'method'],
            'gateway'   => ['type' => 'exact',     'column' => 'gateway'],
            'date_from' => ['type' => 'date_from', 'column' => 'created_at'],
            'date_to'   => ['type' => 'date_to',   'column' => 'created_at'],
        ];
    }

    /**
     * Validate and parse a `hotel_ids` filter (comma-separated positive ints or array of positive ints).
     *
     * @return array{applied:bool,valid:bool,ids:list<int>}
     */
    public static function parseHotelIds(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return ['applied' => false, 'valid' => true, 'ids' => []];
        }

        if (!is_string($raw) && !is_int($raw) && !is_array($raw)) {
            return ['applied' => true, 'valid' => false, 'ids' => []];
        }

        $tokens = [];
        if (is_array($raw)) {
            foreach ($raw as $entry) {
                if ($entry === null) {
                    continue;
                }
                if (!is_string($entry) && !is_int($entry)) {
                    return ['applied' => true, 'valid' => false, 'ids' => []];
                }
                foreach (explode(',', (string) $entry) as $piece) {
                    $tokens[] = trim($piece);
                }
            }
        } else {
            foreach (explode(',', (string) $raw) as $piece) {
                $tokens[] = trim($piece);
            }
        }

        $nonEmpty = array_values(array_filter($tokens, static fn(string $t): bool => $t !== ''));
        if ($nonEmpty === []) {
            return ['applied' => false, 'valid' => true, 'ids' => []];
        }

        // Reject malformed empty segments inside a non-empty list such as "1,,2"
        if (count($nonEmpty) !== count($tokens)) {
            return ['applied' => true, 'valid' => false, 'ids' => []];
        }

        $ids = [];
        foreach ($nonEmpty as $tok) {
            if (!preg_match('/^[1-9][0-9]*$/', $tok)) {
                return ['applied' => true, 'valid' => false, 'ids' => []];
            }
            $id = (int) $tok;
            if ($id <= 0) {
                return ['applied' => true, 'valid' => false, 'ids' => []];
            }
            if (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return ['applied' => true, 'valid' => true, 'ids' => $ids];
    }

    /**
     * Validate and normalize a date/datetime filter bound (`YYYY-MM-DD` or `YYYY-MM-DD HH:MM:SS`).
     *
     * @return array{applied:bool,valid:bool,bound:string,raw:string}
     */
    public static function parseDateBound(mixed $raw, bool $isEndOfDay): array
    {
        if ($raw === null || $raw === '') {
            return ['applied' => false, 'valid' => true, 'bound' => '', 'raw' => ''];
        }
        if (!is_string($raw)) {
            return ['applied' => true, 'valid' => false, 'bound' => '', 'raw' => ''];
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return ['applied' => false, 'valid' => true, 'bound' => '', 'raw' => ''];
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
            $dt     = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($dt === false || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                return ['applied' => true, 'valid' => false, 'bound' => '', 'raw' => $trimmed];
            }
            return [
                'applied' => true,
                'valid'   => true,
                'bound'   => $trimmed . ($isEndOfDay ? ' 23:59:59' : ' 00:00:00'),
                'raw'     => $trimmed,
            ];
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $trimmed) === 1) {
            $dt     = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $trimmed);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($dt === false || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                return ['applied' => true, 'valid' => false, 'bound' => '', 'raw' => $trimmed];
            }
            return [
                'applied' => true,
                'valid'   => true,
                'bound'   => $trimmed,
                'raw'     => $trimmed,
            ];
        }

        return ['applied' => true, 'valid' => false, 'bound' => '', 'raw' => $trimmed];
    }

    public function all(array $params = []): array
    {
        $result = parent::all($params);
        $result['data'] = $this->attachOrderHotelIds($result['data']);
        $result['data'] = $this->attachOrderContext($result['data']);
        return $result;
    }

    protected function applyFilters(QueryBuilder $qb, array $params): array
    {
        $applied = parent::applyFilters($qb, $params);

        $paidExpr = "COALESCE(NULLIF(paid_at, ''), created_at)";

        $fromKey = array_key_exists('paid_at_from', $params) && $params['paid_at_from'] !== '' && $params['paid_at_from'] !== null
            ? 'paid_at_from'
            : (array_key_exists('paid_from', $params) ? 'paid_from' : null);
        if ($fromKey !== null) {
            $parsedFrom = self::parseDateBound($params[$fromKey], false);
            if ($parsedFrom['applied']) {
                if (!$parsedFrom['valid']) {
                    throw new RepositoryException("{$fromKey} filter must be YYYY-MM-DD or YYYY-MM-DD HH:MM:SS");
                }
                $qb->where($paidExpr, '>=', $parsedFrom['bound']);
                $applied[$fromKey] = $parsedFrom['raw'];
            }
        }

        $toKey = array_key_exists('paid_at_to', $params) && $params['paid_at_to'] !== '' && $params['paid_at_to'] !== null
            ? 'paid_at_to'
            : (array_key_exists('paid_to', $params) ? 'paid_to' : null);
        if ($toKey !== null) {
            $parsedTo = self::parseDateBound($params[$toKey], true);
            if ($parsedTo['applied']) {
                if (!$parsedTo['valid']) {
                    throw new RepositoryException("{$toKey} filter must be YYYY-MM-DD or YYYY-MM-DD HH:MM:SS");
                }
                $qb->where($paidExpr, '<=', $parsedTo['bound']);
                $applied[$toKey] = $parsedTo['raw'];
            }
        }

        if (array_key_exists('hotel_ids', $params)) {
            $parsed = self::parseHotelIds($params['hotel_ids']);
            if ($parsed['applied']) {
                if (!$parsed['valid']) {
                    throw new RepositoryException('hotel_ids filter must be comma-separated positive integers');
                }
                $orderIds = $this->findOrderIdsByHotelIds($parsed['ids']);
                $qb->whereIn('order_id', $orderIds);
                $applied['hotel_ids'] = $parsed['ids'];
            }
        }

        return $applied;
    }

    /**
     * @param list<int> $hotelIds
     * @return list<int>
     */
    private function findOrderIdsByHotelIds(array $hotelIds): array
    {
        if ($hotelIds === []) {
            return [];
        }

        global $wpdb;
        $itemTbl = $wpdb->prefix . 'vie_order_item';
        $place   = implode(',', array_fill(0, count($hotelIds), '%d'));
        $sql     = "SELECT DISTINCT order_id FROM {$itemTbl} WHERE hotel_id IN ({$place})";
        $rows    = $wpdb->get_results($wpdb->prepare($sql, ...$hotelIds), ARRAY_A) ?: [];

        $orderIds = [];
        foreach ($rows as $row) {
            $oid = (int) ($row['order_id'] ?? 0);
            if ($oid > 0) {
                $orderIds[] = $oid;
            }
        }
        return $orderIds;
    }

    /**
     * Attach per-row `hotel_ids` (`list<int>`) from `vie_order_item` in one query.
     */
    public function attachOrderHotelIds(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $orderIds = [];
        foreach ($rows as $row) {
            $oid = (int) ($row['order_id'] ?? 0);
            if ($oid > 0 && !in_array($oid, $orderIds, true)) {
                $orderIds[] = $oid;
            }
        }

        $hotelMap = [];
        if ($orderIds !== []) {
            global $wpdb;
            $itemTbl = $wpdb->prefix . 'vie_order_item';
            $place   = implode(',', array_fill(0, count($orderIds), '%d'));
            $sql     = "SELECT DISTINCT order_id, hotel_id FROM {$itemTbl} WHERE order_id IN ({$place}) AND hotel_id > 0 ORDER BY order_id ASC, hotel_id ASC";
            $itemRows = $wpdb->get_results($wpdb->prepare($sql, ...$orderIds), ARRAY_A) ?: [];
            foreach ($itemRows as $ir) {
                $oid = (int) ($ir['order_id'] ?? 0);
                $hid = (int) ($ir['hotel_id'] ?? 0);
                if ($oid > 0 && $hid > 0) {
                    $hotelMap[$oid][] = $hid;
                }
            }
        }

        foreach ($rows as &$row) {
            $oid = (int) ($row['order_id'] ?? 0);
            $row['hotel_ids'] = $hotelMap[$oid] ?? [];
        }
        unset($row);

        return $rows;
    }

    /**
     * Attach order `sales_user_id` (?int), `source` (?string), and `order_created_at` (?string)
     * from `vie_order` in a single batched query (no N+1).
     */
    public function attachOrderContext(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $orderIds = [];
        foreach ($rows as $row) {
            $oid = (int) ($row['order_id'] ?? 0);
            if ($oid > 0 && !in_array($oid, $orderIds, true)) {
                $orderIds[] = $oid;
            }
        }

        $orderMap = [];
        if ($orderIds !== []) {
            global $wpdb;
            $orderTbl     = $wpdb->prefix . 'vie_order';
            $place        = implode(',', array_fill(0, count($orderIds), '%d'));
            $sql          = "SELECT id, sales_user_id, source, created_at FROM {$orderTbl} WHERE id IN ({$place})";
            $prevSuppress = method_exists($wpdb, 'suppress_errors') ? $wpdb->suppress_errors(true) : false;
            try {
                $orderRows = $wpdb->get_results($wpdb->prepare($sql, ...$orderIds), ARRAY_A) ?: [];
                foreach ($orderRows as $or) {
                    $oid = (int) ($or['id'] ?? 0);
                    if ($oid <= 0) {
                        continue;
                    }
                    $rawSales = $or['sales_user_id'] ?? null;
                    $orderMap[$oid] = [
                        'sales_user_id'    => ($rawSales !== null && (int) $rawSales > 0) ? (int) $rawSales : null,
                        'source'           => isset($or['source']) && $or['source'] !== '' ? (string) $or['source'] : null,
                        'order_created_at' => isset($or['created_at']) && $or['created_at'] !== '' ? (string) $or['created_at'] : null,
                    ];
                }
            } catch (\Throwable) {
                // Keep null defaults if vie_order is unavailable in an isolated unit test stub.
            } finally {
                if (method_exists($wpdb, 'suppress_errors')) {
                    $wpdb->suppress_errors($prevSuppress);
                }
            }
        }

        foreach ($rows as &$row) {
            $oid = (int) ($row['order_id'] ?? 0);
            $ctx = $orderMap[$oid] ?? null;
            $row['sales_user_id']    = $ctx['sales_user_id'] ?? null;
            $row['source']           = $ctx['source'] ?? null;
            $row['order_created_at'] = $ctx['order_created_at'] ?? null;
        }
        unset($row);

        return $rows;
    }

    public function create(array $data): array
    {
        global $wpdb;

        $insert = $this->filterFillable($data);
        $insert = $this->encodeJsonFields($insert);
        $insert['created_at'] = current_time('mysql');

        $wpdb->insert($this->table(), $insert);

        if ($wpdb->insert_id === 0) {
            throw new RepositoryException("Insert failed: {$wpdb->last_error}");
        }

        return $this->findOrFail((int) $wpdb->insert_id);
    }

    public function update(int $id, array $data): array
    {
        throw new RepositoryException('Payment logs are immutable — update is not allowed');
    }

    public function delete(int $id): bool
    {
        throw new RepositoryException('Payment logs are immutable — delete is not allowed');
    }
}
