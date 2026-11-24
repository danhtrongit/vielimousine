<?php
declare(strict_types=1);

namespace Vie\Repository;

use Vie\Schema\SchemaManager;
use Vie\Support\QueryBuilder;

final class OrderRepository extends AbstractRepository
{
    protected function tableName(): string
    {
        return 'vie_order';
    }

    /** Báo cáo cần kéo toàn bộ đơn trong khoảng (client tự tổng hợp) — nâng trần per_page. */
    protected function maxPerPage(): int
    {
        return 10000;
    }

    protected function fillable(): array
    {
        // SYSTEM-MANAGED FIELDS (KHÔNG được expose qua API validation rules):
        //   - 'code'             → sinh bởi OrderCodeGenerator
        //   - 'idempotency_key'  → từ header X-Idempotency-Key (OrderController::store)
        //   - 'paid_amount'      → cập nhật bởi PaymentLedger (không nhận từ client)
        //   - 'confirmed_at'     → set khi PaymentLedger auto-confirm
        //   - 'cancelled_at'     → set khi OrderService::cancel
        // Các fields này nằm trong fillable vì system code cần write được;
        // bảo vệ ở layer validation (OrderValidation / OrderCreateValidation KHÔNG list chúng).
        return [
            'code', 'idempotency_key', 'customer_id',
            'customer_phone', 'customer_name', 'customer_email', 'customer_vat',
            'sales_user_id', 'source',
            'checkin', 'checkout', 'nights', 'adults', 'children', 'child_ages',
            'customer_note', 'internal_note',
            'pickup', 'dropoff',
            'subtotal', 'discount', 'tax', 'total', 'cost_total', 'profit_total',
            'currency', 'coupon_id', 'coupon_code', 'booking_quote_id',
            'payment_status', 'paid_amount', 'paid_at',
            'partner_payment_status',
            'invoice_number', 'voucher_code',
            'checkin_code', 'checkin_code_sent_at',
            'status', 'confirmed_at', 'cancelled_at', 'cancel_reason', 'completed_at',
            'created_by', 'ip', 'user_agent', 'draft_payload',
        ];
    }

    protected function casts(): array
    {
        return [
            'id'              => 'int',
            'customer_id'     => 'int',
            'sales_user_id'   => 'int',
            'nights'          => 'int',
            'adults'          => 'int',
            'children'        => 'int',
            'child_ages'      => 'json',
            'customer_vat'    => 'json',
            'pickup'          => 'json',
            'dropoff'         => 'json',
            'subtotal'        => 'float',
            'discount'        => 'float',
            'tax'             => 'float',
            'total'           => 'float',
            'cost_total'      => 'float',
            'profit_total'    => 'float',
            'hotel_subtotal'   => 'float',
            'ticket_subtotal'  => 'float',
            'coupon_id'        => 'int',
            'booking_quote_id' => 'int',
            'paid_amount'      => 'float',
            'created_by'      => 'int',
            'draft_payload'   => 'json',
        ];
    }

    protected function searchableColumns(): array
    {
        return ['code', 'customer_phone', 'customer_name', 'customer_email'];
    }

    protected function defaultSort(): array
    {
        // Theo id (auto-increment) thay vì created_at: đơn mới tạo luôn có id lớn nhất nên
        // luôn nằm đầu danh sách — kể cả khi có đơn import created_at ở tương lai (order_date 2026...).
        return ['id' => 'DESC'];
    }

    public function availableSorts(): array
    {
        return ['id', 'created_at', 'checkin', 'total', 'code', 'status'];
    }

    protected function filterConfig(): array
    {
        return [
            'status'         => ['type' => 'in',        'column' => 'status'],
            'payment_status' => ['type' => 'in',        'column' => 'payment_status'],
            'source'         => ['type' => 'in',        'column' => 'source'],
            'sales_user_id'    => ['type' => 'exact',     'column' => 'sales_user_id'],
            'customer_id'      => ['type' => 'exact',     'column' => 'customer_id'],
            'booking_quote_id' => ['type' => 'exact',     'column' => 'booking_quote_id'],
            'date_from'        => ['type' => 'date_from', 'column' => 'created_at'],
            'date_to'        => ['type' => 'date_to',   'column' => 'created_at'],
            'checkin_from'   => ['type' => 'date_from', 'column' => 'checkin'],
            'checkin_to'     => ['type' => 'date_to',   'column' => 'checkin'],
            'q'              => ['type' => 'search'],
            'id__in'         => ['type' => 'in',        'column' => 'id'],
        ];
    }

    /**
     * Validate and parse a `hotel_ids` filter (comma-separated positive ints or array of positive ints).
     *
     * @return array{applied:bool,valid:bool,ids:list<int>}
     */
    public static function parseHotelIds(mixed $raw): array
    {
        return PaymentLogRepository::parseHotelIds($raw);
    }

    protected function applyFilters(QueryBuilder $qb, array $params): array
    {
        $applied = parent::applyFilters($qb, $params);

        if (array_key_exists('hotel_ids', $params)) {
            $parsed = self::parseHotelIds($params['hotel_ids']);
            if ($parsed['applied']) {
                if (!$parsed['valid']) {
                    throw new RepositoryException('hotel_ids filter must be comma-separated positive integers');
                }
                $orderIds = $this->findOrderIdsByHotelIds($parsed['ids']);
                $qb->whereIn('id', $orderIds);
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

    public function all(array $params = []): array
    {
        $params = $this->applyUserScope($params);
        if (isset($params['__force_empty']) && $params['__force_empty'] === true) {
            return [
                'data' => [],
                'pagination' => [
                    'page' => 1, 'per_page' => (int) ($params['per_page'] ?? 20),
                    'total' => 0, 'total_pages' => 0,
                    'has_next' => false, 'has_prev' => false,
                ],
                'sort' => ['field' => 'created_at', 'order' => 'desc'],
                'filters_applied' => [],
            ];
        }
        unset($params['__force_empty']);
        $result = parent::all($params);
        $result['data'] = $this->attachItemAggregates($result['data']);
        return $result;
    }

    /**
     * Gắn cột tổng hợp từ vie_order_item cho mỗi order row:
     * hotel_ids (int[]), hotel_names, hotel_subtotal, ticket_subtotal — batched queries cho cả page (không N+1).
     */
    public function attachItemAggregates(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $orderIds = [];
        foreach ($rows as $row) {
            $oid = (int) ($row['id'] ?? 0);
            if ($oid > 0 && !in_array($oid, $orderIds, true)) {
                $orderIds[] = $oid;
            }
        }

        $aggregates = [];
        $hotelIdMap = [];
        if ($orderIds !== []) {
            global $wpdb;
            $itemTbl  = $wpdb->prefix . 'vie_order_item';
            $hotelTbl = $wpdb->prefix . 'vie_hotel';
            $place    = implode(',', array_fill(0, count($orderIds), '%d'));
            $sql = "
                SELECT
                    i.order_id,
                    GROUP_CONCAT(DISTINCT h.name ORDER BY h.name SEPARATOR ', ') AS hotel_names,
                    SUM(i.room_subtotal + i.extra_adult_total + i.child_surcharge_total) AS hotel_subtotal,
                    SUM(i.ticket_subtotal) AS ticket_subtotal
                FROM {$itemTbl} i
                LEFT JOIN {$hotelTbl} h ON h.id = i.hotel_id
                WHERE i.order_id IN ({$place})
                GROUP BY i.order_id
            ";
            $aggRows = $wpdb->get_results($wpdb->prepare($sql, ...$orderIds), ARRAY_A) ?: [];
            foreach ($aggRows as $ar) {
                $aggregates[(int) $ar['order_id']] = [
                    'hotel_names'     => (string) ($ar['hotel_names'] ?? ''),
                    'hotel_subtotal'  => (float) $ar['hotel_subtotal'],
                    'ticket_subtotal' => (float) $ar['ticket_subtotal'],
                ];
            }

            $idSql  = "SELECT DISTINCT order_id, hotel_id FROM {$itemTbl} WHERE order_id IN ({$place}) AND hotel_id > 0 ORDER BY order_id ASC, hotel_id ASC";
            $idRows = $wpdb->get_results($wpdb->prepare($idSql, ...$orderIds), ARRAY_A) ?: [];
            foreach ($idRows as $ir) {
                $oid = (int) ($ir['order_id'] ?? 0);
                $hid = (int) ($ir['hotel_id'] ?? 0);
                if ($oid > 0 && $hid > 0) {
                    $hotelIdMap[$oid][] = $hid;
                }
            }
        }

        foreach ($rows as &$row) {
            $oid                    = (int) ($row['id'] ?? 0);
            $agg                    = $aggregates[$oid] ?? null;
            $row['hotel_ids']       = $hotelIdMap[$oid] ?? [];
            $row['hotel_names']     = $agg['hotel_names'] ?? '';
            $row['hotel_subtotal']  = $agg['hotel_subtotal'] ?? 0.0;
            $row['ticket_subtotal'] = $agg['ticket_subtotal'] ?? 0.0;
        }
        unset($row);

        return $rows;
    }

    public function canUserViewOrder(int $userId, array $order): bool
    {
        if ($userId === 0) {
            return false;
        }
        if (user_can($userId, 'vie_view_all_orders')) {
            return true;
        }
        if (user_can($userId, 'vie_view_own_orders')) {
            return (int) ($order['sales_user_id'] ?? 0) === $userId;
        }
        return false;
    }

    protected function applyUserScope(array $params): array
    {
        $userId = (int) get_current_user_id();
        if ($userId === 0) {
            return $params;
        }

        if (user_can($userId, 'vie_view_all_orders')) {
            return $params;
        }

        if (user_can($userId, 'vie_view_own_orders')) {
            $params['sales_user_id'] = $userId;
            return $params;
        }

        $params['__force_empty'] = true;
        return $params;
    }

    public function create(array $data): array
    {
        if (isset($data['booking_quote_id']) && (int) $data['booking_quote_id'] > 0) {
            $qid     = (int) $data['booking_quote_id'];
            $payload = is_array($data['draft_payload'] ?? null) ? $data['draft_payload'] : [];
            $payload['booking_quote_id'] ??= $qid;
            $payload['quote_id']         ??= $qid;
            $data['draft_payload'] = $payload;

            try {
                return parent::create($data);
            } catch (\Throwable $e) {
                if (stripos($e->getMessage(), 'booking_quote_id') !== false) {
                    unset($data['booking_quote_id']);
                    return parent::create($data);
                }
                throw $e;
            }
        }

        return parent::create($data);
    }

    public function update(int $id, array $data): array
    {
        if (isset($data['booking_quote_id']) && (int) $data['booking_quote_id'] > 0) {
            $qid     = (int) $data['booking_quote_id'];
            $payload = is_array($data['draft_payload'] ?? null) ? $data['draft_payload'] : null;
            if ($payload !== null) {
                $payload['booking_quote_id'] ??= $qid;
                $payload['quote_id']         ??= $qid;
                $data['draft_payload'] = $payload;
            }

            try {
                return parent::update($id, $data);
            } catch (\Throwable $e) {
                if (stripos($e->getMessage(), 'booking_quote_id') !== false) {
                    unset($data['booking_quote_id']);
                    return parent::update($id, $data);
                }
                throw $e;
            }
        }

        return parent::update($id, $data);
    }

    protected function castRow(array $row): array
    {
        $cast = parent::castRow($row);
        if (empty($cast['booking_quote_id']) && is_array($cast['draft_payload'] ?? null)) {
            $metaQid = (int) ($cast['draft_payload']['booking_quote_id'] ?? $cast['draft_payload']['quote_id'] ?? 0);
            if ($metaQid > 0) {
                $cast['booking_quote_id'] = $metaQid;
            }
        }
        return $cast;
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

    /**
     * Tìm đơn hàng hoặc đơn nháp chưa hủy (`status <> 'cancelled'`) gắn với `booking_quote_id`
     * (kiểm tra cả cột `booking_quote_id` lẫn `draft_payload` JSON cho nháp cũ).
     */
    public function findActiveByBookingQuoteId(int $quoteId, ?int $excludeOrderId = null, bool $forUpdate = false): ?array
    {
        if ($quoteId <= 0) {
            return null;
        }

        global $wpdb;
        // NEW-7: không bao giờ FOR UPDATE trên vie_order (fallback LIKE quét toàn bảng → next-key lock
        // chặn mọi INSERT đơn, kể cả checkout public; gap lock trên idx_booking_quote_id cũng chặn
        // INSERT các đơn booking_quote_id = NULL). Thay vào đó khoá đúng 1 dòng báo giá theo PK để
        // tuần tự hoá việc chuyển cùng một báo giá; các truy vấn dưới đây là đọc thường, chạy SAU khi
        // giành được khoá nên snapshot RR đã thấy đơn của giao dịch thắng trước đó.
        if ($forUpdate) {
            $this->lockBookingQuoteRow($quoteId);
        }

        // 1. Tra cứu trực tiếp trên cột booking_quote_id (nếu bảng đã nâng cấp schema 1.3.0).
        //    wpdb thật trả null + last_error khi lỗi SQL (vd thiếu cột); stub test có thể ném lỗi.
        $columnLookupFailed = false;
        $hasLastError       = property_exists($wpdb, 'last_error');
        $savedError         = $hasLastError ? (string) $wpdb->last_error : '';
        if ($hasLastError) {
            $wpdb->last_error = '';
        }
        $prevSuppress = method_exists($wpdb, 'suppress_errors') ? $wpdb->suppress_errors(true) : false;
        try {
            if ($excludeOrderId !== null && $excludeOrderId > 0) {
                $sql = $wpdb->prepare(
                    "SELECT * FROM {$this->table()} WHERE booking_quote_id = %d AND status <> %s AND id <> %d ORDER BY id ASC LIMIT 1",
                    $quoteId,
                    'cancelled',
                    $excludeOrderId
                );
            } else {
                $sql = $wpdb->prepare(
                    "SELECT * FROM {$this->table()} WHERE booking_quote_id = %d AND status <> %s ORDER BY id ASC LIMIT 1",
                    $quoteId,
                    'cancelled'
                );
            }
            $row = $wpdb->get_row($sql, ARRAY_A);
            if ($hasLastError && (string) $wpdb->last_error !== '') {
                $columnLookupFailed = true;
            } elseif (is_array($row)) {
                return $this->castRow($row);
            }
        } catch (\Throwable) {
            // Fallback sang tìm theo draft_payload nếu bảng test/cũ chưa có cột booking_quote_id.
            $columnLookupFailed = true;
        } finally {
            if (method_exists($wpdb, 'suppress_errors')) {
                $wpdb->suppress_errors($prevSuppress);
            }
            if ($hasLastError && $columnLookupFailed) {
                // Lỗi tra cột là lỗi dự kiến (schema cũ) → không để rò sang caller.
                $wpdb->last_error = $savedError;
            }
        }

        // Cột đã được backfill từ draft_payload (SchemaManager) và tra cứu cột chạy được →
        // không cần quét LIKE toàn bảng (mỗi dòng danh sách báo giá / mỗi lượt xem public gọi hàm này).
        if (!$columnLookupFailed && self::bookingQuoteBackfillDone()) {
            return null;
        }

        // 2. Fallback cho đơn nháp/lịch sử lưu quote_id trong draft_payload JSON
        //    (chỉ khi cột lỗi/thiếu hoặc backfill chưa xong).
        $likeQuoteId = '%"quote_id":' . $quoteId . '%';
        $likeBqId    = '%"booking_quote_id":' . $quoteId . '%';
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$this->table()}
                  WHERE status <> %s
                    AND draft_payload IS NOT NULL
                    AND (draft_payload LIKE %s OR draft_payload LIKE %s)
                  ORDER BY id ASC",
                'cancelled',
                $likeQuoteId,
                $likeBqId
            ),
            ARRAY_A
        ) ?: [];

        foreach ($rows as $candidate) {
            $cid = (int) ($candidate['id'] ?? 0);
            if ($excludeOrderId !== null && $excludeOrderId > 0 && $cid === $excludeOrderId) {
                continue;
            }
            $cast    = $this->castRow($candidate);
            $metaQid = (int) ($cast['booking_quote_id'] ?? $cast['draft_payload']['booking_quote_id'] ?? $cast['draft_payload']['quote_id'] ?? 0);
            if ($metaQid === $quoteId) {
                return $cast;
            }
        }

        return null;
    }

    private static function bookingQuoteBackfillDone(): bool
    {
        return function_exists('get_option')
            && get_option(SchemaManager::ORDER_BOOKING_QUOTE_BACKFILL_OPTION) === 'done';
    }

    /**
     * Khoá dòng vie_booking_quote theo PK trong TX hiện tại (serialize tạo đơn/nháp cho cùng báo giá).
     *
     * @throws RepositoryException khi truy vấn khoá lỗi (vd lock wait timeout) — không âm thầm bỏ qua.
     */
    private function lockBookingQuoteRow(int $quoteId): void
    {
        global $wpdb;
        $wpdb->last_error = '';
        $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}vie_booking_quote WHERE id = %d FOR UPDATE",
            $quoteId
        ));
        if ((string) ($wpdb->last_error ?? '') !== '') {
            throw new RepositoryException('Booking quote lock failed');
        }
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

    public function findByIdempotencyKey(string $key): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table()} WHERE idempotency_key = %s LIMIT 1", $key),
            ARRAY_A
        );
        return $row !== null ? $this->castRow($row) : null;
    }

    /**
     * Compare-and-swap update: chỉ apply $patch khi `status` hiện tại trong DB
     * còn bằng $expectedStatus. Trả về true nếu update thành công, false nếu
     * status đã đổi (race).
     *
     * Áp dụng cho mọi state transition (confirm/complete/cancel/no_show) thay
     * thế pattern read-then-update truyền thống.
     *
     * $patch dùng fillable filter + cast giống AbstractRepository::update.
     */
    public function updateIfStatus(int $id, string $expectedStatus, array $patch): bool
    {
        global $wpdb;
        $fillable = $this->fillable();
        $safe = array_intersect_key($patch, array_flip($fillable));
        if ($safe === []) {
            return false;
        }
        $safe['updated_at'] = current_time('mysql');

        // Build SET clause với placeholders đúng kiểu cho mỗi cột.
        $setParts = [];
        $params   = [];
        foreach ($safe as $col => $val) {
            if ($val === null) {
                $setParts[] = "{$col} = NULL";
                continue;
            }
            $ph = is_int($val) ? '%d' : (is_float($val) ? '%f' : '%s');
            $setParts[] = "{$col} = {$ph}";
            $params[]   = $val;
        }
        $params[] = $id;
        $params[] = $expectedStatus;

        $sql = sprintf(
            "UPDATE %s SET %s WHERE id = %%d AND status = %%s",
            $this->table(),
            implode(', ', $setParts)
        );
        $prepared = $wpdb->prepare($sql, ...$params);
        $affected = $wpdb->query($prepared);
        if ($affected === false) {
            throw new \RuntimeException('Order CAS update failed: ' . $wpdb->last_error);
        }
        return (int) $affected === 1;
    }
}
