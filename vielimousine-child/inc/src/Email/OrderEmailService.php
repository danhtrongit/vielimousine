<?php
declare(strict_types=1);

namespace Vie\Email;

use Vie\Container;
use Vie\Repository\HotelRepository;
use Vie\Repository\OrderItemRepository;
use Vie\Repository\PaymentLogRepository;
use Vie\Repository\RoomRepository;
use Vie\Service\HookRegistry;
use Vie\Service\Order\OrderService;
use Vie\Service\Settings\EmailSettings;
use Vie\Service\Settings\SourceSettings;
use Vie\Support\Money;

final class OrderEmailService
{
    /** WP-cron hook để gửi email bất đồng bộ (sau khi order/payment đã commit). */
    public const QUEUE_HOOK = 'vie_send_order_email';

    /** Số lần retry tối đa nếu wp_mail() fail. */
    private const MAX_RETRY = EmailQueue::MAX_RETRY;

    /** Khoảng cách giữa các lần retry (giây). */
    private const RETRY_DELAY = EmailQueue::RETRY_DELAY;

    private const DEFAULT_SUBJECTS = EmailSettings::DEFAULT_SUBJECTS;

    public function __construct(
        private readonly MailService $mail,
        private readonly TemplateRenderer $renderer,
        private readonly EmailSettings $settings,
        private readonly OrderService $orderService,
        private readonly OrderItemRepository $itemRepo,
        private readonly PaymentLogRepository $paymentRepo,
        private readonly HotelRepository $hotelRepo,
        private readonly RoomRepository $roomRepo,
        private readonly \Vie\Repository\OrderRepository $orderRepo,
        private readonly SourceSettings $sourceSettings,
    ) {
    }

    public static function register(): void
    {
        $self = Container::get(self::class);
        // Domain hooks → enqueue scheduled event (không block request hiện tại).
        add_action(HookRegistry::ORDER_CREATED,   [$self, 'onOrderCreated'],   20, 2);
        add_action(HookRegistry::PAYMENT_LOGGED,  [$self, 'onPaymentLogged'],  20, 3);
        add_action(HookRegistry::ORDER_CONFIRMED, [$self, 'onOrderConfirmed'], 20, 2);
        add_action(HookRegistry::ORDER_COMPLETED, [$self, 'onOrderCompleted'], 20, 2);
        add_action(HookRegistry::ORDER_CANCELLED, [$self, 'onOrderCancelled'], 20, 3);
        // WP-cron dispatcher — gọi MailService thực sự.
        add_action(self::QUEUE_HOOK, [$self, 'dispatchScheduled'], 10, 4);
    }

    // ---------- Hook handlers (chỉ enqueue, không gọi wp_mail trực tiếp) ----------

    public function onOrderCreated(int $orderId, ?array $order): void
    {
        if (!is_array($order)) return;
        $this->enqueue($orderId, 'order_created', []);
    }

    public function onPaymentLogged(int $paymentId, ?array $payment, ?array $order): void
    {
        if (!is_array($payment) || !is_array($order)) return;
        $type = (string) ($payment['type'] ?? '');
        if (!in_array($type, ['deposit', 'payment'], true)) {
            return;
        }
        $this->enqueue((int) $order['id'], 'payment_logged', ['payment_id' => $paymentId]);
    }

    public function onOrderConfirmed(int $orderId, ?array $order): void
    {
        if (!is_array($order)) return;
        $this->enqueue($orderId, 'order_confirmed', []);
    }

    public function onOrderCompleted(int $orderId, ?array $order): void
    {
        if (!is_array($order)) return;
        $this->enqueue($orderId, 'order_completed', []);
    }

    public function onOrderCancelled(int $orderId, ?array $order, $refund = null): void
    {
        if (!is_array($order)) return;
        // refund là array nhỏ (paid_amount, refund_amount, reason, ...) — an toàn để serialize.
        $refundData = is_array($refund) ? $refund : [];
        $this->enqueue($orderId, 'order_cancelled', ['refund' => $refundData]);
    }

    private function enqueue(int $orderId, string $event, array $extra): void
    {
        EmailQueue::enqueue(self::QUEUE_HOOK, [$orderId, $event, $extra, 0]);
    }

    /**
     * WP-cron callback. Reload order/payment từ DB rồi gửi email bằng logic gốc.
     * Nếu wp_mail fail → reschedule với attempt+1, tối đa MAX_RETRY lần;
     * ghi nhận các audience đã gửi thành công vào $extra['sent'] để không gửi trùng.
     */
    public function dispatchScheduled(int $orderId, string $event, array $extra, int $attempt): void
    {
        try {
            $order = $this->orderRepo->find($orderId);
            if ($order === null) {
                return; // order đã bị xóa cứng — không thể gửi
            }

            $outcome = ['ok' => true, 'extra' => $extra];
            switch ($event) {
                case 'order_created':
                    $outcome = $this->doOrderCreated($orderId, $order, $extra);
                    break;
                case 'payment_logged':
                    $paymentId = (int) ($extra['payment_id'] ?? 0);
                    $payment   = $paymentId > 0 ? $this->paymentRepo->find($paymentId) : null;
                    if (is_array($payment)) {
                        $outcome = $this->doPaymentLogged($payment, $order, $extra);
                    }
                    break;
                case 'order_confirmed':
                    $outcome = $this->doOrderConfirmed($orderId, $order, $extra);
                    break;
                case 'order_completed':
                    $outcome = $this->doOrderCompleted($orderId, $order, $extra);
                    break;
                case 'order_cancelled':
                    $outcome = $this->doOrderCancelled($orderId, $order, $extra['refund'] ?? null, $extra);
                    break;
            }

            if (!$outcome['ok']) {
                EmailQueue::retry(
                    self::QUEUE_HOOK,
                    [$orderId, $event, $outcome['extra'], $attempt + 1],
                    $attempt,
                    self::MAX_RETRY,
                    self::RETRY_DELAY,
                );
            }
        } catch (\Throwable $e) {
            EmailQueue::retry(
                self::QUEUE_HOOK,
                [$orderId, $event, $extra, $attempt + 1],
                $attempt,
                self::MAX_RETRY,
                self::RETRY_DELAY,
            );
        }
    }

    // ---------- Real send logic (chỉ gọi trong dispatchScheduled) ----------

    /** @return array{ok:bool,extra:array<string,mixed>} */
    private function doOrderCreated(int $orderId, array $order, array $extra = []): array
    {
        $ctx = $this->buildContext($orderId, $order);
        return EmailQueue::runAudiences([
            'customer' => function () use ($order, $ctx): ?bool {
                if (($order['source'] ?? '') !== 'website' || empty($order['customer_email'])) {
                    return null;
                }
                return $this->sendAudience('pending_payment', $ctx, (string) $order['customer_email']);
            },
            'admin' => fn(): ?bool => $this->sendAudience('admin_notification', $ctx, $this->settings->adminRecipients()),
        ], $extra);
    }

    /** @return array{ok:bool,extra:array<string,mixed>} */
    private function doPaymentLogged(array $payment, array $order, array $extra = []): array
    {
        $ctx = $this->buildContext((int) $order['id'], $order, $payment);
        return EmailQueue::runAudiences([
            'admin' => fn(): ?bool => $this->sendAudience('admin_paid', $ctx, $this->settings->adminRecipients()),
            'customer' => function () use ($order, $ctx): ?bool {
                $email = trim((string) ($order['customer_email'] ?? ''));
                if ($email === '') {
                    return null;
                }
                $paymentStatus = (string) ($order['payment_status'] ?? '');
                if ($paymentStatus === 'paid') {
                    return $this->sendAudience('paid', $ctx, $email);
                }
                if ($paymentStatus === 'partial') {
                    return $this->sendAudience('partial', $ctx, $email);
                }
                return null;
            },
        ], $extra);
    }

    /** @return array{ok:bool,extra:array<string,mixed>} */
    private function doOrderConfirmed(int $orderId, array $order, array $extra = []): array
    {
        $email = trim((string) ($order['customer_email'] ?? ''));
        if ($email === '') {
            return ['ok' => true, 'extra' => $extra];
        }
        $ctx = $this->buildContext($orderId, $order);
        return EmailQueue::runAudiences([
            'customer' => fn(): ?bool => $this->sendAudience('confirmed', $ctx, $email),
        ], $extra);
    }

    /** @return array{ok:bool,extra:array<string,mixed>} */
    private function doOrderCompleted(int $orderId, array $order, array $extra = []): array
    {
        $email = trim((string) ($order['customer_email'] ?? ''));
        if ($email === '') {
            return ['ok' => true, 'extra' => $extra];
        }
        $ctx = $this->buildContext($orderId, $order);
        return EmailQueue::runAudiences([
            'customer' => fn(): ?bool => $this->sendAudience('completed', $ctx, $email),
        ], $extra);
    }

    /** @return array{ok:bool,extra:array<string,mixed>} */
    private function doOrderCancelled(int $orderId, array $order, $refund, array $extra = []): array
    {
        $ctx = $this->buildContext($orderId, $order, null, $refund);
        return EmailQueue::runAudiences([
            'customer' => function () use ($order, $ctx): ?bool {
                $email = trim((string) ($order['customer_email'] ?? ''));
                if ($email === '') {
                    return null;
                }
                return $this->sendAudience('cancelled', $ctx, $email);
            },
            'admin' => fn(): ?bool => $this->sendAudience('admin_cancelled', $ctx, $this->settings->adminRecipients()),
        ], $extra);
    }

    /**
     * @param string|array<int,string> $to
     */
    private function sendAudience(string $type, array $ctx, $to): ?bool
    {
        $recipients = is_array($to) ? array_values(array_filter($to)) : ($to !== '' ? [(string) $to] : []);
        if ($recipients === [] || !$this->settings->isTemplateEnabled($type)) {
            return null;
        }
        return $this->sendByType($type, $ctx, $recipients);
    }

    /**
     * Gửi email mã nhận phòng cho khách. Gọi đồng bộ (admin click "Gửi").
     * Trả về true nếu wp_mail trả true, false nếu fail/không có dữ liệu.
     */
    public function sendCheckinCode(int $orderId): bool
    {
        $order = $this->orderRepo->find($orderId);
        if (!is_array($order)) {
            return false;
        }
        $email = (string) ($order['customer_email'] ?? '');
        $code  = (string) ($order['checkin_code'] ?? '');
        if ($email === '' || $code === '') {
            return false;
        }
        $ctx = $this->buildContext($orderId, $order);
        return $this->sendByType('checkin_code', $ctx, $email);
    }

    // ---------- Public API (cũng dùng cho test mail) ----------

    /**
     * @param string|array<int,string> $to
     */
    public function sendByType(string $type, array $ctx, $to): bool
    {
        if (!$this->settings->isTemplateEnabled($type)) {
            return false;
        }
        $templateFile = $this->templateFileName($type);
        $body    = $this->renderer->render($templateFile, $ctx);
        $subject = $this->renderer->renderSubject($type, self::DEFAULT_SUBJECTS[$type] ?? '', $ctx);
        return $this->mail->send($to, $subject, $body, [
            'template' => $templateFile,
            'type'     => $type,
            'order_id' => (int) ($ctx['order_id'] ?? 0),
        ]);
    }

    private function templateFileName(string $type): string
    {
        return str_replace('_', '-', $type);
    }

    // ---------- Context building ----------

    public function buildContext(int $orderId, array $order, ?array $payment = null, $refund = null): array
    {
        $items = $this->loadItemsWithNames($orderId);

        // "Tổng số vé" = số vé TÍNH PHÍ (đã trừ bé được miễn — bé ngồi chung người lớn).
        $totalSeats = 0;
        $totalFree  = 0;
        foreach ($items as $it) {
            $ticketCount = (int) ($it['ticket_count'] ?? 0);
            $free        = (int) ($it['free_child_seats'] ?? 0);
            $billable    = isset($it['billable_seats'])
                ? (int) $it['billable_seats']
                : max(0, $ticketCount - $free);
            $totalSeats += $billable;
            $totalFree  += $free;
        }

        // Khách sạn chính của đơn (lấy theo item đầu) — nguồn thông tin + chính sách.
        $primaryHotel = null;
        $firstHotelId = (int) ($items[0]['hotel_id'] ?? 0);
        if ($firstHotelId > 0) {
            $primaryHotel = $this->hotelRepo->find($firstHotelId);
        }

        $total       = (int) ($order['total'] ?? 0);
        $paidAmount  = (int) ($order['paid_amount'] ?? 0);
        $remaining   = max(0, $total - $paidAmount);
        $subtotal    = (int) ($order['subtotal'] ?? 0);
        $discount    = (int) ($order['discount'] ?? 0);

        // Format items theo "labelled" array — string đã format
        $formattedItems = array_map([$this, 'formatItem'], $items);

        $code  = (string) ($order['code'] ?? '');
        $phone = (string) ($order['customer_phone'] ?? '');

        $ctx = [
            // Identity
            'order_id'        => (int) ($order['id'] ?? $orderId),
            'order_code'      => $code,
            'customer_name'   => (string) ($order['customer_name'] ?? ''),
            'customer_phone'  => $phone,
            'customer_email'  => (string) ($order['customer_email'] ?? ''),
            'source'          => $this->labelSource((string) ($order['source'] ?? '')),
            'sales_user'      => $this->salesUserName((int) ($order['sales_user_id'] ?? 0)),

            // Booking
            'checkin'         => (string) ($order['checkin'] ?? ''),
            'checkout'        => (string) ($order['checkout'] ?? ''),
            'nights'          => (int) ($order['nights'] ?? 0),
            'adults'          => (int) ($order['adults'] ?? 0),
            'children'        => (int) ($order['children'] ?? 0),
            'child_ages'      => (string) ($order['child_ages'] ?? ''),
            'total_seats'     => $totalSeats,
            'total_free_seats'=> $totalFree,

            // Đưa đón (đơn combo)
            'pickup'          => $this->formatLocation($order['pickup'] ?? null),
            'dropoff'         => $this->formatLocation($order['dropoff'] ?? null),

            // Hóa đơn VAT (nếu khách yêu cầu)
            'vat'             => $this->normalizeVat($order['customer_vat'] ?? null),

            // Thông tin khách sạn (kéo từ vie_hotel của item đầu)
            'hotel_name'           => (string) ($primaryHotel['name'] ?? ($items[0]['hotel_name'] ?? '')),
            'hotel_address'        => (string) ($primaryHotel['address'] ?? ''),
            'hotel_phone'          => (string) ($primaryHotel['contact_phone'] ?? ''),
            'hotel_email'          => (string) ($primaryHotel['contact_email'] ?? ''),
            'hotel_stars'          => (int) ($primaryHotel['star_rating'] ?? 0),
            'hotel_checkin_time'   => substr((string) ($primaryHotel['default_checkin'] ?? ''), 0, 5),
            'hotel_checkout_time'  => substr((string) ($primaryHotel['default_checkout'] ?? ''), 0, 5),

            // Chính sách khách sạn
            'cancellation_policy_html' => $this->policyHtml($primaryHotel['cancellation_policy'] ?? null),
            'pricing_policy_html'      => $this->policyHtml($primaryHotel['pricing_policy'] ?? null),

            // Items
            'items'           => $formattedItems,

            // Money (đã format VND)
            'subtotal'        => Money::vnd($subtotal),
            'discount'        => Money::vnd($discount),
            'total'           => Money::vnd($total),
            'paid_amount'     => Money::vnd($paidAmount),
            'remaining_amount'=> Money::vnd($remaining),
            'cost_total'      => Money::vnd((int) ($order['cost_total'] ?? 0)),
            'profit_total'    => Money::vnd((int) ($order['profit_total'] ?? 0)),

            // Coupon / voucher
            'coupon_code'     => (string) ($order['coupon_code'] ?? ''),
            'voucher_code'    => (string) ($order['voucher_code'] ?? ''),
            'checkin_code'    => (string) ($order['checkin_code'] ?? ''),

            // Notes
            'customer_note'   => (string) ($order['customer_note'] ?? ''),
            'order_description' => $this->buildOrderDescription($items, $order),

            // Payment-specific
            'payment_amount'  => $payment !== null ? Money::vnd((int) ($payment['amount'] ?? 0)) : Money::vnd(0),
            'payment_method'  => $payment !== null ? $this->labelPaymentMethod((string) ($payment['method'] ?? '')) : '',
            'payment_status'  => $this->labelPaymentStatus((string) ($order['payment_status'] ?? '')),

            // Cancel-specific
            'refund_amount'   => $this->refundAmount($refund),
            'penalty_amount'  => $this->penaltyAmount($refund),
            'cancel_reason'   => is_array($refund) ? (string) ($refund['reason'] ?? '') : '',

            // URLs
            'admin_url'       => home_url('/vie-admin/orders/' . (int) ($order['id'] ?? $orderId)),
            'lookup_url'      => home_url('/dat-phong-thanh-cong/') . '?' . http_build_query([
                'code'  => $code,
                'phone' => $phone,
            ]),
        ];

        return $ctx;
    }

    /**
     * Chuẩn hoá pickup/dropoff (LONGTEXT JSON hoặc array đã cast) → chuỗi địa chỉ hiển thị.
     */
    private function formatLocation($loc): string
    {
        if (is_string($loc) && $loc !== '') {
            $decoded = json_decode($loc, true);
            $loc = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($loc)) {
            return '';
        }
        return trim((string) ($loc['address'] ?? ''));
    }

    /**
     * Chuẩn hoá VAT (JSON/array, hoặc chuỗi MST cũ) → mảng {company_name,tax_code,address,email}.
     * Trả [] nếu rỗng để template biết không render.
     * @return array<string,string>
     */
    private function normalizeVat($vat): array
    {
        if (is_string($vat) && $vat !== '') {
            $decoded = json_decode($vat, true);
            $vat = is_array($decoded) ? $decoded : ['tax_code' => $vat];
        }
        if (!is_array($vat)) {
            return [];
        }
        $out = [
            'company_name' => trim((string) ($vat['company_name'] ?? '')),
            'tax_code'     => trim((string) ($vat['tax_code'] ?? '')),
            'address'      => trim((string) ($vat['address'] ?? '')),
            'email'        => trim((string) ($vat['email'] ?? '')),
        ];
        return array_filter($out) === [] ? [] : $out;
    }

    /**
     * Chuẩn hoá chính sách (LONGTEXT) → HTML an toàn. Nếu là plain-text thì xuống dòng;
     * nếu đã là HTML thì lọc qua wp_kses_post. Trả '' nếu rỗng.
     */
    private function policyHtml($val): string
    {
        // Cột policy cast 'json' → thường là {"text":"..."}; cũng chấp nhận chuỗi thuần.
        if (is_array($val)) {
            $val = $val['text'] ?? '';
        }
        $raw = trim((string) ($val ?? ''));
        if ($raw === '') {
            return '';
        }
        return strip_tags($raw) === $raw ? nl2br(esc_html($raw)) : wp_kses_post($raw);
    }

    /**
     * @return array<int, array<string,mixed>>
     */
    private function loadItemsWithNames(int $orderId): array
    {
        $items = $this->itemRepo->all(['order_id' => $orderId, 'per_page' => 100])['data'] ?? [];
        $hotelCache = [];
        $roomCache  = [];
        foreach ($items as &$item) {
            $hotelId = (int) ($item['hotel_id'] ?? 0);
            $roomId  = (int) ($item['room_id'] ?? 0);
            if ($hotelId > 0 && !isset($hotelCache[$hotelId])) {
                $hotelCache[$hotelId] = $this->hotelRepo->find($hotelId);
            }
            if ($roomId > 0 && !isset($roomCache[$roomId])) {
                $roomCache[$roomId] = $this->roomRepo->find($roomId);
            }
            $item['hotel_name'] = $hotelCache[$hotelId]['name'] ?? '';
            $item['room_name']  = $roomCache[$roomId]['name']   ?? (string) ($item['name'] ?? '');

            // Số vé TÍNH PHÍ và số bé được MIỄN chỉ nằm trong pricing_snapshot
            // (order_item không có cột riêng). Nâng lên top-level để template hiển
            // thị đúng "số vé tính phí" — nếu không, đơn thật luôn ra 0.
            $snap = is_array($item['pricing_snapshot'] ?? null) ? $item['pricing_snapshot'] : [];
            if (!isset($item['billable_seats']) && isset($snap['billable_seats'])) {
                $item['billable_seats'] = (int) $snap['billable_seats'];
            }
            if (!isset($item['free_child_seats']) && isset($snap['free_child_seats'])) {
                $item['free_child_seats'] = (int) $snap['free_child_seats'];
            }
        }
        unset($item);
        return $items;
    }

    private function formatItem(array $item): array
    {
        $rawBookingType = strtolower(trim((string) (
            $item['item_type']
            ?? $item['type']
            ?? $item['booking_type']
            ?? ''
        )));
        return [
            'hotel_name'           => (string) ($item['hotel_name'] ?? ''),
            'room_name'            => (string) ($item['room_name']  ?? ''),
            'booking_type'         => $this->labelBookingType((string) ($item['booking_type'] ?? '')),
            'booking_type_raw'     => $rawBookingType,
            'quantity'             => (int) ($item['quantity'] ?? 1),
            'unit_label'           => $this->resolveItemUnitLabel($item),
            'checkin'              => (string) ($item['checkin'] ?? ''),
            'checkout'             => (string) ($item['checkout'] ?? ''),
            'nights'               => (int) ($item['nights'] ?? 0),
            'adults'               => (int) ($item['adults'] ?? 0),
            'children'             => (int) ($item['children'] ?? 0),
            'child_ages'           => $this->formatChildAges($item['child_ages'] ?? null),
            'ticket_count'         => (int) ($item['ticket_count'] ?? 0),
            'billable_seats'       => (int) ($item['billable_seats'] ?? 0),
            'free_child_seats'     => (int) ($item['free_child_seats'] ?? 0),
            'partner_name'         => (string) ($item['partner_name'] ?? ''),
            'supplier_booking_code'=> (string) ($item['supplier_booking_code'] ?? ''),
            'room_subtotal'        => Money::vnd((int) ($item['room_subtotal'] ?? 0)),
            'extra_adult_total'    => Money::vnd((int) ($item['extra_adult_total'] ?? 0)),
            'child_surcharge_total'=> Money::vnd((int) ($item['child_surcharge_total'] ?? 0)),
            'ticket_subtotal'      => Money::vnd((int) ($item['ticket_subtotal'] ?? 0)),
            'line_total'           => Money::vnd((int) ($item['line_total'] ?? 0)),
        ];
    }

    private function resolveItemUnitLabel(array $item): string
    {
        $rawType = strtolower(trim((string) (
            $item['booking_type_raw']
            ?? $item['item_type']
            ?? $item['type']
            ?? $item['booking_type']
            ?? ''
        )));
        if ($rawType === 'phòng') {
            $rawType = 'room';
        } elseif (str_starts_with($rawType, 'combo')) {
            $rawType = 'combo';
        }

        $unitParam = strtolower(trim((string) ($item['unit'] ?? $item['pricing_unit'] ?? '')));
        $rawUnit   = trim((string) ($item['unit_label'] ?? ''));
        $lowerUnit = function_exists('mb_strtolower')
            ? mb_strtolower($rawUnit, 'UTF-8')
            : strtolower($rawUnit);

        // Room lines render "đêm" ONLY when the pricing/item unit is explicitly nights.
        if (in_array($rawType, ['night', 'nights', 'room_night'], true)
            || in_array($unitParam, ['night', 'nights', 'đêm', 'dem'], true)
        ) {
            return $rawUnit !== '' ? $rawUnit : 'đêm';
        }

        if (in_array($rawType, ['ticket', 'tickets', 've', 'limousine', 'transport'], true)) {
            return ($rawUnit !== '' && $lowerUnit !== 'đêm' && $lowerUnit !== 'dem') ? $rawUnit : 'vé';
        }

        if (in_array($rawType, ['day', 'days'], true)) {
            return ($rawUnit !== '' && $lowerUnit !== 'đêm' && $lowerUnit !== 'dem') ? $rawUnit : 'ngày';
        }

        if (in_array($rawType, ['package', 'tour'], true)) {
            return ($rawUnit !== '' && $lowerUnit !== 'đêm' && $lowerUnit !== 'dem') ? $rawUnit : 'gói';
        }

        if (in_array($rawType, ['surcharge', 'extra'], true)) {
            return ($rawUnit !== '' && $lowerUnit !== 'đêm' && $lowerUnit !== 'dem') ? $rawUnit : 'suất';
        }

        if ($rawUnit !== '' && $lowerUnit !== 'đêm' && $lowerUnit !== 'dem') {
            return $rawUnit;
        }
        return 'phòng';
    }

    private function formatChildAges($raw): string
    {
        if (is_array($raw)) {
            return implode(', ', array_map('intval', $raw));
        }
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return implode(', ', array_map('intval', $decoded));
            }
            return $raw;
        }
        return '';
    }

    private function buildOrderDescription(array $items, array $order): string
    {
        $byUnit = [];
        foreach ($items as $it) {
            if (!is_array($it)) {
                continue;
            }
            $qty  = max(1, (int) ($it['quantity'] ?? 1));
            $unit = $this->resolveItemUnitLabel($it);
            $byUnit[$unit] = ($byUnit[$unit] ?? 0) + $qty;
        }
        if ($byUnit === []) {
            $qtySummary = '0× phòng';
        } else {
            $parts = [];
            foreach ($byUnit as $unit => $sumQty) {
                $parts[] = sprintf('%d× %s', $sumQty, $unit);
            }
            $qtySummary = implode(' + ', $parts);
        }

        $nights = (int) ($order['nights'] ?? 0);
        $adults = (int) ($order['adults'] ?? 0);
        $children = (int) ($order['children'] ?? 0);
        return sprintf(
            '%s — %d đêm — %d người lớn%s',
            $qtySummary,
            $nights,
            $adults,
            $children > 0 ? " + {$children} trẻ em" : ''
        );
    }

    private function labelSource(string $src): string
    {
        if ($src === '') {
            return '—';
        }
        return $this->sourceSettings->labelFor($src);
    }

    private function labelBookingType(string $type): string
    {
        return match ($type) {
            'room'  => 'Phòng',
            'combo' => 'Combo (phòng + vé)',
            default => $type,
        };
    }

    private function labelPaymentMethod(string $method): string
    {
        return match ($method) {
            'bank_transfer' => 'Chuyển khoản',
            'sepay'         => 'SePay',
            'cash'          => 'Tiền mặt',
            'manual'        => 'Thủ công',
            ''              => '—',
            default         => $method,
        };
    }

    private function labelPaymentStatus(string $s): string
    {
        return match ($s) {
            'pending' => 'Chờ thanh toán',
            'partial' => 'Đã cọc 1 phần',
            'deposit' => 'Đã cọc',
            'paid'    => 'Đã thanh toán',
            'refunded'=> 'Đã hoàn',
            ''        => '—',
            default   => $s,
        };
    }

    private function salesUserName(int $userId): string
    {
        if ($userId <= 0) return '—';
        $user = get_userdata($userId);
        return $user ? (string) $user->display_name : '—';
    }

    private function refundAmount($refund): string
    {
        if (is_array($refund)) {
            return Money::vnd((int) ($refund['refund_amount'] ?? $refund['amount'] ?? 0));
        }
        if (is_object($refund) && isset($refund->refundAmount)) {
            return Money::vnd((int) $refund->refundAmount);
        }
        return Money::vnd(0);
    }

    private function penaltyAmount($refund): string
    {
        if (is_array($refund)) {
            return Money::vnd((int) ($refund['penalty_amount'] ?? $refund['penalty'] ?? 0));
        }
        if (is_object($refund) && isset($refund->penaltyAmount)) {
            return Money::vnd((int) $refund->penaltyAmount);
        }
        return Money::vnd(0);
    }
}
