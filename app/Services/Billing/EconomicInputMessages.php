<?php

namespace App\Services\Billing;

use App\Services\Billing\Economics\BillingArithmeticException;
use App\Services\Billing\Economics\BillingLimits;

final class EconomicInputMessages
{
    private const LABELS = [
        'quantity' => 'cantidad',
        'unit_price' => 'precio unitario',
        'discount' => 'descuento',
        'rate' => 'tipo impositivo',
        'tax_rate' => 'tipo impositivo',
        'subtotal' => 'subtotal',
        'tax_id' => 'impuesto',
    ];

    public static function for(BillingArithmeticException $e): string
    {
        $label = self::LABELS[$e->field] ?? 'valor';

        return match ($e->errorCode) {
            BillingArithmeticException::INVALID_NUMBER => "el campo {$label} no es un número válido.",
            BillingArithmeticException::FLOAT_NOT_ALLOWED,
            BillingArithmeticException::PRECISION_EXCEEDED => "el campo {$label} tiene más decimales de los admitidos.",
            BillingArithmeticException::OUT_OF_RANGE,
            BillingArithmeticException::GROSS_OVERFLOW => "el campo {$label} excede el máximo admitido.",
            BillingArithmeticException::LINE_LIMIT_EXCEEDED => 'el importe de la línea supera el máximo de '.self::euros(BillingLimits::lineMaxCents()).' €.',
            BillingArithmeticException::DOCUMENT_LIMIT_EXCEEDED => 'el total del documento supera el máximo de '.self::euros(BillingLimits::documentMaxCents()).' €.',
            BillingArithmeticException::TOO_MANY_LINES => 'el documento no puede tener más de '.BillingLimits::MAX_LINES.' líneas.',
            InvoiceEconomicsAdapter::TAX_REFERENCE_INVALID => 'el impuesto seleccionado no existe o no está disponible.',
            InvoiceEconomicsAdapter::NOT_POSITIVE => "el campo {$label} debe ser mayor que cero.",
            InvoiceEconomicsAdapter::ABOVE_MAXIMUM => "el campo {$label} supera el máximo permitido.",
            default => "el campo {$label} no puede ser negativo.",
        };
    }

    private static function euros(int $cents): string
    {
        return number_format(intdiv($cents, 100), 0, ',', '.').','.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
