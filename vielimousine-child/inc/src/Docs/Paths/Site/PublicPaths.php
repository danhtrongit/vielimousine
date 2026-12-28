<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Site;

use Vie\Docs\Entities\EntityCatalog;
use Vie\Docs\Entities\QuoteEntities;
use Vie\Docs\Operation;
use Vie\Docs\PathGroup;
use Vie\Docs\Schema;
use Vie\Validation\Schemas\CouponValidateValidation;
use Vie\Validation\Schemas\PublicOrderValidation;
use Vie\Validation\Schemas\QuoteInquiryValidation;
use Vie\Validation\Schemas\QuoteValidation;

final class PublicPaths implements PathGroup
{
    public static function tag(): array
    {
        return ['public', 'Công khai', 'API không cần xác thực, dùng cho trang đặt phòng: xem giá, tính tiền, đặt phòng, tra cứu đơn và xem báo giá. Giới hạn tần suất tính theo IP. Không gửi khóa API tới nhóm này.'];
    }

    public static function operations(): array
    {
        return [...self::pricing(), ...self::orders(), ...self::quotes()];
    }

    private static function pricing(): array
    {
        $coupon = [
            'valid'    => true,
            'coupon'   => ['code' => 'HE2027', 'type' => 'percentage', 'value' => 10, 'max_discount' => 300000, 'min_order' => 1000000, 'description' => 'Giảm giá mùa hè'],
            'discount' => 270000,
            'messages' => [],
        ];
        $couponSchema = Schema::nullable(Schema::infer($coupon), 'max_discount', 'description');
        $couponSchema['properties']['coupon']['type']    = ['object', 'null'];
        $couponSchema['properties']['messages']['items'] = ['type' => 'string'];

        return [
            Operation::get('/public/room-prices', 'getPublicRoomPrices', 'Giá phòng theo ngày', 'Giá và số phòng còn lại theo ngày của tối đa 20 loại phòng, trong tối đa 180 ngày. Ngày không có trong prices dùng base_price. Phải gửi room_id hoặc room_ids.')
                ->public()->limit('public_room_prices')
                ->query('date_from', 'required|date', 'Từ ngày.', '2027-03-10')
                ->query('date_to', 'required|date', 'Đến ngày.', '2027-03-12')
                ->query('room_id', 'int|min:1', 'ID một loại phòng.', 34)
                ->csvQuery('room_ids', 'integer', 'ID nhiều loại phòng, tối đa 20.', [34, 35])
                ->data([
                    'prices'    => [['room_id' => 34, 'date' => '2027-03-10', 'price' => 1350000, 'stock' => 5]],
                    'rooms'     => [['id' => 34, 'base_price' => 1200000, 'extra_adult_price' => 300000]],
                    'date_from' => '2027-03-10',
                    'date_to'   => '2027-03-12',
                ])
                ->fails(422, 'validation_error', 'Cần truyền room_id hoặc room_ids[]', 'room_id')
                ->fails(422, 'invalid_date_range', 'date_to phải lớn hơn hoặc bằng date_from', 'date_to')
                ->fails(422, 'range_too_wide', 'Khoảng ngày tối đa 180 ngày', 'date_to')
                ->fails(422, 'too_many_rooms', 'Tối đa 20 hạng phòng mỗi lần truy vấn', 'room_ids'),

            Operation::post('/quote', 'quotePrice', 'Tính giá', 'Tính số phòng, tiền phòng, phụ thu và vé xe cho một lựa chọn. Không giữ phòng. Khi requires_quote là true, hãy gửi yêu cầu báo giá thay vì đặt trực tiếp.')
                ->public()->limit('quote')
                ->body(QuoteValidation::rules(), ['room_id' => 34, 'checkin' => '2027-03-10', 'checkout' => '2027-03-12', 'adults' => 2, 'child_ages' => [4], 'user_rooms' => 0, 'booking_type' => 'room'])
                ->entity('PriceBreakdown')
                ->fails(404, 'not_found', 'Phòng không tồn tại')
                ->fails(422, 'validation_error', 'room_id là bắt buộc', 'room_id'),

            Operation::post('/coupons/validate', 'validateCoupon', 'Kiểm tra mã giảm giá', 'Luôn trả 200; xem valid để biết mã có dùng được không và messages để biết lý do. Không trừ lượt dùng.')
                ->public()->limit('coupon_validate')
                ->body(CouponValidateValidation::rules(), ['code' => 'HE2027', 'order_subtotal' => 2700000, 'hotel_id' => 12, 'room_id' => 34, 'booking_type' => 'room'])
                ->data($coupon, 200, $couponSchema)
                ->fails(422, 'validation_error', 'code là bắt buộc', 'code'),
        ];
    }

    private static function orders(): array
    {
        $order = array_diff_key(EntityCatalog::example('OrderDetail'), array_flip(['cost_total', 'profit_total', 'internal_note']));
        $order['items'][0] = array_diff_key($order['items'][0], array_flip(['cost_total', 'profit_total']));
        $checkout = ['amount' => 2700000, 'purpose' => 'balance', 'transfer' => EntityCatalog::example('BankTransfer')];
        $checkoutSchema = Schema::infer($checkout);
        $checkoutSchema['properties']['transfer'] = Schema::ref('BankTransfer');

        $lookup = [
            'code' => 'VIE270301A1B2', 'status' => 'pending', 'payment_status' => 'pending', 'source' => 'website',
            'checkin' => '2027-03-10', 'checkout' => '2027-03-12', 'nights' => 2, 'adults' => 2, 'children' => 1,
            'subtotal' => 2700000, 'discount' => 0, 'total' => 2700000, 'paid_amount' => 0, 'amount_due' => 2700000, 'currency' => 'VND',
            'customer_name' => 'Nguyễn Văn Mẫu', 'customer_phone' => '0900000002', 'customer_email' => 'kh***@example.com', 'customer_email_masked' => 'kh***@example.com', 'has_customer_email' => true,
            'pickup' => null, 'dropoff' => null, 'customer_vat' => null,
            'bank_transfer' => EntityCatalog::example('BankTransfer'),
            'items' => [[
                'hotel_name' => 'Khách sạn Biển Xanh', 'room_name' => 'Phòng Deluxe hướng biển', 'booking_type' => 'room', 'checkin' => '2027-03-10', 'checkout' => '2027-03-12',
                'nights' => 2, 'adults' => 2, 'children' => 1, 'ticket_count' => 0, 'billable_seats' => 0, 'free_child_seats' => 0, 'line_total' => 2700000,
                'partner_name' => '', 'supplier_booking_code' => '', 'status' => 'active',
            ]],
        ];
        $lookupSchema = Schema::nullable(Schema::infer($lookup), 'customer_email', 'customer_email_masked', 'partner_name', 'supplier_booking_code', 'hotel_name', 'room_name');
        $lookupSchema['properties']['bank_transfer'] = ['anyOf' => [Schema::ref('BankTransfer'), ['type' => 'null']], 'description' => 'Thông tin chuyển khoản, null khi không cần thanh toán.'];
        foreach (['pickup', 'dropoff', 'customer_vat'] as $field) {
            $lookupSchema['properties'][$field] = Schema::field($field, 'nullable|array');
        }

        return [
            Operation::post('/public/orders', 'createPublicOrder', 'Đặt phòng', 'Tạo đơn chờ xác nhận từ trang đặt phòng. Hệ thống tự tính lại giá, không nhận giá gửi lên. Phản hồi không có giá vốn, lợi nhuận và ghi chú nội bộ. Với booking_type là combo, phải có pickup.address và dropoff.address. Gửi X-Idempotency-Key để gọi lại an toàn.')
                ->public()->limit('public_order_create')
                ->header('X-Idempotency-Key', 'nullable|string', 'Khóa duy nhất cho mỗi lần đặt, dùng để chống tạo trùng đơn.', '5f0c2b1e-6d1a-4d6e-9a55-0c1f1f0a7b21')
                ->body(PublicOrderValidation::rules(), [
                    'customer' => ['phone' => '0900000002', 'name' => 'Nguyễn Văn Mẫu', 'email' => 'khach@example.com'],
                    'items'    => [['room_id' => 34, 'booking_type' => 'room', 'checkin' => '2027-03-10', 'checkout' => '2027-03-12', 'adults' => 2, 'child_ages' => [4]]],
                    'customer_note'  => 'Nhận phòng muộn',
                    'payment_method' => 'bank_transfer',
                ])
                ->data($order, 201, Schema::ref('OrderDetail'))
                ->danger('Tạo đơn thật, trừ quỹ phòng và gửi email cho khách.')
                ->fails(409, 'stock_unavailable', 'Hết phòng các ngày: 2027-03-10', 'items', ['unavailable_dates' => ['2027-03-10']])
                ->fails(422, 'validation_error', 'customer.phone là bắt buộc', 'customer.phone')
                ->fails(422, 'requires_quote', 'Item #1 yêu cầu báo giá thủ công', null, ['messages' => ['Vượt sức chứa tối đa']]),

            Operation::get('/orders/lookup', 'lookupOrder', 'Tra cứu đơn hàng', 'Khách xem đơn bằng mã đơn và đúng số điện thoại đã đặt. Email được che bớt.')
                ->public()->limit('order_lookup_15s')
                ->query('code', 'required|string', 'Mã đơn hàng.', 'VIE270301A1B2')
                ->query('phone', 'required|string', 'Số điện thoại đã đặt.', '0900000002')
                ->data($lookup, 200, $lookupSchema)
                ->fails(404, 'not_found', 'Đơn hàng không tồn tại')
                ->fails(422, 'validation_error', 'Thiếu mã đơn hoặc số điện thoại'),

            Operation::post('/public/orders/checkout', 'checkoutPublicOrder', 'Thông tin chuyển khoản của đơn', 'Lấy thông tin chuyển khoản cho số tiền còn lại của đơn. Không tạo giao dịch.')
                ->public()->limit('order_recheckout')
                ->body(['code' => 'required|string', 'phone' => 'required|phone'], ['code' => 'VIE270301A1B2', 'phone' => '0900000002'])
                ->data($checkout, 200, $checkoutSchema)
                ->fails(404, 'not_found', 'Đơn hàng không tồn tại')
                ->fails(409, 'invalid_state', 'Đơn không ở trạng thái cần thanh toán.')
                ->fails(422, 'validation_error', 'Thiếu mã đơn hoặc số điện thoại')
                ->fails(503, 'bank_unconfigured', 'Thông tin nhận chuyển khoản chưa sẵn sàng.'),
        ];
    }

    private static function quotes(): array
    {
        $checkout = ['amount' => 810000, 'purpose' => 'deposit', 'transfer' => array_merge(EntityCatalog::example('BankTransfer'), [
            'amount' => 810000,
            'memo'   => QuoteEntities::INVOICE,
            'qr_url' => 'https://vietqr.app/img?acc=0000000000&bank=NHM&amount=810000&des=' . QuoteEntities::INVOICE,
        ])];
        $schema = Schema::infer($checkout);
        $schema['properties']['transfer'] = Schema::ref('BankTransfer');
        $quote = static fn(Operation $op): Operation => $op->public()
            ->pathParam('public_id', 'Mã công khai của báo giá.', QuoteEntities::PUBLIC_ID)
            ->fails(404, 'not_found', 'Báo giá không tồn tại');

        return [
            Operation::post('/public/quote-inquiries', 'createQuoteInquiry', 'Gửi yêu cầu báo giá', 'Dùng khi không tự tính được giá. Hệ thống lưu yêu cầu và báo cho nhân viên.')
                ->public()->limit('quote_inquiry')
                ->body(QuoteInquiryValidation::rules(), [
                    'customer' => ['phone' => '0900000002', 'name' => 'Nguyễn Văn Mẫu', 'email' => 'khach@example.com'],
                    'item'     => ['room_id' => 34, 'booking_type' => 'combo', 'checkin' => '2027-03-10', 'checkout' => '2027-03-12', 'adults' => 8, 'child_ages' => [4, 7]],
                    'note'     => 'Cần phòng liền kề',
                ])
                ->data(['id' => 15, 'status' => 'pending', 'message' => 'Đã ghi nhận yêu cầu báo giá. Chúng tôi sẽ liên hệ trong thời gian sớm nhất.'])
                ->danger('Gửi email thật tới bộ phận kinh doanh.')
                ->fails(422, 'validation_error', 'customer.phone là bắt buộc', 'customer.phone')
                ->fails(500, 'save_failed', 'Không thể ghi nhận yêu cầu báo giá lúc này, vui lòng thử lại.'),

            $quote(Operation::get('/public/booking-quotes/{public_id}', 'getPublicBookingQuote', 'Xem báo giá', 'Nội dung báo giá đã phát hành, dành cho khách có đường dẫn.'))
                ->limit('public_booking_quote_view_15s')
                ->entity('PublicBookingQuote'),

            $quote(Operation::post('/public/booking-quotes/{public_id}/checkout', 'checkoutBookingQuote', 'Thanh toán báo giá', 'Khởi tạo đợt thanh toán kế tiếp và trả thông tin chuyển khoản. Hệ thống tự xác định số tiền; không gửi amount, stage hoặc purpose.'))
                ->limit('public_booking_quote_checkout_15s')
                ->data($checkout, 200, $schema)
                ->fails(409, 'checkout_unavailable', 'Báo giá hiện không thể thanh toán.')
                ->fails(422, 'invalid_checkout_request', 'Số tiền và đợt thanh toán được hệ thống tự xác định.')
                ->fails(503, 'bank_unconfigured', 'Thông tin nhận chuyển khoản chưa được cấu hình.'),
        ];
    }
}
