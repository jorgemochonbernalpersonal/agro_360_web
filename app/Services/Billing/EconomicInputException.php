<?php

namespace App\Services\Billing;

use RuntimeException;

final class EconomicInputException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly string $field,
        string $message,
    ) {
        parent::__construct($message);
    }
}
