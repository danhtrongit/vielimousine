<?php
declare(strict_types=1);

namespace Vie\Docs\Entities;

/** Báo giá, tính giá và thông tin chuyển khoản. Mỗi trường: [rule, ví dụ, mô tả riêng?]. */
final class QuoteEntities
{
    public const PUBLIC_ID = '0123456789abcdef0123456789abcdef';
    public const INVOICE   = 'VQ0123456789ABCDEF0123456789ABCD';

    public static function all(): array
    {
        $quote = self::admin();
        return [
            'BankTransfer'       => ['Thông tin chuyển khoản.', self::transfer()],
            'PriceBreakdown'     => ['Kết quả tính giá.', self::breakdown()],
            'QuoteItem'          => ['Lựa chọn phòng trong báo giá.', self::item() + [
                'pricing_snapshot' => ['array', ['num_rooms' => 1, 'nights' => 2, 'subtotal' => 2700000]],
            ]],
            'PublicQuoteItem'    => ['Lựa chọn phòng hiển thị cho khách.', self::item()],
            'QuoteLine'          => ['Một dòng tiền trong báo giá.', self::line()],
            'BookingQuotePayment' => ['Một đợt thanh toán của báo giá.', self::payment()],
            'BookingQuote'       => ['Báo giá.', $quote],
            'BookingQuoteDetail' => ['Báo giá kèm lịch sử thanh toán.', $quote + [
                'payments' => ['list:BookingQuotePayment', [self::example(self::payment())]],
            ]],
            'PublicBookingQuote' => ['Báo giá hiển thị cho khách.', self::public()],
        ];
    }

    private static function content(): array
    {
        return [
            'customer_name'  => ['string', 'Nguyễn Văn Mẫu'],
            'title'          => ['string', 'Nghỉ dưỡng Vũng Tàu 3 ngày 2 đêm'],
            'image_url'      => ['nullable|string', '/wp-content/uploads/bia-bao-gia.jpg'],
            'greeting'       => ['nullable|string', 'Kính gửi Quý khách,'],
            'trip_start'     => ['nullable|date', '2027-03-10'],
            'trip_end'       => ['nullable|date', '2027-03-12'],
            'description'    => ['nullable|string', 'Phòng hướng biển, gồm ăn sáng.'],
            'inclusions'     => ['nullable|string', 'Ăn sáng, hồ bơi'],
            'exclusions'     => ['nullable|string', 'Chi phí cá nhân'],
            'terms'          => ['nullable|string', 'Miễn phí hủy trước 48 giờ.'],
            'contact_name'   => ['nullable|string', 'Tư vấn viên'],
            'contact_phone'  => ['nullable|string', '0900000003'],
            'contact_zalo'   => ['nullable|string', '0900000003'],
            'discount'       => ['int', 0],
            'deposit_type'   => ['string|in:percent,fixed', 'percent'],
            'deposit_value'  => ['int', 30],
            'subtotal'       => ['int', 2700000],
            'total'          => ['int', 2700000],
            'deposit_amount' => ['int', 810000],
            'paid_amount'    => ['int', 0],
            'brand'          => ['nullable|object', [
                'company_name' => 'Công ty Mẫu', 'company_phone' => '0900000000', 'company_email' => 'lienhe@example.com',
                'company_address' => '01 Đường Mẫu', 'company_tax_id' => '0000000000', 'logo_url' => '',
            ]],
        ];
    }

    private static function state(): array
    {
        return [
            'effective_status' => ['string|in:draft,published,expired,revoked', 'published'],
            'payment_status'   => ['string|in:unpaid,deposit_paid,paid,review_required', 'unpaid', 'Thanh toán: unpaid (chưa), deposit_paid (đã cọc), paid (đủ), review_required (cần đối soát).'],
            'remaining_amount' => ['int', 2700000],
            'due_amount'       => ['int', 810000],
            'can_checkout'     => ['bool', true],
            'next_purpose'     => ['nullable|string|in:deposit,balance', 'deposit'],
            'expires_at'       => ['nullable|string', '2027-03-05T18:00:00+07:00', 'Hạn hiệu lực theo ISO 8601.'],
            'public_url'       => ['string', 'https://example.com/booking/' . self::PUBLIC_ID],
            'currency'         => ['string', 'VND'],
        ];
    }

    private static function admin(): array
    {
        return [
            'id'             => ['int', 56],
            'public_id'      => ['string', self::PUBLIC_ID],
            'code'           => ['string', 'BQ-270301-A1B2C3'],
            'sales_user_id'  => ['int', 5],
            'customer_id'    => ['nullable|int', 88],
            'status'         => ['string|in:draft,published,revoked', 'published', 'Trạng thái lưu trữ: draft (nháp), published (đã phát hành), revoked (đã thu hồi).'],
            'customer_phone' => ['string', '0900000002'],
            'customer_email' => ['nullable|string', 'khach@example.com'],
        ] + self::content() + [
            'payment_review' => ['bool', false],
            'valid_until'    => ['nullable|datetime', '2027-03-05 18:00:00', 'Hạn hiệu lực theo giờ của website.'],
            'published_at'   => ['nullable|datetime', '2027-03-01 09:30:00'],
            'created_at'     => ['datetime', '2027-03-01 09:00:00'],
            'updated_at'     => ['datetime', '2027-03-01 09:30:00'],
            'items'          => ['list:QuoteItem', [self::example(self::item()) + ['pricing_snapshot' => ['num_rooms' => 1, 'nights' => 2, 'subtotal' => 2700000]]]],
            'lines'          => ['list:QuoteLine', [self::example(self::line())]],
        ] + self::state();
    }

    private static function public(): array
    {
        return [
            'public_id' => ['string', self::PUBLIC_ID],
            'code'      => ['string', 'BQ-270301-A1B2C3'],
        ] + self::content() + [
            'items' => ['list:PublicQuoteItem', [self::example(self::item())]],
            'lines' => ['list:QuoteLine', [self::example(self::line())]],
        ] + self::state() + ['converted_order_code' => ['nullable|string', null]];
    }

    private static function item(): array
    {
        return [
            'room_id'               => ['int', 34],
            'booking_type'          => ['string|in:room,combo', 'room'],
            'checkin'               => ['date', '2027-03-10'],
            'checkout'              => ['date', '2027-03-12'],
            'adults'                => ['int', 2],
            'child_ages'            => ['array', [4]],
            'user_rooms'            => ['int', 0],
            'hotel_id'              => ['int', 12],
            'hotel_name'            => ['string', 'Khách sạn Biển Xanh'],
            'room_name'             => ['string', 'Phòng Deluxe hướng biển'],
            'num_rooms'             => ['int', 1],
            'nights'                => ['int', 2],
            'room_subtotal'         => ['int', 2700000],
            'extra_adult_total'     => ['int', 0],
            'child_surcharge_total' => ['int', 0],
            'ticket_count'          => ['int', 3],
            'billable_seats'        => ['int', 2],
            'free_child_seats'      => ['int', 1],
            'ticket_subtotal'       => ['int', 0],
            'subtotal'              => ['int', 2700000],
            'line_total'            => ['int', 2700000],
            'requires_quote'        => ['bool', false],
        ];
    }

    private static function line(): array
    {
        return [
            'label'        => ['string', 'Khách sạn Biển Xanh - Phòng Deluxe hướng biển'],
            'unit'         => ['string', 'gói lưu trú'],
            'quantity'     => ['int', 1],
            'unit_price'   => ['int', 2700000],
            'line_total'   => ['int', 2700000],
            'room_id'      => ['int', 34],
            'hotel_id'     => ['int', 12],
            'hotel_name'   => ['string', 'Khách sạn Biển Xanh'],
            'room_name'    => ['string', 'Phòng Deluxe hướng biển'],
            'booking_type' => ['string', 'room'],
            'checkin'      => ['date', '2027-03-10'],
            'checkout'     => ['date', '2027-03-12'],
            'adults'       => ['int', 2],
            'child_ages'   => ['array', [4]],
            'user_rooms'   => ['int', 0],
            'num_rooms'    => ['int', 1],
            'nights'       => ['int', 2],
        ];
    }

    private static function payment(): array
    {
        return [
            'id'              => ['int', 61],
            'quote_id'        => ['int', 56],
            'invoice'         => ['string', self::INVOICE],
            'purpose'         => ['string|in:deposit,balance', 'deposit'],
            'expected_amount' => ['int', 810000],
            'currency'        => ['string', 'VND'],
            'status'          => ['string', 'pending', 'Trạng thái của đợt thanh toán, ví dụ pending, paid, dismissed.'],
            'transaction_id'  => ['nullable|string', null, 'Mã giao dịch ngân hàng.'],
            'received_amount' => ['int', 0],
            'paid_at'         => ['nullable|datetime', null],
            'created_at'      => ['datetime', '2027-03-01 11:00:00'],
            'updated_at'      => ['datetime', '2027-03-01 11:00:00'],
            'receipts'        => ['list:object', []],
        ];
    }

    private static function transfer(): array
    {
        return [
            'bank_name'    => ['string', 'Ngân hàng Mẫu'],
            'bank_code'    => ['string', 'NHM'],
            'bank_account' => ['string', '0000000000'],
            'bank_holder'  => ['string', 'CONG TY MAU'],
            'amount'       => ['int', 2700000],
            'memo'         => ['string', 'VIE270301A1B2'],
            'qr_url'       => ['string', 'https://vietqr.app/img?acc=0000000000&bank=NHM&amount=2700000&des=VIE270301A1B2'],
            'currency'     => ['string', 'VND'],
        ];
    }

    private static function breakdown(): array
    {
        $night = static fn(string $date): array => [
            'date' => $date, 'price' => 1350000, 'extra_adult_price' => 300000, 'ticket_price' => 0, 'child_surcharges' => [],
        ];
        return [
            'num_rooms'             => ['int', 1],
            'nights'                => ['int', 2],
            'effective_adults'      => ['int', 2],
            'effective_children'    => ['int', 1],
            'extra_adult_beds'      => ['int', 0],
            'seat_count'            => ['int', 3],
            'billable_seats'        => ['int', 2],
            'free_child_seats'      => ['int', 1],
            'nightly'               => ['list:object', [$night('2027-03-10'), $night('2027-03-11')]],
            'child_assessments'     => ['list:object', [['age' => 4, 'is_free' => true, 'treated_as_adult' => false, 'child_index' => 0]]],
            'room_subtotal'         => ['int', 2700000],
            'extra_adult_subtotal'  => ['int', 0],
            'child_surcharge_total' => ['int', 0],
            'ticket_subtotal'       => ['int', 0],
            'child_ticket_subtotal' => ['int', 0],
            'subtotal'              => ['int', 2700000],
            'discount'              => ['int', 0],
            'total'                 => ['int', 2700000],
            'requires_quote'        => ['bool', false],
            'rooms_expanded'        => ['bool', false],
            'messages'              => ['list:string', ['Miễn phí 1 bé dưới 6 tuổi (theo chính sách phòng)']],
            'unavailable_date'      => ['nullable|date', null],
        ];
    }

    private static function example(array $fields): array
    {
        return array_map(static fn(array $spec): mixed => $spec[1], $fields);
    }
}
