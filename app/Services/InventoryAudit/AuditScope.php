<?php

namespace App\Services\InventoryAudit;

use Carbon\CarbonImmutable;

final readonly class AuditScope
{
    /** @param list<FindingCategory> $categories */
    public function __construct(
        public ?int $sellerId = null,
        public ?int $wineryId = null,
        public ?int $harvestId = null,
        public ?int $invoiceId = null,
        public ?string $from = null,
        public ?string $to = null,
        public array $categories = [],
    ) {}

    /** @param array<string, mixed> $options */
    public static function fromOptions(array $options): self
    {
        $ids = [];
        foreach (['seller', 'winery', 'harvest', 'invoice'] as $name) {
            $ids[$name] = self::positiveId($options[$name] ?? null, $name);
        }

        if (array_filter($ids) === []) {
            throw new InvalidAuditScope('Indica al menos un filtro de identidad: --seller, --winery, --harvest o --invoice.');
        }

        $from = self::date($options['from'] ?? null, 'from');
        $to = self::date($options['to'] ?? null, 'to');
        if ($from !== null && $to !== null && $from > $to) {
            throw new InvalidAuditScope('--from no puede ser posterior a --to.');
        }

        return new self($ids['seller'], $ids['winery'], $ids['harvest'], $ids['invoice'], $from, $to, self::categories($options['category'] ?? []));
    }

    /** @return array<string, mixed> */
    public function describe(): array
    {
        return [
            'seller_id' => $this->sellerId,
            'winery_id' => $this->wineryId,
            'harvest_id' => $this->harvestId,
            'invoice_id' => $this->invoiceId,
            'from' => $this->from,
            'to' => $this->to,
            'date_filter_meaning' => 'fecha de creación de la factura: selecciona qué facturas se informan; la reconstrucción usa todos los movimientos actuales de su cosecha, sin recortar por fecha y sin ser una fotografía histórica a --to',
            'categories' => array_map(fn (FindingCategory $c) => $c->value, $this->categories),
        ];
    }

    public function wants(FindingCategory $category): bool
    {
        return $this->categories === [] || in_array($category, $this->categories, true);
    }

    private static function positiveId(mixed $value, string $name): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_scalar($value) || ! ctype_digit((string) $value) || (int) $value < 1) {
            throw new InvalidAuditScope("--{$name} debe ser un identificador entero positivo.");
        }

        return (int) $value;
    }

    private static function date(mixed $value, string $name): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $parsed = is_string($value) ? CarbonImmutable::createFromFormat('!Y-m-d', $value) : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new InvalidAuditScope("--{$name} debe tener el formato AAAA-MM-DD.");
        }

        return $value;
    }

    /** @return list<FindingCategory> */
    private static function categories(mixed $raw): array
    {
        $result = [];
        foreach ((array) $raw as $value) {
            $category = FindingCategory::tryFrom(strtoupper((string) $value));
            if ($category === null) {
                throw new InvalidAuditScope("Categoría desconocida: {$value}.");
            }
            $result[] = $category;
        }

        return array_values(array_unique($result, SORT_REGULAR));
    }
}
