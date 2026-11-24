<?php
declare(strict_types=1);

namespace Vie\Service\BookingQuote;

use Vie\Container;
use Vie\Repository\BookingQuoteRepository;
use Vie\Repository\BookingQuotePaymentRepository;
use Vie\Repository\ActivityLogRepository;
use Vie\Repository\OrderRepository;
use Vie\Repository\RepositoryException;
use Vie\Service\Order\OrderService;
use Vie\Service\Settings\InvoiceSettings;
use Vie\Service\Pricing\PriceCalculator;
use Vie\Repository\RoomRepository;
use Vie\Repository\HotelRepository;
use Vie\Repository\CustomerRepository;
use Vie\DTO\QuoteRequest;
use Vie\Support\Money;
use Vie\Support\CostVisibility;
use Vie\Validation\Schemas\BookingQuoteValidation;

final class BookingQuoteService
{
    public function __construct(
        private readonly BookingQuoteRepository $quotes,
        private readonly BookingQuotePolicy $policy,
        private readonly InvoiceSettings $invoiceSettings,
        private readonly ?ActivityLogRepository $activityLog = null,
        private readonly ?PriceCalculator $priceCalculator = null,
        private readonly ?RoomRepository $rooms = null,
        private readonly ?HotelRepository $hotels = null,
        private readonly ?CustomerRepository $customers = null,
        private readonly ?BookingQuotePaymentRepository $payments = null,
        private readonly ?OrderRepository $orders = null,
    ) {
    }

    public function list(array $params): array
    {
        $result = $this->quotes->all($params);
        $result['data'] = array_map(fn(array $quote): array => $this->adminView($quote), $result['data']);
        return $result;
    }

    /** @throws BookingQuoteException */
    public function getAdmin(int $id, int $userId): array
    {
        $quote = $this->quotes->find($id);
        if ($quote === null) {
            throw new BookingQuoteException('Báo giá không tồn tại', 'not_found', 404);
        }
        $this->assertAccess($userId, $quote);
        return $quote;
    }

    /** @throws BookingQuoteException */
    public function createDraft(array $input, int $userId): array
    {
        $this->assertCanCreate($userId);
        $clean = BookingQuoteValidation::normalize($input);
        $base = array_merge([
            'customer_name' => '',
            'customer_phone' => '',
            'customer_email' => null,
            'customer_id' => null,
            'title' => '',
            'image_url' => null,
            'greeting' => null,
            'trip_start' => null,
            'trip_end' => null,
            'description' => null,
            'inclusions' => null,
            'exclusions' => null,
            'terms' => null,
            'contact_name' => null,
            'contact_phone' => null,
            'contact_zalo' => null,
            'lines' => [],
            'items' => [],
            'discount' => 0,
            'deposit_type' => 'percent',
            'deposit_value' => 0,
            'valid_until' => null,
        ], $clean);
        if (array_key_exists('items', $clean) && $clean['items'] === [] && !array_key_exists('lines', $clean)) {
            $base['lines'] = [];
        }
        $base = array_merge($base, $this->customerSnapshot($base));
        $base = array_merge($base, $this->reprice($base, false), [
            'sales_user_id' => $userId,
            'status' => 'draft',
            'paid_amount' => 0,
            'payment_review' => 0,
            'brand' => null,
            'published_at' => null,
        ]);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $base['public_id'] = bin2hex(random_bytes(16));
            $base['code'] = $this->newDisplayCode();
            try {
                return $this->adminView($this->quotes->create($base));
            } catch (RepositoryException $e) {
                if ($attempt === 4) {
                    throw new BookingQuoteException('Không thể tạo báo giá lúc này', 'save_failed', 500, null, $e);
                }
            }
        }

        throw new BookingQuoteException('Không thể tạo báo giá lúc này', 'save_failed', 500);
    }

    /** @throws BookingQuoteException */
    public function updateDraft(int $id, array $input, int $userId): array
    {
        $this->assertCanCreate($userId);
        $clean = BookingQuoteValidation::normalize($input);
        return $this->transaction(function () use ($id, $userId, $clean): array {
            $quote = $this->lockAccessible($id, $userId);
            if (($quote['status'] ?? '') !== 'draft') {
                throw new BookingQuoteException('Báo giá đã phát hành hoặc thu hồi không thể chỉnh sửa', 'quote_immutable', 409);
            }
            $customerChanged = array_key_exists('customer_id', $clean)
                && (int) ($clean['customer_id'] ?? 0) !== (int) ($quote['customer_id'] ?? 0);
            $customerPatch = $customerChanged ? $this->customerSnapshot(array_merge($quote, $clean)) : [];
            if (array_key_exists('items', $clean) && $clean['items'] === [] && !array_key_exists('lines', $clean)) {
                $clean['lines'] = [];
            }
            $merged = array_merge($quote, $clean, $customerPatch);
            $this->assertTripDates($merged);
            $patch = array_merge($clean, $customerPatch, $this->reprice($merged, false));
            try {
                return $this->adminView($this->quotes->updateDraftChecked($id, $patch));
            } catch (RepositoryException $e) {
                throw new BookingQuoteException('Không thể cập nhật báo giá', 'save_failed', 500, null, $e);
            }
        });
    }

    /** @throws BookingQuoteException */
    public function publish(int $id, int $userId): array
    {
        $this->assertCanCreate($userId);
        $view = $this->transaction(function () use ($id, $userId): array {
            $quote = $this->lockAccessible($id, $userId);
            if (($quote['status'] ?? '') !== 'draft') {
                throw new BookingQuoteException('Chỉ báo giá nháp mới có thể phát hành', 'invalid_quote_state', 409);
            }
            $this->assertTripDates($quote);
            $calculated = $this->reprice($quote, true);
            $quote = array_merge($quote, $calculated);
            // Re-validate persisted media at the immutable publish boundary in case
            // a legacy/import path wrote a URL before this validation existed.
            BookingQuoteValidation::normalize(['image_url' => $quote['image_url'] ?? null]);
            BookingQuoteValidation::assertPublishable($quote);
            $snapshot = array_merge($calculated, [
                'lines' => $quote['lines'] ?? [],
                'items' => $quote['items'] ?? [],
                'brand' => $this->brandSnapshot(),
                'published_at' => current_time('mysql'),
            ]);
            try {
                return $this->adminView($this->quotes->publishChecked($id, $snapshot));
            } catch (RepositoryException $e) {
                throw new BookingQuoteException('Trạng thái báo giá vừa thay đổi, vui lòng tải lại', 'quote_conflict', 409, null, $e);
            }
        });
        $this->audit($view, 'booking_quote_published', $userId, 'draft', 'published');
        return $view;
    }

    /** @throws BookingQuoteException */
    public function revoke(int $id, int $userId): array
    {
        $this->assertCanCreate($userId);
        $view = $this->transaction(function () use ($id, $userId): array {
            $quote = $this->lockAccessible($id, $userId);
            if (($quote['status'] ?? '') !== 'published') {
                throw new BookingQuoteException('Chỉ báo giá đang phát hành mới có thể thu hồi', 'invalid_quote_state', 409);
            }
            if ((int) ($quote['paid_amount'] ?? 0) > 0 || !empty($quote['payment_review'])) {
                throw new BookingQuoteException(
                    'Không thể thu hồi báo giá đã phát sinh thanh toán hoặc đang chờ đối soát',
                    'quote_has_payments',
                    409,
                );
            }
            try {
                if ($this->payments !== null) {
                    $this->payments->cancelPendingForQuote($id);
                }
                return $this->adminView($this->quotes->revokeChecked($id));
            } catch (RepositoryException $e) {
                throw new BookingQuoteException('Trạng thái báo giá vừa thay đổi, vui lòng tải lại', 'quote_conflict', 409, null, $e);
            }
        });
        $this->audit($view, 'booking_quote_revoked', $userId, 'published', 'revoked');
        return $view;
    }

    /** @throws BookingQuoteException */
    public function duplicate(int $id, int $userId): array
    {
        $this->assertCanCreate($userId);
        $source = $this->getAdmin($id, $userId);
        $editable = [];
        foreach (array_keys(BookingQuoteValidation::rules()) as $field) {
            if (array_key_exists($field, $source)) {
                $editable[$field] = $source[$field];
            }
        }
        if (!empty($editable['items']) && is_array($editable['items'])) {
            unset($editable['lines']);
        }
        if (!empty($editable['customer_id'])) {
            $linkedId = (int) $editable['customer_id'];
            if ($linkedId <= 0 || $this->customers === null || $this->customers->find($linkedId) === null) {
                $editable['customer_id'] = null;
            }
        }
        return $this->createDraft($editable, $userId);
    }

    /**
     * Build the safe payload used when an operator continues a quote in the
     * Orders wizard. This creates an order draft only: stock, coupon and
     * payment side effects happen after the operator confirms the order.
     *
     * @throws BookingQuoteException
     */
    public function orderDraftPayload(int $id, int $userId): array
    {
        $quote = $this->getAdmin($id, $userId);
        $status = (string) ($quote['status'] ?? '');
        if ($status === 'revoked') {
            throw new BookingQuoteException('Báo giá đã thu hồi, không thể tạo đơn', 'invalid_quote_state', 409);
        }
        if ($status !== 'published') {
            throw new BookingQuoteException('Báo giá nháp chưa phát hành, không thể tạo đơn', 'invalid_quote_state', 409);
        }
        if ($this->policy->effectiveStatus($quote) === 'expired') {
            throw new BookingQuoteException('Báo giá đã hết hạn, không thể tạo đơn', 'invalid_quote_state', 409);
        }

        $items = is_array($quote['items'] ?? null) ? array_values($quote['items']) : [];
        if ($items === []) {
            throw new BookingQuoteException('Báo giá chưa có lựa chọn phòng để tạo đơn', 'quote_items_required', 422, 'items');
        }

        $wizardItems = [];
        $totalAdults = 0;
        $allChildAges = [];
        $minCheckin = null;
        $maxCheckout = null;

        foreach ($items as $item) {
            if (!is_array($item) || (int) ($item['room_id'] ?? 0) <= 0) {
                throw new BookingQuoteException('Báo giá có lựa chọn phòng không hợp lệ', 'quote_items_invalid', 422, 'items');
            }
            $checkin = (string) ($item['checkin'] ?? '');
            $checkout = (string) ($item['checkout'] ?? '');
            $adults = (int) ($item['adults'] ?? 1);
            $ages = is_array($item['child_ages'] ?? null)
                ? array_values(array_map('intval', $item['child_ages']))
                : [];

            $wizardItems[] = [
                'room_id' => (int) $item['room_id'],
                'booking_type' => (string) ($item['booking_type'] ?? 'room'),
                'checkin' => $checkin,
                'checkout' => $checkout,
                'adults' => $adults,
                'child_ages' => $ages,
                'user_rooms' => (int) ($item['user_rooms'] ?? 0),
            ];

            $totalAdults += $adults;
            $allChildAges = array_merge($allChildAges, $ages);
            if ($checkin !== '' && ($minCheckin === null || $checkin < $minCheckin)) {
                $minCheckin = $checkin;
            }
            if ($checkout !== '' && ($maxCheckout === null || $checkout > $maxCheckout)) {
                $maxCheckout = $checkout;
            }
        }

        $tripStart = $minCheckin ?? (string) ($quote['trip_start'] ?? '');
        $tripEnd = $maxCheckout ?? (string) ($quote['trip_end'] ?? '');
        $startDate = $tripStart !== '' ? \DateTimeImmutable::createFromFormat('!Y-m-d', $tripStart) : false;
        $endDate = $tripEnd !== '' ? \DateTimeImmutable::createFromFormat('!Y-m-d', $tripEnd) : false;
        $nights = ($startDate !== false && $endDate !== false && $endDate >= $startDate)
            ? (int) $startDate->diff($endDate)->days
            : null;

        $quoteId = (int) $quote['id'];
        $salesUserId = (int) ($quote['sales_user_id'] ?? 0) > 0 ? (int) $quote['sales_user_id'] : null;
        $customerId = isset($quote['customer_id']) && (int) $quote['customer_id'] > 0
            ? (int) $quote['customer_id']
            : null;
        $manualDiscount = max(0, (int) ($quote['discount'] ?? 0));
        $paidAmount = max(0, (int) ($quote['paid_amount'] ?? 0));

        $acceptedReceipts = [];
        if ($paidAmount > 0 && $this->payments !== null && method_exists($this->payments, 'acceptedReceipts')) {
            try {
                foreach ($this->payments->acceptedReceipts($quoteId) as $rcpt) {
                    $acceptedReceipts[] = [
                        'receipt_id' => (int) ($rcpt['id'] ?? 0),
                        'invoice' => (string) ($rcpt['invoice'] ?? ''),
                        'transaction_id' => (string) ($rcpt['transaction_id'] ?? ''),
                        'amount' => (int) ($rcpt['received_amount'] ?? 0),
                        'paid_at' => (string) ($rcpt['paid_at'] ?? ''),
                    ];
                }
            } catch (\Throwable) {
                // Non-fatal: paid_amount on the locked/persisted quote remains included.
            }
        }

        $note = 'Tạo từ báo giá ' . (string) ($quote['code'] ?? '');
        if ($paidAmount > 0) {
            $formattedPaid = class_exists(Money::class)
                ? Money::vnd($paidAmount)
                : (number_format($paidAmount, 0, ',', '.') . ' ₫');
            $note .= sprintf(' (Đã thu trên báo giá: %s)', $formattedPaid);
        }

        return [
            'booking_quote_id' => $quoteId,
            'quote_id' => $quoteId,
            'sales_user_id' => $salesUserId,
            'customer_id' => $customerId,
            'customer_phone' => (string) ($quote['customer_phone'] ?? ''),
            'customer_name' => (string) ($quote['customer_name'] ?? ''),
            'customer_email' => !empty($quote['customer_email']) ? (string) $quote['customer_email'] : null,
            'source' => 'booking_quote',
            'customer_note' => $note,
            'checkin' => $tripStart !== '' ? $tripStart : null,
            'checkout' => $tripEnd !== '' ? $tripEnd : null,
            'nights' => $nights,
            'adults' => $totalAdults,
            'children' => count($allChildAges),
            'child_ages' => $allChildAges,
            'items' => $wizardItems,
            'subtotal' => (int) ($quote['subtotal'] ?? 0),
            'discount' => $manualDiscount,
            'manual_discount' => $manualDiscount,
            'total' => (int) ($quote['total'] ?? 0),
            'quote_paid_amount' => $paidAmount,
            'draft_payload' => [
                'booking_quote_id' => $quoteId,
                'quote_id' => $quoteId,
                'quote_code' => (string) ($quote['code'] ?? ''),
                'quote_public_id' => (string) ($quote['public_id'] ?? ''),
                'sales_user_id' => $salesUserId,
                'customer_id' => $customerId,
                'manual_discount' => $manualDiscount,
                'quote_discount' => $manualDiscount,
                'quote_paid_amount' => $paidAmount,
                'quote_remaining_amount' => $this->policy->remainingAmount($quote),
                'quote_payment_status' => $this->policy->paymentStatus($quote),
                'quote_receipts' => $acceptedReceipts,
                'wizard' => [
                    'booking_quote_id' => $quoteId,
                    'manual_discount' => $manualDiscount,
                    'quote_discount' => $manualDiscount,
                    'quote_paid_amount' => $paidAmount,
                    'sales_user_id' => $salesUserId,
                    'customer' => [
                        'id' => $customerId,
                        'customer_id' => $customerId,
                        'phone' => (string) ($quote['customer_phone'] ?? ''),
                        'name' => (string) ($quote['customer_name'] ?? ''),
                        'email' => !empty($quote['customer_email']) ? (string) $quote['customer_email'] : '',
                    ],
                    'item' => $wizardItems[0],
                    'items' => $wizardItems,
                    'couponCode' => '',
                    'source' => 'booking_quote',
                    'customerNote' => $note,
                ],
            ],
        ];
    }

    /** Generic public lookup: draft/revoked/unknown are intentionally indistinguishable. */
    public function getPublic(string $publicId): array
    {
        $quote = $this->quotes->findByPublicId(strtolower(trim($publicId)));
        if ($quote === null || !in_array(($quote['status'] ?? ''), ['published'], true)) {
            throw new BookingQuoteException('Báo giá không tồn tại', 'not_found', 404);
        }
        return $this->publicView($quote);
    }

    public function adminView(array $quote): array
    {
        $view = $quote;
        $activeOrder = $this->findActivePayableOrderForQuote($quote);
        $view['effective_status'] = $this->policy->effectiveStatus($quote);
        $view['payment_status'] = $this->policy->paymentStatus($quote);
        $view['remaining_amount'] = $this->policy->remainingAmount($quote);
        $view['due_amount'] = $this->policy->dueAmount($quote, $activeOrder);
        $view['can_checkout'] = $this->policy->canCheckout($quote, null, $activeOrder);
        $view['next_purpose'] = $this->policy->nextPurpose($quote, null, $activeOrder);
        $view['expires_at'] = $this->policy->expiresAt($quote);
        $view['public_url'] = $this->publicUrl((string) ($quote['public_id'] ?? ''));
        $view['currency'] = 'VND';
        $view['items'] = $this->safeItems($quote['items'] ?? [], true);
        $view['lines'] = $this->safeLines($quote['lines'] ?? []);
        if (($quote['status'] ?? '') === 'published') {
            $view['brand'] = $this->normalizeBrand($quote['brand'] ?? null);
        }
        return $view;
    }

    public function publicView(array $quote): array
    {
        $allowed = [
            'public_id', 'code', 'customer_name', 'title', 'image_url', 'greeting',
            'trip_start', 'trip_end', 'description', 'inclusions', 'exclusions', 'terms',
            'contact_name', 'contact_phone', 'contact_zalo', 'lines', 'discount',
            'deposit_type', 'deposit_value', 'subtotal', 'total', 'deposit_amount',
            'paid_amount', 'brand', 'items',
        ];
        $view = array_intersect_key($quote, array_flip($allowed));
        $view['brand'] = $this->normalizeBrand($quote['brand'] ?? null);
        $view['items'] = $this->safeItems($quote['items'] ?? [], false);
        $view['lines'] = $this->safeLines($quote['lines'] ?? []);
        $activeOrder = $this->findActivePayableOrderForQuote($quote);
        $view['effective_status'] = $this->policy->effectiveStatus($quote);
        $view['payment_status'] = $this->policy->paymentStatus($quote);
        $view['remaining_amount'] = $this->policy->remainingAmount($quote);
        $view['due_amount'] = $this->policy->dueAmount($quote, $activeOrder);
        $view['can_checkout'] = $this->policy->canCheckout($quote, null, $activeOrder);
        $view['next_purpose'] = $this->policy->nextPurpose($quote, null, $activeOrder);
        $view['expires_at'] = $this->policy->expiresAt($quote);
        $view['public_url'] = $this->publicUrl((string) ($quote['public_id'] ?? ''));
        $view['currency'] = 'VND';
        return $view;
    }

    private function findActivePayableOrderForQuote(array $quote): ?array
    {
        $quoteId = (int) ($quote['id'] ?? 0);
        if ($quoteId <= 0 || (string) ($quote['status'] ?? '') !== 'published' || $this->policy->dueAmount($quote) <= 0) {
            return null;
        }

        $repo = $this->orders;
        if ($repo === null) {
            $wpdb = $GLOBALS['wpdb'] ?? null;
            if (!is_object($wpdb) || !method_exists($wpdb, 'get_row') || !method_exists($wpdb, 'prepare')) {
                return null;
            }
            if (class_exists(Container::class)) {
                try {
                    $candidate = Container::get(OrderRepository::class);
                    if ($candidate instanceof OrderRepository) {
                        $repo = $candidate;
                    }
                } catch (\Throwable) {
                }
            }
            if ($repo === null && class_exists(OrderRepository::class)) {
                $repo = new OrderRepository();
            }
        }
        if ($repo === null) {
            return null;
        }

        $wpdb         = $GLOBALS['wpdb'] ?? null;
        $hasSuppress  = is_object($wpdb) && method_exists($wpdb, 'suppress_errors');
        $prevSuppress = $hasSuppress ? $wpdb->suppress_errors(true) : false;
        $savedError   = is_object($wpdb) && property_exists($wpdb, 'last_error') ? (string) $wpdb->last_error : '';
        try {
            if (class_exists(OrderService::class)) {
                return OrderService::findActivePayableOrderInRepo($repo, $quoteId);
            }
            $activeStatuses = ['pending', 'confirmed', 'completed'];
            $candidate      = $repo->findActiveByBookingQuoteId($quoteId);
            if ($candidate === null) {
                return null;
            }
            if (in_array((string) ($candidate['status'] ?? ''), $activeStatuses, true)) {
                return $candidate;
            }
            $excludedId = (int) ($candidate['id'] ?? 0);
            if ($excludedId > 0) {
                $next = $repo->findActiveByBookingQuoteId($quoteId, $excludedId);
                if ($next !== null && in_array((string) ($next['status'] ?? ''), $activeStatuses, true)) {
                    return $next;
                }
            }
            return null;
        } catch (\Throwable) {
            if (is_object($wpdb) && property_exists($wpdb, 'last_error')) {
                $wpdb->last_error = $savedError;
            }
            return null;
        } finally {
            if ($hasSuppress) {
                $wpdb->suppress_errors($prevSuppress);
            }
        }
    }

    /**
     * A selected customer is the same canonical record used by Orders. Store
     * the contact fields alongside the foreign key as a quote snapshot so a
     * later customer edit cannot silently rewrite an already issued quote.
     *
     * @return array{customer_id:int|null,customer_name?:string,customer_phone?:string,customer_email?:string|null}
     * @throws BookingQuoteException
     */
    private function customerSnapshot(array $data): array
    {
        $id = $data['customer_id'] ?? null;
        if ($id === null || $id === '') {
            return ['customer_id' => null];
        }
        $id = (int) $id;
        if ($id <= 0 || $this->customers === null) {
            throw new BookingQuoteException('Khách hàng không hợp lệ hoặc không còn tồn tại', 'customer_not_found', 422, 'customer_id');
        }
        $customer = $this->customers->find($id);
        if ($customer === null) {
            throw new BookingQuoteException('Khách hàng không tồn tại', 'customer_not_found', 422, 'customer_id');
        }
        return [
            'customer_id' => $id,
            'customer_name' => (string) ($customer['name'] ?? ''),
            'customer_phone' => (string) ($customer['phone'] ?? ''),
            'customer_email' => !empty($customer['email']) ? (string) $customer['email'] : null,
        ];
    }

    /** @return array{subtotal:int,total:int,deposit_amount:int} */
    private function calculate(array $quote, bool $strict = true): array
    {
        $lines = is_array($quote['lines'] ?? null) ? $quote['lines'] : [];
        $subtotal = 0;
        foreach ($lines as $line) {
            $lineTotal = (int) ($line['line_total'] ?? 0);
            if ($lineTotal < 0 || $lineTotal > BookingQuoteValidation::MAX_MONEY - $subtotal) {
                throw new BookingQuoteException('Tổng báo giá vượt giới hạn cho phép', 'validation_error', 422, 'lines');
            }
            $subtotal += $lineTotal;
        }
        $discount = $quote['discount'] ?? 0;
        if (!is_int($discount) || $discount < 0 || ($strict && $discount > $subtotal)) {
            throw new BookingQuoteException('Giảm giá không được vượt quá tạm tính', 'validation_error', 422, 'discount');
        }
        $effectiveDiscount = $strict ? $discount : min($discount, $subtotal);
        $rawTotal = max(0, $subtotal - $effectiveDiscount);
        // Keep the domain helper as the source of truth; the fallback only
        // supports lightweight unit harnesses that do not load the autoloader.
        $total = class_exists(Money::class) ? Money::roundVND($rawTotal) : $rawTotal;
        $type = (string) ($quote['deposit_type'] ?? 'percent');
        $value = $quote['deposit_value'] ?? 0;
        if (!is_int($value) || $value < 0) {
            throw new BookingQuoteException('Giá trị tiền cọc không hợp lệ', 'validation_error', 422, 'deposit_value');
        }
        if ($type === 'percent') {
            if ($value > 100) {
                throw new BookingQuoteException('Tỷ lệ cọc không được vượt quá 100%', 'validation_error', 422, 'deposit_value');
            }
            // Round up to the nearest VND so a positive percentage never loses a fractional đồng.
            $deposit = $value === 0 ? 0 : intdiv($total * $value + 99, 100);
        } elseif ($type === 'fixed') {
            $deposit = $strict ? $value : min($value, $total);
        } else {
            throw new BookingQuoteException('Loại tiền cọc không hợp lệ', 'validation_error', 422, 'deposit_type');
        }
        if ($deposit > $total || $deposit > BookingQuoteValidation::MAX_MONEY) {
            throw new BookingQuoteException('Tiền cọc không được vượt tổng tiền', 'validation_error', 422, 'deposit_value');
        }
        return ['subtotal' => $subtotal, 'total' => $total, 'deposit_amount' => $deposit];
    }

    /** Reprice room selections through the same server calculator used by Orders. */
    private function reprice(array $quote, bool $strict = true): array
    {
        $items = $quote['items'] ?? [];
        if (!is_array($items) || $items === []) {
            return $this->calculate($quote, $strict); // historical/manual drafts remain readable
        }
        if ($this->priceCalculator === null || $this->rooms === null || $this->hotels === null) {
            throw new BookingQuoteException('Không thể định giá lựa chọn phòng', 'save_failed', 500);
        }
        $generated = [];
        $subtotal = 0;
        foreach ($items as $index => $input) {
            try {
                $request = QuoteRequest::fromArray($input);
                $room = $this->rooms->findOrFail($request->roomId);
                $hotel = $this->hotels->findOrFail((int) $room['hotel_id']);
                $breakdown = $this->priceCalculator->quote($request, false);
                if ($breakdown->requiresQuote && $strict) {
                    throw new BookingQuoteException(
                        'Lựa chọn phòng chưa có giá hoặc tồn kho phù hợp',
                        'room_requires_quote', 422, "items.{$index}"
                    );
                }
            } catch (BookingQuoteException $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw new BookingQuoteException('Phòng không tồn tại hoặc không thể định giá', 'validation_error', 422, "items.{$index}", $e);
            }
            $snapshot = $breakdown->toArray();
            $itemSubtotal = $breakdown->requiresQuote ? 0 : $breakdown->subtotal;
            $item = array_merge($input, [
                'hotel_id' => (int) ($room['hotel_id'] ?? 0),
                'hotel_name' => (string) ($hotel['name'] ?? ''),
                'room_name' => (string) ($room['name'] ?? ''),
                'num_rooms' => $breakdown->numRooms,
                'nights' => $breakdown->nights,
                'room_subtotal' => $breakdown->requiresQuote ? 0 : $breakdown->roomSubtotal,
                'extra_adult_total' => $breakdown->requiresQuote ? 0 : $breakdown->extraAdultSubtotal,
                'child_surcharge_total' => $breakdown->requiresQuote ? 0 : $breakdown->childSurchargeTotal,
                'ticket_count' => $breakdown->seatCount,
                'billable_seats' => $breakdown->billableSeats,
                'free_child_seats' => $breakdown->freeChildSeats,
                'ticket_subtotal' => $breakdown->requiresQuote ? 0 : $breakdown->ticketSubtotal,
                'subtotal' => $itemSubtotal,
                'line_total' => $itemSubtotal,
                'requires_quote' => $breakdown->requiresQuote,
                'pricing_snapshot' => $snapshot,
            ]);
            $generated[] = $item;
            $subtotal += $itemSubtotal;
        }
        $next = array_merge($quote, ['items' => $generated]);
        $discount = $next['discount'] ?? 0;
        if (!is_int($discount) || $discount < 0 || ($strict && $discount > $subtotal)) {
            throw new BookingQuoteException('Giảm giá không được vượt quá tạm tính', 'validation_error', 422, 'discount');
        }
        $lines = array_map(static function (array $item): array {
            return [
                'label' => trim((string) ($item['hotel_name'] ?? '') . ' - ' . (string) ($item['room_name'] ?? 'Phòng')),
                'unit' => 'gói lưu trú',
                'quantity' => 1,
                'unit_price' => (int) ($item['line_total'] ?? 0),
                'line_total' => (int) ($item['line_total'] ?? 0),
                'room_id' => (int) ($item['room_id'] ?? 0),
                'hotel_id' => (int) ($item['hotel_id'] ?? 0),
                'hotel_name' => (string) ($item['hotel_name'] ?? ''),
                'room_name' => (string) ($item['room_name'] ?? ''),
                'booking_type' => (string) ($item['booking_type'] ?? 'room'),
                'checkin' => (string) ($item['checkin'] ?? ''),
                'checkout' => (string) ($item['checkout'] ?? ''),
                'adults' => (int) ($item['adults'] ?? 0),
                'child_ages' => $item['child_ages'] ?? [],
                'user_rooms' => (int) ($item['user_rooms'] ?? 0),
                'num_rooms' => (int) ($item['num_rooms'] ?? 0),
                'nights' => (int) ($item['nights'] ?? 0),
                'pricing_snapshot' => $item['pricing_snapshot'] ?? [],
            ];
        }, $generated);
        $next['lines'] = $lines;
        $next['subtotal'] = $subtotal;
        return array_merge($this->calculate($next, $strict), [
            'items' => $generated,
            'lines' => $lines,
        ]);
    }

    private function safeItems(mixed $items, bool $admin): array
    {
        if (!is_array($items)) return [];
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $allowed = [
                'room_id','hotel_id','hotel_name','room_name','booking_type','checkin','checkout',
                'adults','child_ages','user_rooms','num_rooms','nights','room_subtotal',
                'extra_adult_total','child_surcharge_total','ticket_count','billable_seats',
                'free_child_seats','ticket_subtotal','subtotal','line_total','requires_quote',
            ];
            if ($admin) $allowed[] = 'pricing_snapshot';
            $result = array_intersect_key($item, array_flip($allowed));
            if (array_key_exists('child_ages', $result)) {
                $result['child_ages'] = is_array($result['child_ages']) ? array_values($result['child_ages']) : [];
            }
            if (isset($result['pricing_snapshot'])) {
                $canViewCost = class_exists(CostVisibility::class) && function_exists('current_user_can')
                    ? CostVisibility::canView()
                    : false;
                if (!$canViewCost) {
                    $result['pricing_snapshot'] = is_array($result['pricing_snapshot'])
                        ? self::stripCostFieldsRecursive($result['pricing_snapshot'])
                        : [];
                }
            }
            $out[] = $result;
        }
        return $out;
    }

    private function safeLines(mixed $lines): array
    {
        if (!is_array($lines)) return [];
        $out = [];
        foreach ($lines as $line) {
            if (!is_array($line)) continue;
            $allowed = [
                'label','quantity','unit','unit_price','line_total','room_id','hotel_id',
                'hotel_name','room_name','booking_type','checkin','checkout','adults',
                'child_ages','user_rooms','num_rooms','nights',
            ];
            $filtered = array_intersect_key($line, array_flip($allowed));
            if (array_key_exists('child_ages', $filtered)) {
                $filtered['child_ages'] = is_array($filtered['child_ages']) ? array_values($filtered['child_ages']) : [];
            }
            $out[] = $filtered;
        }
        return $out;
    }

    private static function stripCostFieldsRecursive(array $data): array
    {
        $fields = class_exists(CostVisibility::class) ? CostVisibility::FIELDS : ['cost_total', 'profit_total'];
        foreach ($fields as $field) {
            unset($data[$field]);
        }
        foreach ($data as $key => $val) {
            if (is_array($val)) {
                $data[$key] = self::stripCostFieldsRecursive($val);
            }
        }
        return $data;
    }

    private function normalizeBrand(mixed $brand): array
    {
        $defaults = [
            'company_name' => '',
            'company_phone' => '',
            'company_email' => '',
            'company_address' => '',
            'company_tax_id' => '',
            'logo_url' => '',
        ];
        if (!is_array($brand) || $brand === []) {
            return array_merge($defaults, $this->brandSnapshot());
        }
        return array_merge($defaults, $brand);
    }

    private function assertTripDates(array $quote): void
    {
        $start = $quote['trip_start'] ?? null;
        $end = $quote['trip_end'] ?? null;
        if (is_string($start) && $start !== '' && is_string($end) && $end !== '' && $end < $start) {
            throw new BookingQuoteException('Ngày kết thúc không được trước ngày bắt đầu', 'validation_error', 422, 'trip_end');
        }
    }

    private function brandSnapshot(): array
    {
        $all = $this->invoiceSettings->all();
        $raw = get_option('vie_invoice_settings', '');
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        $raw = is_array($raw) ? $raw : [];

        $logo = (string) ($all['logo_url'] ?? '');
        if ($logo !== '') {
            try {
                $logo = (string) (BookingQuoteValidation::normalize(['image_url' => $logo])['image_url'] ?? '');
            } catch (BookingQuoteException) {
                $logo = '';
            }
        }

        $plain = static function (mixed $value): string {
            return trim(function_exists('sanitize_text_field')
                ? sanitize_text_field((string) $value)
                : strip_tags((string) $value));
        };
        return [
            'company_name' => $plain($all['company_name'] ?? ''),
            'company_phone' => $plain($all['company_phone'] ?? ''),
            // InvoiceSettings defaults to admin_email; expose it only when explicitly saved.
            'company_email' => array_key_exists('company_email', $raw) ? $plain($raw['company_email']) : '',
            'company_address' => $plain($all['company_address'] ?? ''),
            'company_tax_id' => $plain($all['company_tax_id'] ?? ''),
            'logo_url' => $logo,
        ];
    }

    private function newDisplayCode(): string
    {
        $date = function_exists('wp_date') ? wp_date('ymd') : date('ymd');
        return 'BQ-' . $date . '-' . strtoupper(bin2hex(random_bytes(3)));
    }

    private function publicUrl(string $publicId): string
    {
        $path = '/booking/' . rawurlencode($publicId);
        return function_exists('home_url') ? home_url($path) : $path;
    }

    private function assertCanCreate(int $userId): void
    {
        if ($userId <= 0 || !user_can($userId, 'vie_create_booking_quotes')) {
            throw new BookingQuoteException('Bạn không có quyền thao tác báo giá', 'forbidden', 403);
        }
    }

    private function audit(array $view, string $action, int $userId, string $before, string $after): void
    {
        if ($this->activityLog === null) {
            return;
        }
        try {
            $this->activityLog->create([
                'actor_user_id' => $userId,
                'entity_type' => 'booking_quote',
                'entity_id' => (int) ($view['id'] ?? 0),
                'action' => $action,
                'before_json' => ['status' => $before],
                'after_json' => ['status' => $after, 'code' => (string) ($view['code'] ?? '')],
                'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
            ]);
        } catch (\Throwable) {
            // Audit must not turn a committed commercial state transition into a 500.
        }
    }

    private function assertAccess(int $userId, array $quote): void
    {
        if (!$this->quotes->canUserAccess($userId, $quote)) {
            throw new BookingQuoteException('Bạn không có quyền thao tác báo giá này', 'forbidden', 403);
        }
    }

    private function lockAccessible(int $id, int $userId): array
    {
        $quote = $this->quotes->lockForUpdate($id);
        if ($quote === null) {
            throw new BookingQuoteException('Báo giá không tồn tại', 'not_found', 404);
        }
        $this->assertAccess($userId, $quote);
        return $quote;
    }

    /** @template T @param callable():T $callback @return T */
    private function transaction(callable $callback): mixed
    {
        global $wpdb;
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new BookingQuoteException('Không thể bắt đầu giao dịch dữ liệu', 'save_failed', 500);
        }
        try {
            $result = $callback();
            if ($wpdb->query('COMMIT') === false) {
                throw new BookingQuoteException('Không thể hoàn tất giao dịch dữ liệu', 'save_failed', 500);
            }
            return $result;
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            if ($e instanceof BookingQuoteException) {
                throw $e;
            }
            throw new BookingQuoteException('Không thể lưu báo giá lúc này', 'save_failed', 500, null, $e);
        }
    }
}
