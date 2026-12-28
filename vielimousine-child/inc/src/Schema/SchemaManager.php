<?php
declare(strict_types=1);

namespace Vie\Schema;

final class SchemaManager
{
    private static bool $ran = false;

    /** Options tracking installed schema versions and one-shot migrations. */
    public const MIGRATION_OPTIONS = [
        'vie_schema_versions',
        'vie_drop_product_code_v1',
        'vie_backfill_customer_booking_count_v1',
        'vie_order_draft_columns_v1',
        'vie_booking_quote_customer_id_v1',
        'vie_order_booking_quote_id_v1',
        self::ORDER_BOOKING_QUOTE_BACKFILL_OPTION,
        'vie_normalize_phones_v1',
    ];

    /**
     * One-shot flag: vie_order.booking_quote_id has been backfilled from draft_payload.
     * OrderRepository::findActiveByBookingQuoteId skips its draft_payload LIKE scan once it is 'done'.
     */
    public const ORDER_BOOKING_QUOTE_BACKFILL_OPTION = 'vie_order_booking_quote_id_backfill_v1';

    private const ORDER_BOOKING_QUOTE_BACKFILL_BATCH = 500;

    public static function reset(): void
    {
        self::$ran = false;
    }

    private const SCHEMAS = [
        'vie_hotel'           => HotelSchema::class,
        'vie_room'            => RoomSchema::class,
        'vie_room_price'      => RoomPriceSchema::class,
        'vie_surcharge'       => SurchargeSchema::class,
        'vie_surcharge_price' => SurchargePriceSchema::class,
        'vie_ticket_price'    => TicketPriceSchema::class,
        'vie_customer'        => CustomerSchema::class,
        'vie_order'           => OrderSchema::class,
        'vie_order_item'      => OrderItemSchema::class,
        'vie_payment_log'     => PaymentLogSchema::class,
        'vie_coupon'          => CouponSchema::class,
        'vie_coupon_usage'    => CouponUsageSchema::class,
        'vie_token'           => TokenSchema::class,
        'vie_api_key'         => ApiKeySchema::class,
        'vie_activity_log'    => ActivityLogSchema::class,
        'vie_quote_inquiry'   => QuoteInquirySchema::class,
        'vie_booking_quote'   => BookingQuoteSchema::class,
        'vie_booking_quote_payment' => BookingQuotePaymentSchema::class,
        'vie_sepay_webhook_event' => SepayWebhookEventSchema::class,
    ];

    /** A schema may create more than the table used as its version key. */
    private const COMPANION_TABLES = [
        'vie_booking_quote_payment' => ['vie_booking_quote_payment_receipt'],
    ];

    public static function install(): void
    {
        if (self::$ran) {
            return;
        }
        global $wpdb;

        /** @var array<string, string> $stored */
        $stored  = get_option('vie_schema_versions', []);
        $stored = is_array($stored) ? $stored : [];
        $original = $stored;
        $failed = false;

        try {
            // One inventory query per request also repairs databases restored
            // with a version option but without all of their feature tables.
            $tables = self::existingTables($wpdb);
        } catch (\Throwable $e) {
            error_log('[vie] Cannot inspect schema tables: ' . $e->getMessage());
            return;
        }

        foreach (self::SCHEMAS as $table => $class) {
            $version = $class::VERSION;
            $required = array_merge([$table], self::COMPANION_TABLES[$table] ?? []);

            if (($stored[$table] ?? '') === $version && self::hasTables($wpdb, $tables, $required)) {
                continue;
            }

            // A failed dbDelta must not print SQL into REST output or be
            // permanently marked as installed. Keep diagnostics in the log.
            $previousSuppression = $wpdb->suppress_errors(true);
            try {
                if (!function_exists('dbDelta')) {
                    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
                }

                $class::install($wpdb);
                $installError = (string) $wpdb->last_error;
                $tables = self::existingTables($wpdb);
                if ($installError !== '' || !self::hasTables($wpdb, $tables, $required)) {
                    throw new \RuntimeException($installError !== '' ? $installError : 'Required table is still missing');
                }
                $stored[$table] = $version;
            } catch (\Throwable $e) {
                $failed = true;
                unset($stored[$table]);
                error_log('[vie] Schema installation failed for ' . $table . ': ' . $e->getMessage());
            } finally {
                $wpdb->suppress_errors($previousSuppression);
            }
        }

        if ($stored !== $original) {
            update_option('vie_schema_versions', $stored, false);
        }

        if ($failed) {
            return;
        }

        self::dropProductCode();
        self::backfillCustomerBookingCount();
        self::migrateOrderDraftColumns();
        self::migrateBookingQuoteCustomerId();
        self::migrateOrderBookingQuoteId();
        self::backfillOrderBookingQuoteId();
        self::normalizeLegacyPhones();
        self::$ran = true;
    }

    /** @return array<string,true> */
    private static function existingTables(\wpdb $wpdb): array
    {
        $names = $wpdb->get_col($wpdb->prepare(
            'SHOW TABLES LIKE %s',
            $wpdb->esc_like($wpdb->prefix . 'vie_') . '%',
        ));
        if (!is_array($names) || (string) $wpdb->last_error !== '') {
            throw new \RuntimeException('Could not read schema table inventory');
        }
        return array_fill_keys($names, true);
    }

    private static function hasTables(\wpdb $wpdb, array $tables, array $required): bool
    {
        foreach ($required as $table) {
            if (!isset($tables[$wpdb->prefix . $table])) {
                return false;
            }
        }
        return true;
    }

    /**
     * One-shot backfill: recompute booking_count cho mọi customer từ vie_order.
     * Sau khi vá bug counter (Phase 14), data cũ vẫn = 0 nên cần chạy lại.
     */
    private static function backfillCustomerBookingCount(): void
    {
        if (get_option('vie_backfill_customer_booking_count_v1') === 'done') {
            return;
        }
        try {
            \Vie\Container::get(\Vie\Repository\CustomerRepository::class)
                ->recomputeAllBookingCounts();
            update_option('vie_backfill_customer_booking_count_v1', 'done', false);
        } catch (\Throwable $e) {
            error_log('[vie] backfill booking_count failed: ' . $e->getMessage());
        }
    }

    /**
     * One-shot migration: xóa hoàn toàn dấu vết ProductCode khỏi DB.
     */
    private static function dropProductCode(): void
    {
        if (get_option('vie_drop_product_code_v1') === 'done') {
            return;
        }
        global $wpdb;

        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}vie_product_code");

        $orderItem = $wpdb->prefix . 'vie_order_item';
        $cols = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s
                    AND COLUMN_NAME IN ('product_code','product_code_id')",
                DB_NAME,
                $orderItem
            )
        );
        foreach ($cols as $col) {
            $wpdb->query("ALTER TABLE {$orderItem} DROP COLUMN `{$col}`");
        }

        $idx = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT INDEX_NAME FROM information_schema.STATISTICS
                  WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s
                    AND INDEX_NAME = 'idx_product_code' LIMIT 1",
                DB_NAME,
                $orderItem
            )
        );
        if ($idx) {
            $wpdb->query("ALTER TABLE {$orderItem} DROP INDEX idx_product_code");
        }

        // Cũng xóa khỏi version-map nếu còn lưu
        $versions = get_option('vie_schema_versions', []);
        if (is_array($versions) && isset($versions['vie_product_code'])) {
            unset($versions['vie_product_code']);
            update_option('vie_schema_versions', $versions, false);
        }

        update_option('vie_drop_product_code_v1', 'done', false);
    }

    /**
     * One-shot migration: thêm cột draft_payload + nới NOT NULL cho các cột
     * phục vụ đơn nháp dở dang (code/customer_id/checkin/checkout/nights).
     * dbDelta không đáng tin khi đổi NULL-ability → dùng ALTER tường minh, idempotent.
     */
    private static function migrateOrderDraftColumns(): void
    {
        if (get_option('vie_order_draft_columns_v1') === 'done') {
            return;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'vie_order';

        $hasDraftPayload = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'draft_payload'",
            DB_NAME,
            $table
        ));
        if ($hasDraftPayload === 0) {
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN draft_payload LONGTEXT DEFAULT NULL AFTER user_agent");
        }

        $wpdb->query("ALTER TABLE {$table} MODIFY code VARCHAR(20) DEFAULT NULL");
        $wpdb->query("ALTER TABLE {$table} MODIFY customer_id BIGINT UNSIGNED DEFAULT NULL");
        $wpdb->query("ALTER TABLE {$table} MODIFY checkin DATE DEFAULT NULL");
        $wpdb->query("ALTER TABLE {$table} MODIFY checkout DATE DEFAULT NULL");
        $wpdb->query("ALTER TABLE {$table} MODIFY nights TINYINT UNSIGNED DEFAULT NULL");

        update_option('vie_order_draft_columns_v1', 'done', false);
    }

    /** Add the optional canonical customer link to legacy quote tables. */
    private static function migrateBookingQuoteCustomerId(): void
    {
        if (get_option('vie_booking_quote_customer_id_v1') === 'done') {
            return;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'vie_booking_quote';
        $hasColumn = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'customer_id'",
            DB_NAME,
            $table
        ));
        if ($hasColumn === 0) {
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN customer_id BIGINT UNSIGNED DEFAULT NULL AFTER sales_user_id");
        }
        $hasIndex = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND INDEX_NAME = 'idx_customer_id'",
            DB_NAME,
            $table
        ));
        if ($hasIndex === 0) {
            $wpdb->query("ALTER TABLE {$table} ADD KEY idx_customer_id (customer_id)");
        }
        update_option('vie_booking_quote_customer_id_v1', 'done', false);
    }

    /** Add optional booking_quote_id reference column + index to legacy vie_order tables. */
    private static function migrateOrderBookingQuoteId(): void
    {
        if (get_option('vie_order_booking_quote_id_v1') === 'done') {
            return;
        }
        global $wpdb;
        if (!is_object($wpdb) || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'query')) {
            return;
        }
        $dbName = defined('DB_NAME') ? DB_NAME : '';
        $table  = $wpdb->prefix . 'vie_order';

        $hasColumn = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'booking_quote_id'",
            $dbName,
            $table
        ));
        if ($hasColumn === 0) {
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN booking_quote_id BIGINT UNSIGNED DEFAULT NULL AFTER coupon_code");
        }

        $hasIndex = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND INDEX_NAME = 'idx_booking_quote_id'",
            $dbName,
            $table
        ));
        if ($hasIndex === 0) {
            $wpdb->query("ALTER TABLE {$table} ADD KEY idx_booking_quote_id (booking_quote_id)");
        }

        update_option('vie_order_booking_quote_id_v1', 'done', false);
    }

    /**
     * One-shot batched backfill: copy the quote link of legacy orders/drafts that only carry it in
     * draft_payload (`booking_quote_id` or `quote_id`) into the indexed booking_quote_id column.
     * JSON is parsed in PHP (no JSON SQL functions). Keyset pagination by id; rows without a valid
     * link stay NULL and are skipped. Any query error leaves the flag unset so the next request retries,
     * and until the flag is 'done' OrderRepository keeps its draft_payload LIKE fallback.
     */
    private static function backfillOrderBookingQuoteId(): void
    {
        if (get_option(self::ORDER_BOOKING_QUOTE_BACKFILL_OPTION) === 'done') {
            return;
        }
        // The column must exist first (added by migrateOrderBookingQuoteId).
        if (get_option('vie_order_booking_quote_id_v1') !== 'done') {
            return;
        }
        global $wpdb;
        if (!is_object($wpdb)
            || !method_exists($wpdb, 'get_results')
            || !method_exists($wpdb, 'query')
            || !method_exists($wpdb, 'prepare')
        ) {
            return;
        }

        $table       = $wpdb->prefix . 'vie_order';
        $outputMode  = defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A';
        $batch       = self::ORDER_BOOKING_QUOTE_BACKFILL_BATCH;
        $hasSuppress = method_exists($wpdb, 'suppress_errors');
        $previous    = $hasSuppress ? $wpdb->suppress_errors(true) : false;

        try {
            $lastId = 0;
            do {
                $wpdb->last_error = '';
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT id, draft_payload FROM {$table}
                      WHERE booking_quote_id IS NULL AND id > %d
                        AND draft_payload LIKE %s
                      ORDER BY id ASC LIMIT %d",
                    $lastId,
                    '%quote_id%',
                    $batch
                ), $outputMode);
                if (!is_array($rows) || (string) ($wpdb->last_error ?? '') !== '') {
                    throw new \RuntimeException((string) (($wpdb->last_error ?? '') ?: 'select failed'));
                }

                $batchStart = $lastId;
                foreach ($rows as $row) {
                    $id = (int) ($row['id'] ?? 0);
                    if ($id > $lastId) {
                        $lastId = $id;
                    }
                    $quoteId = self::draftPayloadQuoteId($row['draft_payload'] ?? null);
                    if ($id <= 0 || $quoteId === null) {
                        continue;
                    }
                    $wpdb->last_error = '';
                    $updated = $wpdb->query($wpdb->prepare(
                        "UPDATE {$table} SET booking_quote_id = %d WHERE id = %d AND booking_quote_id IS NULL",
                        $quoteId,
                        $id
                    ));
                    if ($updated === false || (string) ($wpdb->last_error ?? '') !== '') {
                        throw new \RuntimeException(sprintf(
                            'update of order #%d failed: %s',
                            $id,
                            (string) (($wpdb->last_error ?? '') ?: 'unknown error')
                        ));
                    }
                }
                if ($rows !== [] && $lastId <= $batchStart) {
                    throw new \RuntimeException('keyset pagination did not advance');
                }
            } while (count($rows) === $batch);

            update_option(self::ORDER_BOOKING_QUOTE_BACKFILL_OPTION, 'done', false);
        } catch (\Throwable $e) {
            error_log('[vie] backfill vie_order.booking_quote_id failed: ' . $e->getMessage());
        } finally {
            if ($hasSuppress) {
                $wpdb->suppress_errors($previous);
            }
        }
    }

    /** Positive quote id stored at the top level of a draft_payload JSON, else null. */
    private static function draftPayloadQuoteId(mixed $raw): ?int
    {
        $payload = is_string($raw) && $raw !== '' ? json_decode($raw, true) : $raw;
        if (!is_array($payload)) {
            return null;
        }
        foreach (['booking_quote_id', 'quote_id'] as $key) {
            $value = $payload[$key] ?? null;
            if (is_int($value) && $value > 0) {
                return $value;
            }
            if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
                return (int) $value;
            }
        }
        return null;
    }

    /**
     * One-shot idempotent migration: chuẩn hoá SĐT cũ (84xxx / +84xxx / có khoảng trắng)
     * trong `vie_customer.phone` và `vie_order.customer_phone` về dạng chuẩn (0xxx).
     * Không tự gộp bản ghi trùng: nếu SĐT chuẩn hoá trùng với một khách hàng khác đã có,
     * giữ nguyên bản ghi và ghi log để quản trị viên xử lý thủ công.
     */
    private static function normalizeLegacyPhones(): void
    {
        if (get_option('vie_normalize_phones_v1') === 'done') {
            return;
        }
        global $wpdb;
        if (!is_object($wpdb) || !method_exists($wpdb, 'get_results') || !method_exists($wpdb, 'query')) {
            return;
        }

        $outputMode = defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A';

        try {
            $customerTable = $wpdb->prefix . 'vie_customer';
            $customers = $wpdb->get_results("SELECT id, phone FROM {$customerTable} ORDER BY id ASC", $outputMode);
            if (!is_array($customers) && (string) ($wpdb->last_error ?? '') !== '') {
                throw new \RuntimeException((string) $wpdb->last_error);
            }

            $occupied = [];
            foreach ($customers ?: [] as $row) {
                $raw = (string) ($row['phone'] ?? '');
                if ($raw !== '' && !isset($occupied[$raw])) {
                    $occupied[$raw] = (int) $row['id'];
                }
            }

            foreach ($customers ?: [] as $row) {
                $id   = (int) ($row['id'] ?? 0);
                $raw  = (string) ($row['phone'] ?? '');
                $norm = \Vie\Repository\CustomerRepository::normalizePhone($raw);

                if ($id <= 0 || $raw === '' || $norm === '' || $norm === $raw) {
                    continue;
                }

                if (isset($occupied[$norm]) && $occupied[$norm] !== $id) {
                    error_log(sprintf(
                        '[vie] Duplicate normalized customer phone skipped (no auto-merge): customer #%d (%s -> %s) conflicts with customer #%d',
                        $id,
                        $raw,
                        $norm,
                        $occupied[$norm]
                    ));
                    continue;
                }

                $updated = $wpdb->query($wpdb->prepare(
                    "UPDATE {$customerTable} SET phone = %s WHERE id = %d",
                    $norm,
                    $id
                ));
                if ($updated === false) {
                    error_log(sprintf(
                        '[vie] Failed to normalize customer #%d phone (%s -> %s): %s',
                        $id,
                        $raw,
                        $norm,
                        (string) ($wpdb->last_error ?? 'unknown error')
                    ));
                    continue;
                }

                if (($occupied[$raw] ?? null) === $id) {
                    unset($occupied[$raw]);
                }
                $occupied[$norm] = $id;
            }

            $orderTable = $wpdb->prefix . 'vie_order';
            // Only rows that can differ from canonical form (avoid loading every order on large tables).
            $orders = $wpdb->get_results(
                "SELECT id, customer_phone FROM {$orderTable}
                  WHERE customer_phone LIKE '+%' OR customer_phone LIKE '84%' OR customer_phone LIKE '% %'
                     OR customer_phone LIKE '%-%' OR customer_phone LIKE '%.%' OR customer_phone LIKE '%(%'
                  ORDER BY id ASC",
                $outputMode
            );
            if (!is_array($orders) && (string) ($wpdb->last_error ?? '') !== '') {
                throw new \RuntimeException((string) $wpdb->last_error);
            }

            foreach ($orders ?: [] as $row) {
                $id  = (int) ($row['id'] ?? 0);
                $raw = (string) ($row['customer_phone'] ?? '');
                if ($id <= 0 || $raw === '') {
                    continue;
                }
                $norm = \Vie\Repository\CustomerRepository::normalizePhone($raw);
                if ($norm === '' || $norm === $raw) {
                    continue;
                }
                $updated = $wpdb->query($wpdb->prepare(
                    "UPDATE {$orderTable} SET customer_phone = %s WHERE id = %d",
                    $norm,
                    $id
                ));
                if ($updated === false) {
                    error_log(sprintf(
                        '[vie] Failed to normalize order #%d customer_phone (%s -> %s): %s',
                        $id,
                        $raw,
                        $norm,
                        (string) ($wpdb->last_error ?? 'unknown error')
                    ));
                }
            }

            update_option('vie_normalize_phones_v1', 'done', false);
        } catch (\Throwable $e) {
            error_log('[vie] normalizeLegacyPhones failed: ' . $e->getMessage());
        }
    }
}
