<?php
declare(strict_types=1);

namespace Vie\Docs\Entities;

/** Khách hàng, đơn hàng, thanh toán, mã giảm giá. Mỗi trường: [rule, ví dụ, mô tả riêng?]. */
final class OrderEntities
{
    private const STAMPS = [
        'created_at' => ['datetime', '2027-03-01 09:30:00'],
        'updated_at' => ['datetime', '2027-03-01 09:30:00'],
    ];

    public static function all(): array
    {
        $order = self::order();
        $hotel = ['hotel_name' => ['nullable|string', 'Khách sạn Biển Xanh']];
        $detail = $order + self::aggregates() + [
            'items'    => ['list:OrderItemDetail', [self::example(self::item() + $hotel)]],
            'payments' => ['list:PaymentSummary', []],
            'customer' => ['nullable|ref:Customer', self::example(self::customer())],
        ];
        return [
            'Customer'  => ['Khách hàng.', self::customer()],
            'OrderItem' => ['Một dòng phòng trong đơn hàng.', self::item()],
            'OrderItemDetail' => ['Một dòng phòng kèm tên khách sạn.', self::item() + $hotel],
            'Payment'         => ['Một giao dịch thanh toán.', self::payment()],
            'PaymentSummary'  => ['Giao dịch trong danh sách hoặc trong chi tiết đơn, kèm thông tin đơn hàng.', self::payment() + [
                'hotel_ids'        => ['array', [12], 'ID các khách sạn trong đơn.'],
                'sales_user_id'    => ['nullable|int', 5, 'ID nhân viên phụ trách đơn.'],
                'source'           => ['nullable|string', 'website', 'Nguồn đơn.'],
                'order_created_at' => ['nullable|datetime', '2027-03-01 09:30:00'],
            ]],
            'Order'     => ['Đơn hàng hoặc đơn nháp, không kèm chi tiết.', $order],
            'OrderSummary' => ['Đơn hàng trong danh sách, kèm số liệu tổng hợp.', $order + self::aggregates()],
            'OrderDetail'  => ['Đơn hàng kèm dòng phòng, thanh toán và khách hàng.', $detail],
            'CancelledOrder' => ['Đơn vừa hủy kèm kết quả hoàn tiền.', $detail + [
                'refund' => ['object', [
                    'paid_amount' => 1000000, 'refund_amount' => 0, 'remaining_held' => 1000000, 'penalty_amount' => 1000000, 'payment_status' => 'partial', 'reason' => 'Khách đổi kế hoạch',
                ], 'Kết quả hoàn tiền: đã thu trước khi hủy (paid_amount), đã hoàn (refund_amount), còn giữ (remaining_held), phí hủy (penalty_amount).'],
            ]],
            'Coupon' => ['Mã giảm giá.', [
                'id'                   => ['int', 21],
                'code'                 => ['string', 'HE2027'],
                'description'          => ['nullable|string', 'Giảm giá mùa hè'],
                'type'                 => ['string|in:percentage,fixed', 'percentage', 'Kiểu giảm: percentage (phần trăm) hoặc fixed (số tiền).'],
                'value'                => ['float', 10, 'Phần trăm hoặc số tiền giảm, tùy type.'],
                'min_order'            => ['float', 1000000],
                'max_discount'         => ['nullable|float', 300000],
                'usage_limit'          => ['nullable|int', 100],
                'usage_limit_per_user' => ['nullable|int', 1],
                'used_count'           => ['int', 3],
                'valid_from'           => ['nullable|string', '2027-03-01 00:00:00'],
                'valid_to'             => ['nullable|string', '2027-06-30 23:59:59'],
                'hotel_ids'            => ['nullable|array', [12]],
                'room_ids'             => ['nullable|array', null],
                'booking_types'        => ['nullable|array', ['room', 'combo']],
                'is_active'            => ['bool', true],
                'sales_only'           => ['bool', false],
                'created_by'           => ['nullable|int', 1],
            ] + self::STAMPS],
            'CouponUsage' => ['Một lượt dùng mã giảm giá.', [
                'id'         => ['int', 301],
                'coupon_id'  => ['int', 21],
                'order_id'   => ['int', 1024],
                'user_email' => ['nullable|string', 'khach@example.com'],
                'discount'   => ['float', 270000],
                'used_at'    => ['datetime', '2027-03-01 09:30:00'],
            ]],
        ];
    }

    private static function customer(): array
    {
        return [
            'id'               => ['int', 88],
            'phone'            => ['string', '0900000002'],
            'name'             => ['string', 'Nguyễn Văn Mẫu'],
            'email'            => ['nullable|string', 'khach@example.com'],
            'note'             => ['nullable|string', null],
            'vat_company_name' => ['nullable|string', 'Công ty Mẫu'],
            'vat_tax_code'     => ['nullable|string', '0000000000'],
            'vat_address'      => ['nullable|string', '02 Đường Mẫu'],
            'vat_email'        => ['nullable|string', 'ketoan@example.com'],
            'booking_count'    => ['int', 1],
        ] + self::STAMPS;
    }

    private static function item(): array
    {
        return [
            'id'                    => ['int', 2048],
            'order_id'              => ['int', 1024],
            'hotel_id'              => ['int', 12],
            'room_id'               => ['int', 34],
            'name'                  => ['string', 'Phòng Deluxe hướng biển'],
            'booking_type'          => ['string|in:room,combo', 'room'],
            'unit_label'            => ['string', 'phòng'],
            'quantity'              => ['int', 1],
            'checkin'               => ['date', '2027-03-10'],
            'checkout'              => ['date', '2027-03-12'],
            'nights'                => ['int', 2],
            'adults'                => ['int', 2],
            'children'              => ['int', 1],
            'child_ages'            => ['nullable|array', [4]],
            'room_subtotal'         => ['float', 2700000],
            'extra_adult_total'     => ['float', 0],
            'child_surcharge_total' => ['float', 0],
            'ticket_count'          => ['int', 0],
            'ticket_subtotal'       => ['float', 0],
            'line_discount'         => ['float', 0],
            'line_total'            => ['float', 2700000],
            'cost_total'            => ['float', 2000000],
            'profit_total'          => ['float', 700000],
            'partner_name'          => ['nullable|string', null],
            'hotel_area'            => ['nullable|string', null],
            'supplier_booking_code' => ['nullable|string', null],
            'pricing_snapshot'      => ['nullable|array', ['num_rooms' => 1, 'nights' => 2, 'subtotal' => 2700000]],
            'status'                => ['string|in:active,cancelled,no_show', 'active'],
            'cancelled_at'          => ['nullable|datetime', null],
            'cancel_reason'         => ['nullable|string', null],
        ] + self::STAMPS;
    }

    private static function payment(): array
    {
        return [
            'id'               => ['int', 4096],
            'order_id'         => ['int', 1024],
            'type'             => ['string|in:deposit,payment,refund,void', 'deposit', 'Loại giao dịch: deposit (cọc), payment (thanh toán), refund (hoàn tiền), void (hủy giao dịch).'],
            'amount'           => ['float', 1000000],
            'method'           => ['string', 'bank_transfer'],
            'gateway'          => ['nullable|string', null],
            'transaction_id'   => ['nullable|string', 'FT0000000001'],
            'note'             => ['nullable|string', 'Khách chuyển khoản cọc'],
            'paid_at'          => ['nullable|datetime', '2027-03-01 10:00:00'],
            'created_by'       => ['nullable|int', 1],
            'raw_payload'      => ['nullable|array', null],
            'webhook_event_id' => ['nullable|int', null],
            'created_at'       => ['datetime', '2027-03-01 10:00:05'],
        ];
    }

    private static function order(): array
    {
        return [
            'id'                     => ['int', 1024],
            'code'                   => ['nullable|string', 'VIE270301A1B2', 'Mã đơn, null với đơn nháp.'],
            'idempotency_key'        => ['nullable|string', null],
            'customer_id'            => ['nullable|int', 88],
            'customer_phone'         => ['string', '0900000002'],
            'customer_name'          => ['string', 'Nguyễn Văn Mẫu'],
            'customer_email'         => ['nullable|string', 'khach@example.com'],
            'customer_vat'           => ['nullable|array', null],
            'sales_user_id'          => ['nullable|int', 5],
            'source'                 => ['string', 'website', 'Nguồn đơn, xem GET /settings/order-sources.'],
            'checkin'                => ['nullable|date', '2027-03-10'],
            'checkout'               => ['nullable|date', '2027-03-12'],
            'nights'                 => ['nullable|int', 2],
            'adults'                 => ['int', 2],
            'children'               => ['int', 1],
            'child_ages'             => ['nullable|array', [4]],
            'customer_note'          => ['nullable|string', 'Nhận phòng muộn'],
            'internal_note'          => ['nullable|string', null],
            'pickup'                 => ['nullable|array', null],
            'dropoff'                => ['nullable|array', null],
            'subtotal'               => ['float', 2700000],
            'discount'               => ['float', 0],
            'tax'                    => ['float', 0],
            'total'                  => ['float', 2700000],
            'cost_total'             => ['float', 2000000],
            'profit_total'           => ['float', 700000],
            'currency'               => ['string', 'VND'],
            'coupon_id'              => ['nullable|int', null],
            'coupon_code'            => ['nullable|string', null],
            'booking_quote_id'       => ['nullable|int', null],
            'payment_status'         => ['string|in:pending,partial,paid,refunded', 'pending', 'Thanh toán: pending (chưa), partial (một phần), paid (đủ), refunded (đã hoàn).'],
            'paid_amount'            => ['float', 0],
            'paid_at'                => ['nullable|datetime', null],
            'partner_payment_status' => ['string|in:not_created,pending,partial,paid,cancelled,refunded', 'not_created'],
            'invoice_number'         => ['nullable|string', null],
            'voucher_code'           => ['nullable|string', null],
            'checkin_code'           => ['nullable|string', null],
            'checkin_code_sent_at'   => ['nullable|datetime', null],
            'status'                 => ['string|in:draft,pending,confirmed,completed,cancelled,no_show', 'pending', 'Trạng thái: draft (nháp), pending (chờ), confirmed (đã xác nhận), completed (hoàn thành), cancelled (đã hủy), no_show (khách không đến).'],
            'confirmed_at'           => ['nullable|datetime', null],
            'cancelled_at'           => ['nullable|datetime', null],
            'cancel_reason'          => ['nullable|string', null],
            'completed_at'           => ['nullable|datetime', null],
            'created_by'             => ['nullable|int', 5],
            'ip'                     => ['nullable|string', '192.0.2.10'],
            'user_agent'             => ['nullable|string', 'ExampleClient/1.0'],
            'draft_payload'          => ['nullable|array', null],
        ] + self::STAMPS;
    }

    private static function aggregates(): array
    {
        return [
            'hotel_ids'       => ['array', [12]],
            'hotel_names'     => ['string', 'Khách sạn Biển Xanh'],
            'hotel_subtotal'  => ['float', 2700000],
            'ticket_subtotal' => ['float', 0],
        ];
    }

    private static function example(array $fields): array
    {
        return array_map(static fn(array $spec): mixed => $spec[1], $fields);
    }
}
