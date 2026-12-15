<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * La operación chocó con otra simultánea y no se aplicó. Su mensaje es público: no incluye
 * SQL ni identificadores, y el detalle técnico viaja en la excepción previa.
 */
class StockConcurrencyException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(
            __('La operación no se pudo completar porque las existencias cambiaban a la vez. Inténtalo de nuevo.'),
            0,
            $previous
        );
    }
}
