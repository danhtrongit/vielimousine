<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Catalog;

use Vie\Container;
use Vie\Docs\Crud;
use Vie\Docs\PathGroup;
use Vie\Repository\RoomRepository;
use Vie\Validation\Schemas\RoomValidation;

final class RoomPaths implements PathGroup
{
    public static function tag(): array
    {
        return ['rooms', 'Loại phòng', 'Loại phòng của khách sạn: sức chứa, giá cơ bản, tiện nghi, ảnh.'];
    }

    public static function operations(): array
    {
        $crud = new Crud('/rooms', 'Room', 'Rooms', 'loại phòng', 'Room', 'Room', Container::get(RoomRepository::class), 'vie_manage_inventory', 'vie_manage_inventory');
        return [
            $crud->list(entity: 'RoomWithThumbnail'),
            $crud->show(entity: 'RoomWithThumbnail'),
            $crud->create(RoomValidation::createRules(), [
                'hotel_id' => 12, 'name' => 'Phòng Deluxe hướng biển', 'included_adults' => 2, 'max_adults' => 3, 'max_children' => 2,
                'base_price' => 1200000, 'extra_adult_price' => 300000, 'free_children_count' => 1, 'free_children_max_age' => 5,
                'area' => 32, 'bed_type' => 'double', 'bed_count' => 1, 'amenities' => ['wifi', 'tv'],
            ], 'Không có quyền quản lý bảng giá thì vẫn phải gửi các trường giá nhưng giá trị được đặt về 0.'),
            $crud->update(RoomValidation::updateRules(1), ['name' => 'Phòng Deluxe ban công', 'max_children' => 1], 'Các trường giá bị bỏ qua khi không có quyền quản lý bảng giá.'),
            $crud->delete('Xóa luôn giá và phụ thu của loại phòng, không thể hoàn tác.', 'Bị từ chối khi còn đơn đang hoạt động.')
                ->fails(409, 'room_in_use', 'Không thể xóa hạng phòng — còn 1 đơn đang hoạt động tham chiếu.'),
        ];
    }
}
