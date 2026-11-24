<?php
declare(strict_types=1);

namespace Vie\Cron;

use Vie\Container;
use Vie\Repository\ActivityLogRepository;
use Vie\Repository\CustomerRepository;
use Vie\Repository\OrderItemRepository;
use Vie\Repository\OrderRepository;
use Vie\Service\Coupon\CouponService;
use Vie\Service\HookRegistry;

final class NoShowSweep
{
    private const BATCH_LIMIT = 500;

    public static function run(): void
    {
        global $wpdb;
        $table      = $wpdb->prefix . 'vie_order';
        $tablePrice = $wpdb->prefix . 'vie_room_price';

        // Dùng WP timezone thay vì DB CURDATE() để biên ngày khớp với cảm nhận
        // của khách (site Asia/Ho_Chi_Minh, DB có thể chạy UTC).
        $today = wp_date('Y-m-d');

        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT id FROM {$table}
                 WHERE status = %s
                   AND checkin < %s
                   AND paid_amount = 0
                   AND payment_status <> %s
                   AND total > 0
                 ORDER BY id ASC
                 LIMIT %d",
                'pending',
                $today,
                'paid',
                self::BATCH_LIMIT
            )
        );

        if (!is_array($ids) || $ids === []) {
            return;
        }

        $orderRepo    = Container::get(OrderRepository::class);
        $itemRepo     = Container::get(OrderItemRepository::class);
        $customerRepo = Container::get(CustomerRepository::class);
        $logRepo      = Container::get(ActivityLogRepository::class);

        foreach ($ids as $idRaw) {
            $id = (int) $idRaw;

            $wpdb->query('START TRANSACTION');
            try {
                // Compare-and-swap: UPDATE chỉ thành công khi status vẫn là 'pending'
                // và đơn chưa thanh toán / không phải đơn 0đ.
                $affected = $wpdb->query($wpdb->prepare(
                    "UPDATE {$table}
                        SET status = %s, updated_at = %s
                      WHERE id = %d
                        AND status = %s
                        AND paid_amount = 0
                        AND payment_status <> %s
                        AND total > 0",
                    'no_show',
                    current_time('mysql'),
                    $id,
                    'pending',
                    'paid'
                ));
                if ((int) $affected !== 1) {
                    $wpdb->query('ROLLBACK');
                    continue;
                }

                $after = $orderRepo->find($id);
                $items = $itemRepo->all(['order_id' => $id, 'per_page' => 100])['data'] ?? [];

                foreach ($items as $item) {
                    if (($item['status'] ?? 'active') !== 'active') {
                        continue;
                    }
                    $snapshot       = is_array($item['pricing_snapshot'] ?? null) ? $item['pricing_snapshot'] : [];
                    $roomsAllocated = max(1, (int) ($snapshot['num_rooms'] ?? $item['quantity'] ?? 1));
                    $nights         = self::futureNights(
                        (string) ($item['checkin'] ?? ''),
                        (string) ($item['checkout'] ?? ''),
                        $today
                    );
                    if ($nights !== []) {
                        $placeholders = implode(',', array_fill(0, count($nights), '%s'));
                        $params       = array_merge([$roomsAllocated, (int) $item['room_id']], $nights);
                        $wpdb->query($wpdb->prepare(
                            "UPDATE {$tablePrice} SET stock = stock + %d WHERE room_id = %d AND date IN ({$placeholders})",
                            ...$params
                        ));
                    }

                    $itemRepo->update((int) $item['id'], [
                        'status' => 'no_show',
                    ]);
                }

                // Giải phóng lượt dùng coupon đúng 1 lần (ORD-9)
                if (!empty($after['coupon_id'])) {
                    Container::get(CouponService::class)->releaseUsage($id);
                }

                if (!empty($after['customer_id'])) {
                    $customerRepo->recomputeBookingCount((int) $after['customer_id']);
                }

                $wpdb->query('COMMIT');
            } catch (\Throwable $e) {
                $wpdb->query('ROLLBACK');
                error_log(sprintf('[vie] NoShowSweep failed for order #%d: %s', $id, $e->getMessage()));
                continue;
            }

            try {
                $logRepo->create([
                    'actor_user_id' => 0,
                    'entity_type'   => 'order',
                    'entity_id'     => $id,
                    'action'        => 'no_show_sweep',
                    'before_json'   => ['status' => 'pending'],
                    'after_json'    => ['status' => 'no_show'],
                    'ip'            => null,
                    'user_agent'    => 'cron:vie_no_show_sweep',
                ]);
            } catch (\Throwable) {
                // ignore log failure
            }

            try {
                do_action(HookRegistry::ORDER_NO_SHOW, $id, $after);
            } catch (\Throwable $e) {
                error_log(sprintf('[vie] NoShowSweep hook failed for order #%d: %s', $id, $e->getMessage()));
            }
        }
    }

    /**
     * @return string[] dates in [checkin, checkout) where date >= $today
     */
    private static function futureNights(string $checkin, string $checkout, string $today): array
    {
        if ($checkin === '' || $checkout === '') {
            return [];
        }
        try {
            $cursor = new \DateTimeImmutable($checkin);
            $end    = new \DateTimeImmutable($checkout);
        } catch (\Throwable) {
            return [];
        }
        $dates = [];
        while ($cursor < $end) {
            $d = $cursor->format('Y-m-d');
            if ($d >= $today) {
                $dates[] = $d;
            }
            $cursor = $cursor->modify('+1 day');
        }
        return $dates;
    }
}
