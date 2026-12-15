<?php

namespace App\Services\InventoryAudit;

final readonly class Finding
{
    /**
     * @param list<int>          $itemIds
     * @param list<int>          $movementIds
     * @param list<string>       $evidence
     * @param list<string>       $limitations
     * @param array<string, int> $laterActivity
     */
    public function __construct(
        public FindingCategory $category,
        public string $code,
        public Certainty $certainty,
        public string $reason,
        public string $recommendation,
        public ?int $sellerId = null,
        public ?int $harvestId = null,
        public ?int $invoiceId = null,
        public ?int $containerId = null,
        public array $itemIds = [],
        public array $movementIds = [],
        public ?int $ledgerDifferenceMilli = null,
        public ?int $physicalDifferenceMilli = null,
        public array $evidence = [],
        public array $limitations = [],
        public bool $reconstructionUnambiguous = true,
        public array $laterActivity = [],
        public ?int $reservationDeficitMilli = null,
        public ?string $physicalMeaning = null,
    ) {}

    /** Identity of the finding: the same fact is never counted twice. */
    public function key(): string
    {
        return implode('|', [$this->category->value, $this->code, $this->invoiceId, $this->harvestId, $this->containerId]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'category' => $this->category->value,
            'code' => $this->code,
            'certainty' => $this->certainty->value,
            'seller_id' => $this->sellerId,
            'harvest_id' => $this->harvestId,
            'invoice_id' => $this->invoiceId,
            'container_id' => $this->containerId,
            'invoice_item_ids' => $this->itemIds,
            'movement_ids' => $this->movementIds,
            'ledger_difference_kg' => $this->ledgerDifferenceMilli === null ? null : StockQuantity::kg($this->ledgerDifferenceMilli),
            'physical_difference_kg' => $this->physicalDifferenceMilli === null ? null : StockQuantity::kg($this->physicalDifferenceMilli),
            'physical_difference_meaning' => $this->physicalMeaning,
            'reservation_deficit_kg' => $this->reservationDeficitMilli === null ? null : StockQuantity::kg($this->reservationDeficitMilli),
            'reconstruction_unambiguous' => $this->reconstructionUnambiguous,
            'later_activity' => $this->laterActivity,
            'evidence' => $this->evidence,
            'reason' => $this->reason,
            'limitations' => $this->limitations,
            'recommendation' => $this->recommendation,
        ];
    }
}
