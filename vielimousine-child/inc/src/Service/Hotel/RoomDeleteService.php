<?php
declare(strict_types=1);

namespace Vie\Service\Hotel;

use Vie\Repository\ActivityLogRepository;
use Vie\Repository\RoomRepository;

/**
 * Cascade delete cho hạng phòng: dọn sạch bảng con theo thứ tự phụ thuộc
 * (`vie_room_price` → `vie_surcharge_price` → `vie_surcharge` → `vie_room`).
 *
 * - Chặn xóa nếu còn `vie_order_item` active thuộc đơn không hủy/no_show/draft.
 * - Tất cả thực thi trong 1 transaction; rollback nếu bất kỳ bước nào lỗi.
 */
final class RoomDeleteService
{
    public function __construct(
        private readonly RoomRepository $roomRepo,
        private readonly ActivityLogRepository $activityRepo,
    ) {
    }

    /**
     * @throws RoomInUseException khi còn đơn hoạt động tham chiếu hạng phòng.
     * @throws \RuntimeException khi SQL lỗi.
     */
    public function delete(int $roomId, int $actorUserId = 0): void
    {
        global $wpdb;

        $room = $this->roomRepo->find($roomId);
        if ($room === null) {
            return;
        }

        $active = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}vie_order_item oi
             INNER JOIN {$wpdb->prefix}vie_order o ON o.id = oi.order_id
             WHERE oi.room_id = %d
               AND o.status NOT IN ('cancelled', 'no_show', 'draft')
               AND oi.status = 'active'",
            $roomId
        ));
        if ($active > 0) {
            throw new RoomInUseException(sprintf(
                'Không thể xóa hạng phòng — còn %d đơn đang hoạt động tham chiếu.',
                $active
            ));
        }

        $wpdb->query('START TRANSACTION');
        try {
            // 1. room_price
            $this->execOrFail($wpdb->prepare(
                "DELETE FROM {$wpdb->prefix}vie_room_price WHERE room_id = %d",
                $roomId
            ));
            // 2. surcharge_price (qua surcharge thuộc room)
            $this->execOrFail($wpdb->prepare(
                "DELETE FROM {$wpdb->prefix}vie_surcharge_price
                 WHERE surcharge_id IN (SELECT id FROM {$wpdb->prefix}vie_surcharge WHERE room_id = %d)",
                $roomId
            ));
            // 3. surcharge
            $this->execOrFail($wpdb->prepare(
                "DELETE FROM {$wpdb->prefix}vie_surcharge WHERE room_id = %d",
                $roomId
            ));
            // 4. room
            $this->execOrFail($wpdb->prepare(
                "DELETE FROM {$wpdb->prefix}vie_room WHERE id = %d",
                $roomId
            ));

            $this->activityRepo->create([
                'actor_user_id' => $actorUserId,
                'entity_type'   => 'room',
                'entity_id'     => $roomId,
                'action'        => 'cascade_delete',
                'before_json'   => $room,
                'after_json'    => null,
            ]);

            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    private function execOrFail(string $sql): void
    {
        global $wpdb;
        $result = $wpdb->query($sql);
        if ($result === false) {
            throw new \RuntimeException('Room cascade DELETE failed: ' . $wpdb->last_error);
        }
    }
}
