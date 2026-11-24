<?php
declare(strict_types=1);

namespace Vie\Service\Payment;

if (!class_exists(PaymentException::class)) {
    require_once __DIR__ . '/PaymentException.php';
}

final class OrderNotPayableException extends PaymentException
{
    public function __construct(
        public readonly string $reasonCode,
        string $message,
    ) {
        parent::__construct($message);
    }
}
