<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Sales;

use Vie\Container;
use Vie\Docs\Crud;
use Vie\Docs\Entities\EntityCatalog;
use Vie\Docs\Operation;
use Vie\Docs\PathGroup;
use Vie\Docs\Paths\Admin\SettingsPaths;
use Vie\Docs\Schema;
use Vie\Repository\OrderItemRepository;
use Vie\Repository\OrderRepository;
use Vie\Validation\Schemas\OrderCreateValidation;
use Vie\Validation\Schemas\OrderDraftValidation;
use Vie\Validation\Schemas\OrderValidation;

final class OrderPaths implements PathGroup
{
    private const READ     = 'vie_view_own_orders';
    private const WRITE    = 'vie_create_orders';
    private const STATUSES = ['draft', 'pending', 'confirmed', 'completed', 'cancelled', 'no_show'];
    private const OWN_ONLY = 'Tài khoản không có quyền xem mọi đơn chỉ thấy đơn do mình phụ trách.';

    public static function tag(): array
    {
        return ['orders', 'Đơn hàng', 'Tạo, tra cứu và xử lý đơn đặt phòng, đơn nháp, dòng đơn và hoá đơn. Trạng thái đi theo thứ tự pending, confirmed, completed; hủy và khách không đến là trạng thái cuối.'];
    }

    public static function operations(): array
    {
        return [...self::orders(), ...self::actions(), ...self::invoices(), ...self::drafts(), ...self::items()];
    }

    private static function orders(): array
    {
        $crud = new Crud('/orders', 'Order', 'Orders', 'đơn hàng', 'Đơn hàng', 'OrderDetail', Container::get(OrderRepository::class), self::READ, self::WRITE);
        $edit = ['internal_note' => 'Đã gọi xác nhận với khách', 'voucher_code' => 'VC-0001'];
        return [
            $crud->list([
                'status'         => self::STATUSES,
                'payment_status' => ['pending', 'partial', 'paid', 'refunded'],
            ], self::OWN_ONLY . ' Đơn nháp cũng nằm trong danh sách khi lọc status=draft.', 'OrderSummary')
                ->csvQuery('hotel_ids', 'integer', 'Chỉ lấy đơn có phòng thuộc các khách sạn này.', [12])
                ->fails(422, 'validation_error', 'Danh sách khách sạn không hợp lệ', 'hotel_ids'),

            $crud->show('Kèm dòng phòng, thanh toán và khách hàng. ' . self::OWN_ONLY)
                ->fails(403, 'forbidden', 'Bạn không có quyền xem đơn này'),

            $crud->create(OrderCreateValidation::rules(), [
                'customer' => ['phone' => '0900000002', 'name' => 'Nguyễn Văn Mẫu', 'email' => 'khach@example.com'],
                'source'   => 'phone',
                'items'    => [[
                    'room_id' => 34, 'booking_type' => 'room', 'checkin' => '2027-03-10', 'checkout' => '2027-03-12', 'adults' => 2, 'child_ages' => [4], 'user_rooms' => 1,
                ]],
                'customer_note' => 'Nhận phòng muộn',
            ], 'Hệ thống tự tính giá, giữ quỹ phòng và tạo khách hàng theo số điện thoại. Gửi X-Idempotency-Key để gọi lại an toàn khi mất kết nối: cùng khóa sẽ trả về đơn đã tạo. sales_user_id chỉ có tác dụng khi có quyền xem mọi đơn.')
                ->header('X-Idempotency-Key', 'nullable|string', 'Khóa duy nhất cho mỗi lần đặt, dùng để chống tạo trùng đơn.', '5f0c2b1e-6d1a-4d6e-9a55-0c1f1f0a7b21')
                ->fails(409, 'stock_unavailable', 'Hết phòng các ngày: 2027-03-10', 'items', ['unavailable_dates' => ['2027-03-10']])
                ->fails(409, 'booking_quote_already_converted', 'Báo giá này đã được chuyển thành đơn hàng', 'booking_quote_id', ['existing_order_id' => 1024])
                ->fails(422, 'requires_quote', 'Item #1 yêu cầu báo giá thủ công', null, ['messages' => ['Vượt sức chứa tối đa']])
                ->fails(422, 'coupon_invalid', 'Mã giảm giá đã bị vô hiệu hóa', 'coupon_code')
                ->fails(422, 'order_invalid', 'Không thể tạo đơn với dữ liệu đã gửi')
                ->danger('Tạo đơn thật, trừ quỹ phòng và gửi email cho khách.'),

            $crud->update(OrderValidation::updateRules(1), $edit, 'Chỉ sửa được thông tin liên hệ, ghi chú và đối tác; không đổi được phòng, ngày hay tổng tiền. Giá vốn và lợi nhuận bị bỏ qua khi không có quyền quản lý bảng giá. Phản hồi không kèm dòng phòng, thanh toán và khách hàng.')
                ->data(EntityCatalog::exampleWith('Order', $edit), 200, Schema::ref('Order'))
                ->fails(403, 'forbidden', 'Bạn không có quyền thao tác với đơn này'),

            $crud->delete('Hủy đơn, hoàn lại quỹ phòng và có thể gửi email báo hủy cho khách. Không thể khôi phục.', 'Đơn không bị xóa khỏi hệ thống mà chuyển sang trạng thái cancelled.')
                ->fails(403, 'forbidden', 'Bạn không có quyền thao tác với đơn này')
                ->fails(409, 'illegal_transition', "Không thể chuyển trạng thái đơn hàng từ 'completed' sang 'cancelled'", 'status'),
        ];
    }

    private static function actions(): array
    {
        $detail = static fn(Operation $op, array $changes, string $entity = 'OrderDetail'): Operation => self::order($op)
            ->data(EntityCatalog::exampleWith($entity, $changes), 200, Schema::ref($entity));
        return [
            $detail(Operation::post('/orders/{id}/transition', 'transitionOrder', 'Chuyển trạng thái đơn', 'Chuyển đơn sang confirmed, completed hoặc no_show. Để hủy đơn, dùng API hủy.'), ['status' => 'confirmed', 'confirmed_at' => '2027-03-01 11:00:00'])
                ->cap('vie_manage_orders')
                ->body(['status' => 'required|string|in:confirmed,completed,no_show'], ['status' => 'confirmed'])
                ->fails(409, 'illegal_transition', "Không thể chuyển trạng thái đơn hàng từ 'completed' sang 'confirmed'", 'status')
                ->fails(409, 'draft_not_supported', 'Đơn nháp không hỗ trợ thao tác này — dùng "Xóa nháp" để bỏ nháp.')
                ->fails(422, 'validation_error', 'Trạng thái không hợp lệ. Dùng /cancel để hủy đơn.', 'status')
                ->danger('Khách có thể nhận email thông báo. Không quay lại được trạng thái trước.'),

            $detail(Operation::post('/orders/{id}/cancel', 'cancelOrder', 'Hủy đơn hàng', 'Hủy đơn, hoàn lại quỹ phòng và ghi nhận hoàn tiền nếu có. refund_amount lớn hơn 0 cần thêm quyền ghi thanh toán.'), ['status' => 'cancelled', 'cancelled_at' => '2027-03-02 08:00:00', 'cancel_reason' => 'Khách đổi kế hoạch'], 'CancelledOrder')
                ->cap('vie_cancel_orders')
                ->body(['reason' => 'required|string', 'refund_amount' => 'int|min:0'], ['reason' => 'Khách đổi kế hoạch', 'refund_amount' => 0])
                ->fails(403, 'forbidden', 'Chỉ quản trị viên được ghi hoàn tiền')
                ->fails(409, 'illegal_transition', "Không thể chuyển trạng thái đơn hàng từ 'completed' sang 'cancelled'", 'status')
                ->fails(422, 'validation_error', 'Vui lòng nhập lý do hủy', 'reason')
                ->fails(422, 'validation_error', 'Số tiền hoàn vượt quá số tiền khách đã thanh toán', 'refund_amount')
                ->danger('Không thể khôi phục đơn đã hủy. Khách có thể nhận email báo hủy.'),

            $detail(Operation::post('/orders/{id}/send-checkin-code', 'sendOrderCheckinCode', 'Gửi mã nhận phòng', 'Lưu mã nhận phòng và gửi email cho khách. Đơn phải thanh toán đủ và có email khách.'), ['payment_status' => 'paid', 'checkin_code' => 'NP-2027', 'checkin_code_sent_at' => '2027-03-09 15:00:00'])
                ->cap('vie_manage_orders')
                ->body(['checkin_code' => 'required|string|max:100'], ['checkin_code' => 'NP-2027'])
                ->fails(409, 'order_not_paid', 'Đơn chưa thanh toán đủ, không thể gửi mã nhận phòng')
                ->fails(409, 'order_cancelled', 'Đơn đã hủy, không thể gửi mã nhận phòng')
                ->fails(409, 'template_disabled', 'Email "Mã nhận phòng" đang tắt trong Cài đặt → Email')
                ->fails(422, 'validation_error', 'Vui lòng nhập mã nhận phòng', 'checkin_code')
                ->fails(422, 'no_customer_email', 'Đơn không có email khách hàng để gửi')
                ->fails(500, 'email_failed', 'Không gửi được email mã nhận phòng')
                ->danger('Gửi email thật tới khách.'),
        ];
    }

    private static function invoices(): array
    {
        $invoice = static fn(Operation $op): Operation => self::order($op)
            ->cap('vie_print_order')
            ->query('template', 'string|in:receipt,tax_invoice', 'Mẫu: receipt (phiếu thu) hoặc tax_invoice (hoá đơn).', 'receipt', 'receipt')
            ->fails(409, 'invoice_not_allowed', 'Không thể xuất hoá đơn cho đơn nháp', 'status')
            ->fails(412, 'not_configured', 'Chưa cấu hình thông tin công ty trong Settings → Hoá đơn')
            ->fails(422, 'validation_error', 'Mẫu hoá đơn không hợp lệ', 'template')
            ->fails(503, 'invoice_lock_timeout', 'Hệ thống đang cấp số hoá đơn khác, vui lòng thử lại sau giây lát');

        $data = [
            'order'           => EntityCatalog::exampleWith('Order', ['invoice_number' => 'HD-2027-00001']),
            'items'           => [EntityCatalog::example('OrderItem') + ['hotel_name' => 'Khách sạn Biển Xanh', 'hotel_address' => '01 Đường Mẫu, Phường Mẫu']],
            'settings'        => SettingsPaths::INVOICE,
            'amount_in_words' => 'Hai triệu bảy trăm nghìn đồng',
            'template'        => 'receipt',
        ];
        $schema = Schema::infer($data);
        $schema['properties']['items']['items']['properties']['pricing_snapshot'] = Schema::field('pricing_snapshot', 'nullable|array');
        $schema['properties']['order'] = Schema::ref('Order');

        return [
            $invoice(Operation::get('/orders/{id}/invoice', 'getOrderInvoicePdf', 'Tải hoá đơn PDF', 'Trả tệp PDF, không có khung phản hồi JSON. Khi lỗi vẫn trả JSON như các API khác. Lần gọi đầu tiên sẽ cấp số hoá đơn cho đơn hàng.'))
                ->query('download', 'bool', 'true để trình duyệt tải về, false để mở xem trực tiếp.', false, false)
                ->binary('application/pdf', 'Tệp PDF. Header Content-Disposition chứa tên tệp.')
                ->fails(500, 'render_failed', 'Không thể xuất file PDF hoá đơn, vui lòng thử lại'),
            $invoice(Operation::get('/orders/{id}/invoice/data', 'getOrderInvoiceData', 'Dữ liệu hoá đơn', 'Dữ liệu để tự dựng hoá đơn. Lần gọi đầu tiên sẽ cấp số hoá đơn cho đơn hàng.'))
                ->data($data, 200, $schema)
                ->fails(500, 'invoice_failed', 'Không thể cấp số hoá đơn, vui lòng thử lại'),
        ];
    }

    private static function drafts(): array
    {
        $draft = EntityCatalog::exampleWith('Order', [
            'id' => 1030, 'code' => null, 'status' => 'draft', 'draft_payload' => ['step' => 2],
        ]);
        $body  = ['customer_name' => 'Nguyễn Văn Mẫu', 'customer_phone' => '0900000002', 'checkin' => '2027-03-10', 'checkout' => '2027-03-12', 'adults' => 2, 'draft_payload' => ['step' => 2]];
        $one   = static fn(Operation $op): Operation => $op->cap(self::WRITE)
            ->pathParam('id', 'ID đơn nháp.', 1030)
            ->fails(403, 'forbidden', 'Bạn không có quyền thao tác với đơn nháp này')
            ->fails(404, 'not_found', 'Đơn nháp không tồn tại');
        $convertedQuote = ['booking_quote_already_converted', 'Báo giá này đã được chuyển thành đơn hàng', 'booking_quote_id', ['existing_order_id' => 1024]];

        return [
            Operation::post('/orders/draft', 'createOrderDraft', 'Tạo đơn nháp', 'Lưu tạm thông tin đang nhập. Đơn nháp không giữ phòng, không có mã đơn và không gửi email. Mọi trường đều không bắt buộc.')
                ->cap(self::WRITE)
                ->body(OrderDraftValidation::rules(), $body)
                ->data($draft, 201, Schema::ref('Order'))
                ->fails(409, ...$convertedQuote)
                ->fails(422, 'validation_error', 'checkin không đúng định dạng ngày', 'checkin'),
            $one(Operation::get('/orders/draft/{id}', 'getOrderDraft', 'Chi tiết đơn nháp', 'Lấy lại dữ liệu đã lưu tạm.'))
                ->data($draft, 200, Schema::ref('Order')),
            $one(Operation::update('/orders/draft/{id}', 'updateOrderDraft', 'Sửa đơn nháp', 'Lưu đè các trường được gửi.'))
                ->body(OrderDraftValidation::rules(), $body)
                ->data($draft, 200, Schema::ref('Order'))
                ->fails(409, ...$convertedQuote)
                ->fails(422, 'validation_error', 'checkin không đúng định dạng ngày', 'checkin'),
            $one(Operation::delete('/orders/draft/{id}', 'deleteOrderDraft', 'Xóa đơn nháp', 'Xóa hẳn một đơn nháp.'))
                ->danger('Dữ liệu nháp bị xóa hẳn, không thể hoàn tác.'),
        ];
    }

    private static function items(): array
    {
        $crud = new Crud('/order-items', 'OrderItem', 'OrderItems', 'dòng đơn hàng', 'Order Item', 'OrderItem', Container::get(OrderItemRepository::class), self::READ, self::WRITE);
        $own  = 'Tài khoản không có quyền xem mọi đơn phải lọc theo order_id của đơn do mình phụ trách.';
        return [
            $crud->list(['status' => ['active', 'cancelled', 'no_show']], $own)->fails(403, 'forbidden', 'Bạn không có quyền xem mục đơn này'),
            $crud->show('Chỉ xem được dòng của đơn mà tài khoản có quyền xem.')->fails(403, 'forbidden', 'Bạn không có quyền xem mục đơn này'),
        ];
    }

    private static function order(Operation $op): Operation
    {
        return $op->pathParam('id', 'ID đơn hàng.', 1024)
            ->fails(403, 'forbidden', 'Bạn không có quyền thao tác với đơn này')
            ->fails(404, 'not_found', 'Đơn hàng không tồn tại');
    }
}
