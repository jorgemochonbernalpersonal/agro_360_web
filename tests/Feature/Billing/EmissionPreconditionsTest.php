<?php

namespace Tests\Feature\Billing;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoicingSetting;
use App\Models\User;
use App\Services\Billing\InvoiceEmissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class EmissionPreconditionsTest extends TestCase
{
    use RefreshDatabase;

    private User $issuer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->issuer = User::factory()->create(['role' => 'producer', 'email_verified_at' => now()]);
        $this->actingAs($this->issuer);
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function incompatibleDrafts(): array
    {
        return [
            'entrega cancelada' => [['delivery_status' => 'cancelled'], 'entrega cancelada'],
            'liquidación de uva' => [['invoice_type' => 'grape_purchase', 'invoice_number' => 'GP-2026-0001'], 'liquidaciones de uva'],
        ];
    }

    #[DataProvider('incompatibleDrafts')]
    public function test_an_incompatible_draft_is_not_issued(array $attributes, string $reason): void
    {
        $invoice = $this->draft($attributes);
        $counter = $this->counter();

        try {
            app(InvoiceEmissionService::class)->emit($invoice->id, $this->issuer->id, '2026-11-02');
            $this->fail('El borrador incompatible se emitió.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
        }

        $this->assertSame('draft', $invoice->fresh()->status);
        $this->assertSame($invoice->invoice_number, $invoice->fresh()->invoice_number);
        $this->assertSame($counter, $this->counter());
    }

    public function test_a_delivered_draft_can_still_be_invoiced(): void
    {
        $invoice = $this->draft(['delivery_status' => 'delivered']);

        app(InvoiceEmissionService::class)->emit($invoice->id, $this->issuer->id, '2026-11-02');

        $this->assertSame('sent', $invoice->fresh()->status);
    }

    private function counter(): int
    {
        return (int) InvoicingSetting::getOrCreateForUser($this->issuer->id)->fresh()->invoice_counter;
    }

    private function draft(array $attributes): Invoice
    {
        return Invoice::factory()->create($attributes + [
            'user_id' => $this->issuer->id,
            'client_id' => Client::factory()->create(['user_id' => $this->issuer->id])->id,
            'status' => 'draft',
            'delivery_status' => 'pending',
            'invoice_number' => null,
        ]);
    }
}
