<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Sales;

use Vie\Container;
use Vie\Docs\Crud;
use Vie\Docs\Entities\EntityCatalog;
use Vie\Docs\PathGroup;
use Vie\Docs\Schema;
use Vie\Repository\PaymentLogRepository;
use Vie\Validation\Schemas\PaymentEntryValidation;

final class PaymentPaths implements PathGroup
{
    public static function tag(): array
    {
        return ['payments', 'Thanh toán', 'Lịch sử thu, hoàn tiền và ghi nhận giao dịch cho đơn hàng.'];
    }

    public static function operations(): array
    {
        $crud    = new Crud('/payments', 'Payment', 'Payments', 'giao dịch thanh toán', 'Payment', 'Payment', Container::get(PaymentLogRepository::class), 'vie_view_all_orders', 'vie_manage_payments');
        $result  = [
            'payment'        => EntityCatalog::example('Payment'),
            'order'          => EntityCatalog::exampleWith('Order', ['payment_status' => 'partial', 'paid_amount' => 1000000]),
            'paid_amount'    => 1000000,
            'payment_status' => 'partial',
            'auto_confirmed' => false,
        ];
        $schema = Schema::infer($result);
        $schema['properties']['payment'] = Schema::ref('Payment');
        $schema['properties']['order']   = Schema::ref('Order');

        return [
            $crud->list(['type' => ['deposit', 'payment', 'refund', 'void'], 'method' => ['sepay', 'bank_transfer', 'cash', 'manual']], entity: 'PaymentSummary')
                ->query('paid_at_from', 'string', 'Thanh toán từ thời điểm này, dạng YYYY-MM-DD hoặc YYYY-MM-DD HH:MM:SS. Có thể dùng tên paid_from.', '2027-03-01')
                ->query('paid_at_to', 'string', 'Thanh toán đến thời điểm này, dạng YYYY-MM-DD hoặc YYYY-MM-DD HH:MM:SS. Có thể dùng tên paid_to.', '2027-03-31')
                ->csvQuery('hotel_ids', 'integer', 'Chỉ lấy giao dịch của đơn thuộc các khách sạn này.', [12]),
            $crud->show(),
            $crud->create(PaymentEntryValidation::rules(), [
                'order_id' => 1024, 'type' => 'deposit', 'amount' => 1000000, 'method' => 'bank_transfer', 'transaction_id' => 'FT0000000001', 'paid_at' => '2027-03-01 10:00:00',
            ], 'Ghi một giao dịch và tính lại trạng thái thanh toán của đơn. Đơn có thể được tự động xác nhận khi thu đủ. Gửi transaction_id để chống ghi trùng.')
                ->data($result, 201, $schema)
                ->danger('Ghi sổ thanh toán thật, không có API sửa hoặc xóa. Khách có thể nhận email xác nhận.')
                ->fails(409, 'duplicate_transaction', 'Payment với transaction_id này đã tồn tại', 'transaction_id', ['existing_payment_log_id' => 4096])
                ->fails(422, 'payment_error', 'Đơn hàng không ở trạng thái cho phép thu tiền'),
        ];
    }
}
