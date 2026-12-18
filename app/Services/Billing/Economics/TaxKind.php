<?php

declare(strict_types=1);

namespace App\Services\Billing\Economics;

enum TaxKind: string
{
    public function order(): int
    {
        return match ($this) {
            self::Vat => 0,
            self::Withholding => 1,
            self::AgriculturalCompensation => 2,
            self::Other => 3,
        };
    }
    case Vat = 'vat';
    case Withholding = 'withholding';
    case AgriculturalCompensation = 'agricultural_compensation';
    case Other = 'other';
}
