<?php
declare(strict_types=1);

namespace Vie\Service\Payment;

use Vie\DTO\PaymentRequest;
use Vie\Repository\ActivityLogRepository;
use Vie\Repository\OrderRepository;
use Vie\Repository\PaymentLogRepository;
use Vie\Service\HookRegistry;
use Vie\Service\Settings\SepaySettings;

if (!class_exists(PaymentException::class)) {
    require_once __DIR__ . '/PaymentException.php';
}
if (!class_exists(IdempotencyConflictException::class)) {
    require_once __DIR__ . '/IdempotencyConflictException.php';
}
if (!class_exists(OrderNotPayableException::class)) {
    require_once __DIR__ . '/OrderNotPayableException.php';
}

final class PaymentLedger
{
    public function __construct(
        private readonly OrderRepository $orderRepo,
        private readonly PaymentLogRepository $paymentRepo,
        private readonly ActivityLogRepository $activityRepo,
        private readonly SepaySettings $settings,
    ) {
    }

    /**
     * Public entry — mở TX riêng. Dùng cho REST / webhook.
     */
    public function record(PaymentRequest $req, bool $isManual = false): array
    {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        try {
            $result = $this->recordInTx($req, $isManual);
            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
        $this->fireHooksAfterCommit($result);
        return $result;
    }

    /**
     * Caller-managed TX. Hooks KHÔNG fire ở đây — caller phải fire sau commit
     * qua fireHooksAfterCommit($result).
     */
    public function recordInTx(PaymentRequest $req, bool $isManual = false): array
    {
        // 1. Lock order row (SELECT ... FOR UPDATE) inside active TX
        $order = $this->lockOrderForUpdate($req->orderId);
        if ($order === null) {
            throw new PaymentException("Đơn hàng #{$req->orderId} không tồn tại");
        }

        // 2. Idempotency pre-check (before status/balance checks so replays return duplicate_ignored)
        if ($req->gateway !== null && $req->transactionId !== null) {
            $existing = $this->findByGatewayTxId($req->gateway, $req->transactionId);
            if ($existing !== null) {
                throw new IdempotencyConflictException((int) $existing['id']);
            }
        }

        // 3. Validate order status and balance under row lock
        $orderStatus       = (string) ($order['status'] ?? '');
        $total             = (int) ($order['total'] ?? 0);
        $orderPaidSnapshot = max(0, (int) ($order['paid_amount'] ?? 0));
        $beforeTotals      = $this->computeLedgerTotals($req->orderId);
        $unloggedBaseline  = max(0, $orderPaidSnapshot - $beforeTotals['net_paid']);
        $currentNetPaid    = max(0, $unloggedBaseline + $beforeTotals['net_paid']);

        if ($orderStatus === 'draft') {
            throw new OrderNotPayableException(
                'order_cancelled_manual_review',
                'Không thể ghi nhận giao dịch thanh toán cho đơn nháp'
            );
        }

        $isGateway = !$isManual && (
            $req->gateway !== null
            || $req->webhookEventId !== null
            || $req->rawPayload !== null
        );

        if (in_array($req->type, ['deposit', 'payment'], true)) {
            if (in_array($orderStatus, ['cancelled', 'no_show'], true)) {
                throw new OrderNotPayableException(
                    'order_cancelled_manual_review',
                    'Đơn hàng không ở trạng thái cho phép thu tiền'
                );
            }
            if ($isGateway) {
                $remaining = max(0, $total - $currentNetPaid);
                if ($remaining <= 0 || $req->amount > $remaining) {
                    throw new OrderNotPayableException(
                        'amount_mismatch',
                        'Số tiền giao dịch vượt quá số tiền còn phải thu của đơn hàng'
                    );
                }
            }
        } elseif (in_array($req->type, ['refund', 'void'], true)) {
            if ($req->amount > $currentNetPaid) {
                throw new OrderNotPayableException(
                    'exceeds_refundable_amount',
                    sprintf(
                        'Số tiền hoàn/hủy (%d) vượt quá số tiền đã thanh toán có thể hoàn (%d)',
                        $req->amount,
                        $currentNetPaid
                    )
                );
            }
        }

        // 4. Insert payment_log
        try {
            $payment = $this->paymentRepo->create($req->toRow());
        } catch (\Throwable $e) {
            // UNIQUE(gateway, transaction_id) safety net — race vượt pre-check
            if ($req->gateway !== null && $req->transactionId !== null) {
                $existing = $this->findByGatewayTxId($req->gateway, $req->transactionId);
                if ($existing !== null) {
                    throw new IdempotencyConflictException((int) $existing['id']);
                }
            }
            $cid = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(8));
            error_log(sprintf('[vie][cid:%s] PaymentLedger::recordInTx: %s', $cid, $e->getMessage()));
            throw new PaymentException('Không thể ghi nhận giao dịch thanh toán, vui lòng thử lại.', 0, $e);
        }

        // 5. Recompute paid_amount & refund totals from ledger
        $afterTotals = $this->computeLedgerTotals($req->orderId);
        $paidAmount  = max(0, $unloggedBaseline + $afterTotals['net_paid']);

        // 6. Derive payment_status (including 'refunded' on full refund) & manage paid_at
        $paymentStatus = $this->derivePaymentStatus($paidAmount, $total, $afterTotals['refund_total']);

        $autoConfirmed = false;
        $update = [
            'paid_amount'    => $paidAmount,
            'payment_status' => $paymentStatus,
        ];
        if ($paymentStatus === 'paid') {
            if (empty($order['paid_at'])) {
                $update['paid_at'] = current_time('mysql');
            }
        } else {
            $update['paid_at'] = null;
        }

        // 7. Auto-confirm via CAS updateIfStatus('pending') to prevent duplicate ORDER_CONFIRMED
        if ($paymentStatus === 'paid' && $orderStatus === 'pending' && $this->settings->autoConfirmOnPaid()) {
            $casPatch = $update + [
                'status'       => 'confirmed',
                'confirmed_at' => current_time('mysql'),
            ];
            if ($this->orderRepo->updateIfStatus($req->orderId, 'pending', $casPatch)) {
                $autoConfirmed = true;
                $updatedOrder  = $this->orderRepo->findOrFail($req->orderId);
            } else {
                $latest = $this->lockOrderForUpdate($req->orderId);
                $latestStatus = (string) ($latest['status'] ?? '');
                if (in_array($latestStatus, ['cancelled', 'no_show', 'draft'], true)) {
                    throw new OrderNotPayableException(
                        'order_cancelled_manual_review',
                        'Đơn hàng đã chuyển sang trạng thái không thể thu tiền'
                    );
                }
                $updatedOrder = $this->orderRepo->update($req->orderId, $update);
            }
        } else {
            $updatedOrder = $this->orderRepo->update($req->orderId, $update);
        }

        // 8. Activity log
        $this->activityRepo->create([
            'actor_user_id' => $req->createdBy ?? 0,
            'entity_type'   => 'payment_log',
            'entity_id'     => (int) $payment['id'],
            'action'        => 'create',
            'before_json'   => null,
            'after_json'    => [
                'type'           => $req->type,
                'amount'         => $req->amount,
                'method'         => $req->method,
                'gateway'        => $req->gateway,
                'transaction_id' => $req->transactionId,
                'paid_amount'    => $paidAmount,
                'payment_status' => $paymentStatus,
                'auto_confirmed' => $autoConfirmed,
            ],
        ]);

        return [
            'payment'        => $payment,
            'order'          => $updatedOrder,
            'paid_amount'    => $paidAmount,
            'payment_status' => $paymentStatus,
            'auto_confirmed' => $autoConfirmed,
        ];
    }

    /**
     * Caller phải gọi method này SAU khi outer TX commit.
     */
    public function fireHooksAfterCommit(array $result): void
    {
        // Internal quote-to-order credit transfers must NOT trigger PAYMENT_LOGGED
        // (customer already received quote payment confirmation; avoid duplicate paid email).
        $gateway = (string) ($result['payment']['gateway'] ?? '');
        if ($gateway !== 'quote_transfer') {
            do_action(
                HookRegistry::PAYMENT_LOGGED,
                (int) $result['payment']['id'],
                $result['payment'],
                $result['order'],
            );
        }
        if (!empty($result['auto_confirmed'])) {
            do_action(
                HookRegistry::ORDER_CONFIRMED,
                (int) $result['order']['id'],
                $result['order'],
            );
        }
    }

    private function lockOrderForUpdate(int $orderId): ?array
    {
        if (method_exists($this->orderRepo, 'findForUpdate')) {
            /** @var ?array $locked */
            $locked = $this->orderRepo->findForUpdate($orderId);
            return $locked;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'vie_order';
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d FOR UPDATE", $orderId),
            ARRAY_A
        );
        return is_array($row) ? $row : null;
    }

    private function findByGatewayTxId(string $gateway, string $txId): ?array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'vie_payment_log';
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE gateway = %s AND transaction_id = %s LIMIT 1",
                $gateway,
                $txId
            ),
            ARRAY_A
        );
        return $row !== null ? $row : null;
    }

    /**
     * @return array{gross_paid:int,refund_total:int,void_total:int,net_paid:int}
     */
    private function computeLedgerTotals(int $orderId): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'vie_payment_log';
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT
                    COALESCE(SUM(CASE WHEN type IN ('deposit','payment') THEN amount ELSE 0 END), 0) AS gross_paid,
                    COALESCE(SUM(CASE WHEN type = 'refund' THEN amount ELSE 0 END), 0) AS refund_total,
                    COALESCE(SUM(CASE WHEN type = 'void' THEN amount ELSE 0 END), 0) AS void_total
                 FROM {$table}
                 WHERE order_id = %d",
                $orderId
            ),
            ARRAY_A
        );
        $gross  = (int) ($row['gross_paid'] ?? 0);
        $refund = (int) ($row['refund_total'] ?? 0);
        $void   = (int) ($row['void_total'] ?? 0);

        return [
            'gross_paid'   => $gross,
            'refund_total' => $refund,
            'void_total'   => $void,
            'net_paid'     => $gross - $refund - $void,
        ];
    }

    private function derivePaymentStatus(int $paid, int $total, int $refundTotal = 0): string
    {
        // Đơn 0đ (mã giảm 100%): không có gì để thu → luôn paid, kể cả sau void/refund.
        if ($total <= 0) {
            return 'paid';
        }
        if ($paid <= 0) {
            return $refundTotal > 0 ? 'refunded' : 'pending';
        }
        if ($paid < $total) {
            return 'partial';
        }
        return 'paid';
    }
}
