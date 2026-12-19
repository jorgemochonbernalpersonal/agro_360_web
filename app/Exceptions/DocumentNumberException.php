<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class DocumentNumberException extends RuntimeException
{
    public static function noTransaction(): self
    {
        return new self(__('La numeración documental exige una transacción abierta.'));
    }

    public static function busy(Throwable $previous): self
    {
        return new self(__('La numeración estaba ocupada por otra operación. Inténtalo de nuevo.'), 0, $previous);
    }

    public static function conflict(string $number): self
    {
        return new self(__('El número :number ya existe en la serie y no se puede reutilizar. Revisa la numeración antes de continuar.', ['number' => $number]));
    }
}
