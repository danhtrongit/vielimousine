<?php
declare(strict_types=1);

namespace Vie\Http\Controllers;

use Vie\Container;
use Vie\Http\RateLimiter;
use Vie\Repository\CustomerRepository;
use Vie\Repository\HotelRepository;
use Vie\Repository\OrderItemRepository;
use Vie\Repository\OrderRepository;
use Vie\Repository\RoomRepository;
use Vie\Service\Payment\BankTransferInstructions;
use Vie\Support\ResponseEnvelope;

final class OrderLookupController
{
    public static function lookup(\WP_REST_Request $request): \WP_REST_Response
    {
        // Cho phép poll mỗi 8 giây và kiểm tra thủ công; chỉ chặn burst tối đa 15 giây.
        // Bucket mới không kế thừa thời gian khóa 5 phút từ cấu hình cũ.
        // Vẫn giới hạn theo IP trước khi tra cứu để chống brute-force code+phone.
        if ($denied = RateLimiter::check('order_lookup_15s', 10, 15)) {
            return $denied;
        }

        $code  = trim((string) $request->get_param('code'));
        $phone = trim((string) $request->get_param('phone'));

        if ($code === '' || $phone === '') {
            return ResponseEnvelope::error([
                ['code' => 'validation_error', 'field' => null, 'message' => 'Thiếu code hoặc phone'],
            ], 422);
        }

        $phone = CustomerRepository::normalizePhone($phone);

        $orderRepo = Container::get(OrderRepository::class);
        $order     = $orderRepo->findByCode($code);

        $storedPhone = $order !== null
            ? CustomerRepository::normalizePhone((string) ($order['customer_phone'] ?? ''))
            : '';
        if ($order === null || ($order['status'] ?? '') === 'draft' || $storedPhone === '' || $storedPhone !== $phone) {
            return ResponseEnvelope::notFound('Đơn hàng');
        }

        $itemRepo  = Container::get(OrderItemRepository::class);
        $roomRepo  = Container::get(RoomRepository::class);
        $hotelRepo = Container::get(HotelRepository::class);

        $items = $itemRepo->all([
            'order_id' => (int) $order['id'],
            'per_page' => 100,
        ])['data'] ?? [];

        $publicItems = [];
        foreach ($items as $item) {
            $room  = $roomRepo->find((int) $item['room_id']);
            $hotel = $hotelRepo->find((int) $item['hotel_id']);

            // Số vé tính phí / bé miễn nằm trong pricing_snapshot (không có cột riêng).
            // Hiển thị số vé TÍNH PHÍ cho khớp với email (bé ngồi chung người lớn được miễn).
            $snap          = is_array($item['pricing_snapshot'] ?? null) ? $item['pricing_snapshot'] : [];
            $ticketCount   = (int) ($item['ticket_count'] ?? 0);
            $freeChild     = (int) ($snap['free_child_seats'] ?? 0);
            $billableSeats = isset($snap['billable_seats'])
                ? (int) $snap['billable_seats']
                : max(0, $ticketCount - $freeChild);

            $publicItems[] = [
                'hotel_name'           => $hotel['name'] ?? null,
                'room_name'            => $room['name']  ?? $item['name'],
                'booking_type'         => $item['booking_type'],
                'checkin'              => $item['checkin'],
                'checkout'             => $item['checkout'],
                'nights'               => $item['nights'],
                'adults'               => $item['adults'],
                'children'             => $item['children'],
                'ticket_count'         => $ticketCount,
                'billable_seats'       => $billableSeats,
                'free_child_seats'     => $freeChild,
                'line_total'           => $item['line_total'],
                'partner_name'         => $item['partner_name'],
                'supplier_booking_code'=> $item['supplier_booking_code'],
                'status'               => $item['status'],
            ];
        }

        // Keep the transfer memo tied to the stable order code so the webhook can match it.
        $nonPayableStatuses        = ['cancelled', 'no_show', 'completed', 'draft'];
        $nonPayablePaymentStatuses = ['paid', 'refunded'];
        $isPayable = !in_array((string) ($order['status'] ?? ''), $nonPayableStatuses, true)
            && !in_array((string) ($order['payment_status'] ?? ''), $nonPayablePaymentStatuses, true);

        $bankTransfer = null;
        $remaining = $isPayable
            ? max(0, (int) $order['total'] - (int) $order['paid_amount'])
            : 0;
        if ($remaining > 0) {
            try {
                $bankTransfer = Container::get(BankTransferInstructions::class)
                    ->build($remaining, (string) $order['code']);
            } catch (\Throwable) {
                // The lookup itself remains available while bank settings are incomplete.
            }
        }

        $maskedEmail = self::maskEmail(isset($order['customer_email']) ? (string) $order['customer_email'] : null);

        return ResponseEnvelope::success([
            'code'                  => $order['code'],
            'status'                => $order['status'],
            'payment_status'        => $order['payment_status'],
            'source'                => $order['source'],
            'checkin'               => $order['checkin'],
            'checkout'              => $order['checkout'],
            'nights'                => $order['nights'],
            'adults'                => $order['adults'],
            'children'              => $order['children'],
            'subtotal'              => $order['subtotal'],
            'discount'              => $order['discount'],
            'total'                 => $order['total'],
            'paid_amount'           => $order['paid_amount'],
            'amount_due'            => $remaining,
            'currency'              => $order['currency'],
            'customer_name'         => $order['customer_name'],
            'customer_phone'        => $order['customer_phone'],
            'customer_email'        => $maskedEmail,
            'customer_email_masked' => $maskedEmail,
            'has_customer_email'    => $maskedEmail !== null,
            'pickup'                => is_array($order['pickup'] ?? null) ? $order['pickup'] : null,
            'dropoff'               => is_array($order['dropoff'] ?? null) ? $order['dropoff'] : null,
            'customer_vat'          => is_array($order['customer_vat'] ?? null) ? $order['customer_vat'] : null,
            'bank_transfer'         => $bankTransfer,
            'items'                 => $publicItems,
        ]);
    }

    private static function maskEmail(?string $email): ?string
    {
        $email = trim((string) ($email ?? ''));
        if ($email === '' || !str_contains($email, '@')) {
            return null;
        }
        [$local, $domain] = explode('@', $email, 2);
        if ($local === '' || $domain === '') {
            return null;
        }
        $visible = mb_strlen($local, 'UTF-8') <= 2
            ? mb_substr($local, 0, 1, 'UTF-8')
            : mb_substr($local, 0, 2, 'UTF-8');

        return $visible . '***@' . $domain;
    }
}
