<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Sales;

use Vie\Docs\Operation;
use Vie\Docs\PathGroup;
use Vie\Docs\Schema;

final class ReportPaths implements PathGroup
{
    public static function tag(): array
    {
        return ['reports', 'Báo cáo', 'Doanh thu theo khách sạn và dữ liệu chi tiết đơn hàng để đối soát. Giá vốn và lợi nhuận chỉ xuất hiện khi có thêm quyền quản lý bảng giá.'];
    }

    public static function operations(): array
    {
        $hotel = [
            'hotel_id' => 12, 'hotel_name' => 'Khách sạn Biển Xanh', 'orders' => 23, 'revenue' => 45000000,
            'revenue_gross' => 46000000, 'revenue_net' => 45000000, 'cost' => 32000000, 'profit' => 13000000,
        ];
        $row = [
            'order_id' => 1024, 'order_code' => 'VIE270301A1B2', 'order_created_at' => '2027-03-01 09:30:00', 'order_confirmed_at' => null,
            'customer_id' => 88, 'customer_name' => 'Nguyễn Văn Mẫu', 'customer_phone' => '0900000002', 'order_source' => 'website',
            'invoice_number' => '', 'voucher_code' => '', 'coupon_code' => '', 'item_index' => 0, 'is_first_item_of_order' => true,
            'order_total' => 2700000, 'order_paid' => 1000000, 'order_outstanding' => 1700000, 'order_discount' => 0,
            'customer_note' => '', 'internal_note' => '', 'sales_user_id' => 5, 'sales_name' => 'Nhân viên Mẫu',
            'item_id' => 2048, 'item_name' => 'Phòng Deluxe hướng biển', 'item_unit' => 'phòng', 'booking_type' => 'room', 'item_qty' => 1, 'item_nights' => 2,
            'item_checkin' => '2027-03-10', 'item_checkout' => '2027-03-12', 'sell_unit_price' => 1350000, 'surcharge_total' => 0,
            'item_gross' => 2700000, 'item_discount' => 0, 'item_total' => 2700000, 'item_cost' => 2000000, 'item_profit' => 700000,
            'room_id' => 34, 'hotel_id' => 12, 'hotel_name' => 'Khách sạn Biển Xanh', 'hotel_city' => 'Vũng Tàu', 'partner_name' => '', 'hotel_area' => '',
            'supplier_booking_code' => '', 'pay_methods' => 'bank_transfer', 'pay_last_at' => '2027-03-01 10:00:00', 'pay_deposit_sum' => 1000000, 'pay_payment_sum' => 0,
        ];
        return [
            self::ranged(Operation::get('/reports/by-hotel', 'getReportByHotel', 'Doanh thu theo khách sạn', 'Tổng hợp số đơn và doanh thu của từng khách sạn theo ngày nhận phòng.')->cap('vie_view_reports'), 'ngày nhận phòng')
                ->data([$hotel]),
            self::ranged(Operation::get('/reports/orders-export', 'exportOrders', 'Chi tiết đơn hàng để đối soát', 'Mỗi phần tử là một dòng phòng của đơn, lọc theo ngày tạo đơn. Số tiền cấp đơn chỉ có ở dòng đầu của đơn để không bị cộng trùng. Có dữ liệu cá nhân của khách.')->cap('vie_view_all_orders'), 'ngày tạo đơn')
                ->data([$row], 200, Schema::nullable(Schema::infer([$row]), 'customer_id', 'sales_user_id', 'order_confirmed_at', 'order_total', 'order_paid', 'order_outstanding', 'order_discount', 'pay_deposit_sum', 'pay_payment_sum', 'pay_last_at')),
        ];
    }

    private static function ranged(Operation $op, string $by): Operation
    {
        return $op
            ->query('date_from', 'required|date', "Từ ngày (theo {$by}).", '2027-03-01')
            ->query('date_to', 'required|date', "Đến hết ngày (theo {$by}). Khoảng tối đa 1830 ngày.", '2027-03-31')
            ->query('sources', 'list:string|max_items:50', 'Lọc theo nguồn đơn.')
            ->query('sales_user_ids', 'list:int|max_items:50', 'Lọc theo ID nhân viên phụ trách.')
            ->query('hotel_ids', 'list:int|max_items:50', 'Lọc theo ID khách sạn.')
            ->fails(422, 'validation_error', 'date_from và date_to bắt buộc', 'date_from')
            ->fails(422, 'range_too_large', 'Khoảng ngày tối đa 1830 ngày', 'date_to');
    }
}
