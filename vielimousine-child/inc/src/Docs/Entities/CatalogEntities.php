<?php
declare(strict_types=1);

namespace Vie\Docs\Entities;

/** Khách sạn, phòng, bảng giá, ảnh. Mỗi trường: [rule, ví dụ, mô tả riêng?]. */
final class CatalogEntities
{
    private const STAMPS = [
        'created_at' => ['datetime', '2027-01-05 09:00:00'],
        'updated_at' => ['datetime', '2027-02-10 14:20:00'],
    ];

    public static function all(): array
    {
        return [
            'Hotel' => ['Khách sạn.', [
                'id'                           => ['int', 12],
                'post_id'                      => ['int', 345],
                'name'                         => ['string', 'Khách sạn Biển Xanh'],
                'slug'                         => ['string', 'khach-san-bien-xanh'],
                'description'                  => ['nullable|string', 'Khách sạn gần biển, có hồ bơi.'],
                'address'                      => ['nullable|string', '01 Đường Mẫu, Phường Mẫu'],
                'city'                         => ['nullable|string', 'Vũng Tàu'],
                'contact_phone'                => ['nullable|string', '0900000001'],
                'contact_email'                => ['nullable|string', 'khachsan@example.com'],
                'star_rating'                  => ['nullable|int', 4],
                'breakfast_type'               => ['string|in:buffet,breakfast', 'buffet'],
                'default_checkin'              => ['string', '14:00:00'],
                'default_checkout'             => ['string', '12:00:00'],
                'default_ticket_price'         => ['float', 350000],
                'ticket_free_children_count'   => ['int', 1],
                'ticket_free_children_max_age' => ['int', 5],
                'pricing_policy'               => ['nullable|array', ['text' => 'Giá đã gồm ăn sáng.']],
                'cancellation_policy'          => ['nullable|array', ['text' => 'Miễn phí hủy trước 48 giờ.']],
                'thumbnail_id'                 => ['nullable|int', 501],
                'gallery'                      => ['nullable|array', [501, 502]],
                'is_active'                    => ['bool', true],
                'sort_order'                   => ['int', 0],
            ] + self::STAMPS],
            'Room' => ['Loại phòng.', self::room()],
            'RoomWithThumbnail' => ['Loại phòng kèm đường dẫn ảnh đại diện.', self::room() + [
                'thumbnail_url' => ['nullable|string', 'https://example.com/wp-content/uploads/phong-150x150.jpg'],
            ]],
            'RoomPrice' => ['Giá và quỹ phòng của một loại phòng trong một ngày.', [
                'id'                => ['int', 9001],
                'room_id'           => ['int', 34],
                'date'              => ['date', '2027-03-10'],
                'price'             => ['float', 1350000],
                'extra_adult_price' => ['float', 300000],
                'stock'             => ['int', 5],
                'is_active'         => ['bool', true],
                'source'            => ['string', 'manual', 'Cách nhập giá, ví dụ manual, weekday_rule, holiday_override, import.'],
            ] + self::STAMPS],
            'Surcharge' => ['Quy tắc phụ thu của một loại phòng.', [
                'id'              => ['int', 77],
                'room_id'         => ['int', 34],
                'guest_type'      => ['string|in:adult,child', 'child'],
                'label'           => ['string', 'Trẻ 6 đến 11 tuổi'],
                'age_from'        => ['int', 6],
                'age_to'          => ['int', 11],
                'child_index_min' => ['int', 1],
                'child_index_max' => ['nullable|int', 2],
                'amount'          => ['float', 200000],
                'is_free'         => ['bool', false],
                'sort_order'      => ['int', 0],
                'is_active'       => ['bool', true],
            ] + self::STAMPS],
            'SurchargePrice' => ['Mức phụ thu riêng cho một ngày.', [
                'id'           => ['int', 8101],
                'surcharge_id' => ['int', 77],
                'date'         => ['date', '2027-03-10'],
                'amount'       => ['float', 250000],
                'is_active'    => ['bool', true],
            ] + self::STAMPS],
            'TicketPrice' => ['Giá vé xe đi kèm khách sạn trong một ngày.', [
                'id'           => ['int', 7201],
                'hotel_id'     => ['int', 12],
                'route_id'     => ['int', 0],
                'date'         => ['date', '2027-03-10'],
                'ticket_price' => ['float', 380000],
                'is_active'    => ['bool', true],
            ] + self::STAMPS],
            'Media' => ['Ảnh trong thư viện.', self::media()],
            'MediaDetail' => ['Ảnh kèm nơi đang dùng.', self::media() + [
                'used_in' => ['list:object', [['type' => 'hotel', 'id' => 12, 'name' => 'Khách sạn Biển Xanh']]],
            ]],
        ];
    }

    private static function room(): array
    {
        return [
            'id'                    => ['int', 34],
            'hotel_id'              => ['int', 12],
            'name'                  => ['string', 'Phòng Deluxe hướng biển'],
            'description'           => ['nullable|string', 'Phòng rộng, có ban công.'],
            'included_adults'       => ['int', 2],
            'max_adults'            => ['int', 3],
            'max_children'          => ['int', 2],
            'base_price'            => ['float', 1200000],
            'extra_adult_price'     => ['float', 300000],
            'free_children_count'   => ['int', 1],
            'free_children_max_age' => ['int', 5],
            'area'                  => ['nullable|int', 32],
            'bed_type'              => ['nullable|string', 'double'],
            'bed_count'             => ['nullable|int', 1],
            'view'                  => ['nullable|string', 'biển'],
            'floor'                 => ['nullable|string', '5'],
            'amenities'             => ['nullable|array', ['wifi', 'tv', 'minibar']],
            'thumbnail_id'          => ['nullable|int', 510],
            'gallery'               => ['nullable|array', [510, 511]],
            'is_active'             => ['bool', true],
            'sort_order'            => ['int', 1],
        ] + self::STAMPS;
    }

    private static function media(): array
    {
        $url = 'https://example.com/wp-content/uploads/phong';
        return [
            'id'         => ['int', 510],
            'title'      => ['string', 'Phòng Deluxe'],
            'alt'        => ['string', 'Giường đôi nhìn ra biển'],
            'caption'    => ['string', ''],
            'mime'       => ['string', 'image/jpeg'],
            'filesize'   => ['int', 248000],
            'width'      => ['int', 1600],
            'height'     => ['int', 1067],
            'url'        => ['string', $url . '.jpg'],
            'sizes'      => ['object', [
                'thumbnail' => ['url' => $url . '-150x150.jpg', 'width' => 150, 'height' => 150],
                'full'      => ['url' => $url . '.jpg', 'width' => 1600, 'height' => 1067],
            ]],
            'created_at' => ['datetime', '2027-01-05 02:00:00', 'Thời điểm tải lên (giờ UTC).'],
        ];
    }
}
