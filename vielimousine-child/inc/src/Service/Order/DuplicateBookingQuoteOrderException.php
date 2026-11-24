<?php
declare(strict_types=1);

namespace Vie\Service\Order;

final class DuplicateBookingQuoteOrderException extends OrderException
{
    public readonly int $httpStatus;
    public readonly string $errorCode;

    public function __construct(
        public readonly int $bookingQuoteId,
        public readonly ?int $existingOrderId = null,
        string $message = 'Báo giá này đã có đơn hàng hoặc đơn nháp đang hoạt động, không thể tạo trùng.',
    ) {
        $this->httpStatus = 409;
        $this->errorCode  = 'booking_quote_already_converted';
        parent::__construct($message, 409);
    }
}
