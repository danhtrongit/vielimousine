<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Catalog;

use Vie\Container;
use Vie\Docs\Crud;
use Vie\Docs\PathGroup;
use Vie\Repository\HotelRepository;
use Vie\Validation\Schemas\HotelValidation;

final class HotelPaths implements PathGroup
{
    public static function tag(): array
    {
        return ['hotels', 'Khách sạn', 'Thông tin khách sạn: địa chỉ, giờ nhận và trả phòng, chính sách, ảnh.'];
    }

    public static function operations(): array
    {
        $crud = new Crud('/hotels', 'Hotel', 'Hotels', 'khách sạn', 'Hotel', 'Hotel', Container::get(HotelRepository::class), 'vie_manage_inventory', 'vie_manage_inventory');
        return [
            $crud->list(),
            $crud->show(),
            $crud->create(HotelValidation::createRules(), [
                'name' => 'Khách sạn Biển Xanh', 'address' => '01 Đường Mẫu, Phường Mẫu', 'city' => 'Vũng Tàu', 'contact_phone' => '0900000001',
                'contact_email' => 'khachsan@example.com', 'star_rating' => 4, 'breakfast_type' => 'buffet', 'default_checkin' => '14:00', 'default_checkout' => '12:00',
                'pricing_policy' => ['text' => 'Giá đã gồm ăn sáng.'], 'is_active' => true,
            ], 'Các trường giá bị bỏ qua khi không có quyền quản lý bảng giá.'),
            $crud->update(HotelValidation::updateRules(1), ['city' => 'Đà Lạt', 'star_rating' => 5], 'Các trường giá bị bỏ qua khi không có quyền quản lý bảng giá.'),
            $crud->delete('Xóa luôn các loại phòng, giá và phụ thu của khách sạn, không thể hoàn tác.', 'Bị từ chối khi còn đơn đang hoạt động.')
                ->fails(409, 'hotel_in_use', 'Không thể xóa khách sạn — còn 2 đơn đang hoạt động tham chiếu.'),
        ];
    }
}
