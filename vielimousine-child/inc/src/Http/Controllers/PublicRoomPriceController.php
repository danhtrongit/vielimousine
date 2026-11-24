<?php
declare(strict_types=1);

namespace Vie\Http\Controllers;

use Vie\Container;
use Vie\Http\RateLimiter;
use Vie\Repository\RoomPriceRepository;
use Vie\Support\ResponseEnvelope;

final class PublicRoomPriceController
{
    private const MAX_RANGE_DAYS = 180;
    private const MAX_ROOMS      = 20;

    public static function index(\WP_REST_Request $request): \WP_REST_Response
    {
        if ($denied = RateLimiter::check('public_room_prices', 60, 60)) {
            return $denied;
        }

        $dateFrom     = trim((string) $request->get_param('date_from'));
        $dateTo       = trim((string) $request->get_param('date_to'));
        $roomIdsParam = $request->get_param('room_ids');
        $roomId       = (int) $request->get_param('room_id');

        if ($dateFrom === '' || $dateTo === '') {
            return ResponseEnvelope::error([
                ['code' => 'validation_error', 'field' => 'date_from', 'message' => 'date_from và date_to bắt buộc'],
            ], 422);
        }

        $fromDt = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateFrom);
        $toDt   = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateTo);
        if (
            $fromDt === false || $fromDt->format('Y-m-d') !== $dateFrom
            || $toDt === false || $toDt->format('Y-m-d') !== $dateTo
        ) {
            return ResponseEnvelope::error([
                ['code' => 'validation_error', 'field' => 'date_from', 'message' => 'Ngày không hợp lệ'],
            ], 422);
        }

        $fromTs = $fromDt->getTimestamp();
        $toTs   = $toDt->getTimestamp();
        if ($toTs < $fromTs) {
            return ResponseEnvelope::error([
                ['code' => 'invalid_date_range', 'field' => 'date_to', 'message' => 'date_to phải lớn hơn hoặc bằng date_from'],
            ], 422);
        }

        // Cap range to 180 days to prevent abuse on public endpoint.
        if (($toTs - $fromTs) / 86400 > self::MAX_RANGE_DAYS) {
            return ResponseEnvelope::error([
                ['code' => 'range_too_wide', 'field' => 'date_to', 'message' => 'Khoảng ngày tối đa 180 ngày'],
            ], 422);
        }

        $roomIds = [];
        if (is_array($roomIdsParam)) {
            $roomIds = array_map('intval', $roomIdsParam);
        } elseif (is_string($roomIdsParam) && $roomIdsParam !== '') {
            $roomIds = array_map('intval', explode(',', $roomIdsParam));
        }
        if ($roomId > 0) {
            $roomIds[] = $roomId;
        }
        $roomIds = array_values(array_unique(array_filter(
            $roomIds,
            static fn(int $id): bool => $id > 0
        )));

        if ($roomIds === []) {
            return ResponseEnvelope::error([
                ['code' => 'validation_error', 'field' => 'room_id', 'message' => 'Cần truyền room_id hoặc room_ids[]'],
            ], 422);
        }

        if (count($roomIds) > self::MAX_ROOMS) {
            return ResponseEnvelope::error([
                ['code' => 'too_many_rooms', 'field' => 'room_ids', 'message' => 'Tối đa 20 hạng phòng mỗi lần truy vấn'],
            ], 422);
        }

        // Verify rooms exist + active (avoid leaking inactive room/hotel data).
        global $wpdb;
        $tableRoom  = $wpdb->prefix . 'vie_room';
        $tableHotel = $wpdb->prefix . 'vie_hotel';
        $place      = implode(',', array_fill(0, count($roomIds), '%d'));
        $activeRows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT r.id, r.base_price, r.extra_adult_price
                 FROM {$tableRoom} r
                 INNER JOIN {$tableHotel} h ON h.id = r.hotel_id
                 WHERE r.id IN ({$place})
                   AND r.is_active = 1
                   AND h.is_active = 1",
                ...$roomIds
            ),
            ARRAY_A
        ) ?: [];

        $activeIds = array_map(static fn(array $r): int => (int) $r['id'], $activeRows);
        if ($activeIds === []) {
            return ResponseEnvelope::success([
                'prices'    => [],
                'rooms'     => [],
                'date_from' => $dateFrom,
                'date_to'   => $dateTo,
            ]);
        }

        $safetyLimit = count($activeIds) * (self::MAX_RANGE_DAYS + 1);
        $rows = Container::get(RoomPriceRepository::class)
            ->findActiveForRoomsInDateRange($activeIds, $dateFrom, $dateTo, $safetyLimit);

        // Room defaults so client can fallback for dates without entry.
        $rooms = array_map(static fn(array $r): array => [
            'id'                => (int) $r['id'],
            'base_price'        => (int) $r['base_price'],
            'extra_adult_price' => (int) $r['extra_adult_price'],
        ], $activeRows);

        return ResponseEnvelope::success([
            'prices'    => $rows,
            'rooms'     => $rooms,
            'date_from' => $dateFrom,
            'date_to'   => $dateTo,
        ]);
    }
}
