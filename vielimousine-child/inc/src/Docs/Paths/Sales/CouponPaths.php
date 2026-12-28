<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Sales;

use Vie\Container;
use Vie\Docs\Crud;
use Vie\Docs\Entities\EntityCatalog;
use Vie\Docs\Operation;
use Vie\Docs\PathGroup;
use Vie\Docs\Schema;
use Vie\Repository\CouponRepository;
use Vie\Repository\CouponUsageRepository;
use Vie\Validation\Schemas\CouponBulkValidation;
use Vie\Validation\Schemas\CouponUsageValidation;
use Vie\Validation\Schemas\CouponValidation;

final class CouponPaths implements PathGroup
{
    private const CAP = 'vie_manage_coupons';

    public static function tag(): array
    {
        return ['coupons', 'Mã giảm giá', 'Tạo và quản lý mã giảm giá, xem lượt dùng. Để kiểm tra một mã khi đặt phòng, dùng POST /coupons/validate trong nhóm Công khai.'];
    }

    public static function operations(): array
    {
        $crud  = new Crud('/coupons', 'Coupon', 'Coupons', 'mã giảm giá', 'Mã giảm giá', 'Coupon', Container::get(CouponRepository::class), self::CAP, self::CAP);
        $usage = new Crud('/coupon-usage', 'CouponUsage', 'CouponUsages', 'lượt dùng mã giảm giá', 'Coupon Usage', 'CouponUsage', Container::get(CouponUsageRepository::class), self::CAP, self::CAP);
        $bulk  = ['created_count' => 1, 'requested_count' => 1, 'coupons' => [EntityCatalog::exampleWith('Coupon', ['code' => 'HE-A1B2C3D4', 'used_count' => 0])]];
        $schema = Schema::infer($bulk);
        $schema['properties']['coupons']['items'] = Schema::ref('Coupon');

        return [
            $crud->list(),
            $crud->show(),
            $crud->create(CouponValidation::createRules(), [
                'code' => 'HE2027', 'type' => 'percentage', 'value' => 10, 'min_order' => 1000000, 'max_discount' => 300000,
                'usage_limit' => 100, 'valid_from' => '2027-03-01', 'valid_to' => '2027-06-30', 'hotel_ids' => [12], 'booking_types' => ['room', 'combo'],
            ], 'Với type là percentage, value phải từ 1 đến 100.'),
            $crud->update(CouponValidation::updateRules(1), ['value' => 15, 'is_active' => true]),
            $crud->delete('Không thể hoàn tác. Nên tắt is_active nếu chỉ muốn ngừng dùng.', 'Bị từ chối khi mã đã được dùng.')
                ->fails(409, 'coupon_in_use', 'Không thể xóa mã giảm giá đã phát sinh đơn hàng — vui lòng chuyển sang trạng thái Vô hiệu.'),

            Operation::post('/coupons/bulk-generate', 'bulkGenerateCoupons', 'Tạo mã giảm giá hàng loạt', 'Sinh tối đa 500 mã ngẫu nhiên cùng một cấu hình. Mã gồm tiền tố, phần ngẫu nhiên và hậu tố, tổng cộng tối đa 50 ký tự.')
                ->cap(self::CAP)
                ->body(CouponBulkValidation::rules(), [
                    'quantity' => 1, 'prefix' => 'HE-', 'random_length' => 8,
                    'template' => ['type' => 'fixed', 'value' => 100000, 'usage_limit' => 1, 'valid_to' => '2027-06-30'],
                ])
                ->data($bulk, 201, $schema)
                ->fails(409, 'duplicate_entry', 'Một số mã giảm giá vừa sinh bị trùng lặp, vui lòng thử lại.')
                ->fails(422, 'validation_error', 'quantity là bắt buộc', 'quantity')
                ->fails(500, 'bulk_generate_failed', 'Không thể tạo mã giảm giá hàng loạt, vui lòng thử lại.'),

            $usage->list(),
            $usage->create(CouponUsageValidation::createRules(), ['coupon_id' => 21, 'order_id' => 1024, 'user_email' => 'khach@example.com', 'discount' => 270000],
                'Chỉ dùng khi cần bổ sung thủ công: tạo đơn có mã giảm giá đã tự ghi lượt dùng.'),
        ];
    }
}
