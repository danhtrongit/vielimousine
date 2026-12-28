<?php
declare(strict_types=1);

namespace Vie\Service\Auth\ApiKey;

/** Khóa API được gửi lên nhưng không dùng được. */
final class ApiKeyException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
