<?php

declare(strict_types=1);

namespace App\Services\Billing\Economics;

enum TaxEffect: string
{
    public function order(): int
    {
        return $this === self::Add ? 0 : 1;
    }
    case Add = 'add';
    case Subtract = 'subtract';
}
