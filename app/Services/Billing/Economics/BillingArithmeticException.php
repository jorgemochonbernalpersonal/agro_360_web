<?php

declare(strict_types=1);

namespace App\Services\Billing\Economics;

use DomainException;

final class BillingArithmeticException extends DomainException
{
    public const INVALID_NUMBER = 'INVALID_NUMBER';

    public const FLOAT_NOT_ALLOWED = 'FLOAT_NOT_ALLOWED';

    public const PRECISION_EXCEEDED = 'PRECISION_EXCEEDED';

    public const OUT_OF_RANGE = 'OUT_OF_RANGE';

    public const GROSS_OVERFLOW = 'GROSS_OVERFLOW';

    public const LINE_LIMIT_EXCEEDED = 'LINE_LIMIT_EXCEEDED';

    public const DOCUMENT_LIMIT_EXCEEDED = 'DOCUMENT_LIMIT_EXCEEDED';

    public const TOO_MANY_LINES = 'TOO_MANY_LINES';

    public const INTEGER_OVERFLOW = 'INTEGER_OVERFLOW';

    public const INVARIANT_VIOLATED = 'INVARIANT_VIOLATED';

    public function __construct(
        public readonly string $errorCode,
        public readonly string $field,
        public readonly array $context = [],
    ) {
        parent::__construct($errorCode.' ['.$field.']'.($context === [] ? '' : ' '.json_encode($context)));
    }

    public static function raise(string $errorCode, string $field, array $context = []): never
    {
        throw new self($errorCode, $field, $context);
    }
}
