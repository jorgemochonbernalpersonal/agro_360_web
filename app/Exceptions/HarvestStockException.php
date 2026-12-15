<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A stock operation that would be impossible or cannot be proven from the recorded stock.
 * The exception message carries ids and figures for the owner's own screens; API responses use publicMessage.
 */
class HarvestStockException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $field,
        public readonly string $publicMessage,
    ) {
        parent::__construct($message);
    }

    public static function capacity(string $message): self
    {
        return new self($message, 'container_id', __('El contenedor no tiene capacidad suficiente para esta operación.'));
    }

    public static function unaccountable(string $message): self
    {
        return new self($message, 'stock', __('La operación no se puede acreditar con las existencias registradas de esta cosecha. Revisa su libro de stock, ventas y reservas.'));
    }
}
