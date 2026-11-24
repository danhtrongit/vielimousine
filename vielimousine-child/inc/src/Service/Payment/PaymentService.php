<?php
declare(strict_types=1);

namespace Vie\Service\Payment;

use Vie\DTO\PaymentRequest;
use Vie\Validation\Schemas\PaymentEntryValidation;

final class PaymentService
{
    private const ALLOWED_TYPES   = ['deposit', 'payment', 'refund', 'void'];
    private const ALLOWED_METHODS = ['sepay', 'bank_transfer', 'cash', 'manual'];

    public function __construct(
        private readonly PaymentLedger $ledger,
    ) {
    }

    /**
     * Manual entry by admin/sales (deposit/payment/refund/void).
     */
    public function manualEntry(PaymentRequest $req): array
    {
        if (!in_array($req->type, self::ALLOWED_TYPES, true)) {
            throw new PaymentException("Loại giao dịch không hợp lệ: {$req->type}");
        }
        if ($req->amount <= 0) {
            throw new PaymentException('Số tiền phải lớn hơn 0');
        }
        if (!in_array($req->method, self::ALLOWED_METHODS, true)) {
            throw new PaymentException("Phương thức không hợp lệ: {$req->method}");
        }

        $paidAt = $req->paidAt;
        if ($paidAt === null || trim($paidAt) === '') {
            $paidAt = function_exists('current_time') ? current_time('mysql') : date('Y-m-d H:i:s');
        } else {
            $normalizedPaidAt = class_exists(PaymentEntryValidation::class)
                ? PaymentEntryValidation::normalizePaidAt($paidAt)
                : $paidAt;
            if ($normalizedPaidAt === null) {
                throw new PaymentException('Thời gian thanh toán không đúng định dạng hợp lệ');
            }
            $paidAt = $normalizedPaidAt;
        }

        $createdBy = $req->createdBy;
        if ($createdBy === null && function_exists('get_current_user_id')) {
            $uid = (int) get_current_user_id();
            $createdBy = $uid > 0 ? $uid : null;
        }

        if ($paidAt !== $req->paidAt || $createdBy !== $req->createdBy) {
            $req = new PaymentRequest(
                orderId:        $req->orderId,
                type:           $req->type,
                amount:         $req->amount,
                method:         $req->method,
                gateway:        $req->gateway,
                transactionId:  $req->transactionId,
                note:           $req->note,
                paidAt:         $paidAt,
                createdBy:      $createdBy,
                rawPayload:     $req->rawPayload,
                webhookEventId: $req->webhookEventId,
            );
        }

        return $this->ledger->record($req, true);
    }
}
