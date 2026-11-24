<?php
declare(strict_types=1);

namespace Vie\Service\Order;

use Vie\Repository\ActivityLogRepository;
use Vie\Repository\OrderRepository;

final class OrderDraftService
{
    public function __construct(
        private readonly OrderRepository $orderRepo,
        private readonly ActivityLogRepository $activityRepo,
    ) {
    }

    /**
     * Lưu một đơn nháp mới (status='draft'). Không trừ kho, không sinh mã,
     * không ghi coupon, không gửi email — chỉ persist state + cột preview.
     * Nếu gắn với `booking_quote_id` đã có đơn/nháp chưa hủy → ném 409 DuplicateBookingQuoteOrderException.
     */
    public function save(array $data, int $userId, ?int $salesUserId = null): array
    {
        $quoteId = self::extractBookingQuoteId($data);
        if ($quoteId !== null) {
            $existing = $this->orderRepo->findActiveByBookingQuoteId($quoteId);
            if ($existing !== null) {
                throw new DuplicateBookingQuoteOrderException($quoteId, (int) $existing['id']);
            }
        }

        $row = $this->buildRow($data, $quoteId);
        $row['status']        = 'draft';
        $row['sales_user_id'] = $salesUserId ?? ($userId ?: null);
        $row['created_by']    = $userId ?: null;

        global $wpdb;
        $wpdb->query('START TRANSACTION');
        try {
            if ($quoteId !== null) {
                $lockedExisting = $this->orderRepo->findActiveByBookingQuoteId($quoteId, null, true);
                if ($lockedExisting !== null) {
                    throw new DuplicateBookingQuoteOrderException($quoteId, (int) $lockedExisting['id']);
                }
            }
            $order = $this->orderRepo->create($row);
            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }

        $this->activityRepo->create([
            'actor_user_id' => $userId,
            'entity_type'   => 'order_draft',
            'entity_id'     => (int) $order['id'],
            'action'        => 'draft_save',
            'before_json'   => null,
            'after_json'    => ['status' => 'draft', 'booking_quote_id' => $quoteId],
            'ip'            => $_SERVER['REMOTE_ADDR']     ?? null,
            'user_agent'    => $_SERVER['HTTP_USER_AGENT'] ?? null,
        ]);

        return $order;
    }

    /** Cập nhật nháp đang có; chỉ cho phép khi status vẫn là 'draft'. */
    public function update(int $id, array $data, int $userId): array
    {
        $existingDraft = $this->assertDraft($id);
        $quoteId = self::extractBookingQuoteId($data);
        if ($quoteId === null && !empty($existingDraft['booking_quote_id'])) {
            $quoteId = (int) $existingDraft['booking_quote_id'];
        }
        if ($quoteId !== null) {
            $conflict = $this->orderRepo->findActiveByBookingQuoteId($quoteId, $id);
            if ($conflict !== null) {
                throw new DuplicateBookingQuoteOrderException($quoteId, (int) $conflict['id']);
            }
        }

        $this->orderRepo->update($id, $this->buildRow($data, $quoteId));
        return $this->orderRepo->findOrFail($id);
    }

    /** Lấy nháp để nạp lại wizard (kèm draft_payload đã decode). */
    public function get(int $id, int $userId): array
    {
        return $this->assertDraft($id);
    }

    /** Xóa cứng nháp — nháp chưa có side-effect (kho/coupon) nên xóa thẳng. */
    public function delete(int $id): void
    {
        $this->assertDraft($id);
        $this->orderRepo->delete($id);
    }

    private function assertDraft(int $id): array
    {
        $existing = $this->orderRepo->find($id);
        if ($existing === null || ($existing['status'] ?? '') !== 'draft') {
            throw new OrderNotFoundException('Không tìm thấy đơn nháp');
        }
        return $existing;
    }

    public static function extractBookingQuoteId(array $data): ?int
    {
        if (isset($data['booking_quote_id']) && (int) $data['booking_quote_id'] > 0) {
            return (int) $data['booking_quote_id'];
        }
        $payload = is_array($data['draft_payload'] ?? null) ? $data['draft_payload'] : [];
        $candidate = $payload['booking_quote_id']
            ?? $payload['quote_id']
            ?? ($payload['wizard']['booking_quote_id'] ?? $payload['wizard']['quote_id'] ?? null);
        if ($candidate !== null && (int) $candidate > 0) {
            return (int) $candidate;
        }
        return null;
    }

    /** Map payload từ wizard sang các cột preview + draft_payload JSON. */
    private function buildRow(array $data, ?int $quoteId = null): array
    {
        $row = [
            'customer_id'    => isset($data['customer_id']) && (int) $data['customer_id'] > 0 ? (int) $data['customer_id'] : null,
            'customer_phone' => (string) ($data['customer_phone'] ?? ''),
            'customer_name'  => (string) ($data['customer_name'] ?? ''),
            'customer_email' => $data['customer_email'] ?? null,
            'source'         => (string) ($data['source'] ?? 'admin'),
            'customer_note'  => $data['customer_note'] ?? null,
            'coupon_code'    => $data['coupon_code'] ?? null,
            'checkin'        => $data['checkin']  ?? null,
            'checkout'       => $data['checkout'] ?? null,
            'nights'         => isset($data['nights'])   ? (int) $data['nights']   : null,
            'adults'         => isset($data['adults'])   ? (int) $data['adults']   : 0,
            'children'       => isset($data['children']) ? (int) $data['children'] : 0,
            'child_ages'     => $data['child_ages'] ?? null,
            'subtotal'       => isset($data['subtotal']) ? (int) $data['subtotal'] : 0,
            'discount'       => isset($data['discount']) ? (int) $data['discount'] : 0,
            'total'          => isset($data['total'])    ? (int) $data['total']    : 0,
            'draft_payload'  => $data['draft_payload'] ?? null,
        ];

        if ($quoteId !== null && $quoteId > 0) {
            $row['booking_quote_id'] = $quoteId;
        }

        return $row;
    }
}
