<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Sales;

use Vie\Container;
use Vie\Docs\Crud;
use Vie\Docs\PathGroup;
use Vie\Repository\CustomerRepository;
use Vie\Validation\Schemas\CustomerValidation;

final class CustomerPaths implements PathGroup
{
    public static function tag(): array
    {
        return ['customers', 'Khách hàng', 'Hồ sơ khách hàng và thông tin xuất hoá đơn. Dữ liệu cá nhân, chỉ truy cập khi thật sự cần.'];
    }

    public static function operations(): array
    {
        $cap  = 'vie_manage_customers';
        $crud = new Crud('/customers', 'Customer', 'Customers', 'khách hàng', 'Customer', 'Customer', Container::get(CustomerRepository::class), $cap, $cap);
        return [
            $crud->list(),
            $crud->show(),
            $crud->create(CustomerValidation::createRules(), [
                'phone' => '0900000002', 'name' => 'Nguyễn Văn Mẫu', 'email' => 'khach@example.com',
                'vat_company_name' => 'Công ty Mẫu', 'vat_tax_code' => '0000000000',
            ], 'Số điện thoại được chuẩn hóa và không được trùng.'),
            $crud->update(CustomerValidation::updateRules(1), ['name' => 'Nguyễn Văn Mẫu', 'note' => 'Ưu tiên phòng tầng cao']),
            $crud->delete('Xóa hẳn hồ sơ khách hàng, không thể hoàn tác.', 'Bị từ chối khi khách đã có đơn hàng.')
                ->fails(409, 'customer_in_use', 'Không thể xóa khách hàng đã có đơn hàng'),
        ];
    }
}
