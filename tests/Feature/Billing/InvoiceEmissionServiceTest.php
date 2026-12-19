<?php

namespace Tests\Feature\Billing;

use App\Livewire\Viticulturist\Invoices\Edit;
use App\Livewire\Viticulturist\Invoices\Index;
use App\Models\Client;
use App\Models\ClientAddress;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceStockMovement;
use App\Models\InvoicingSetting;
use App\Models\ProductLot;
use App\Models\User;
use App\Services\Billing\InvoiceEmissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class InvoiceEmissionServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $issuer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->issuer = User::factory()->create(['role' => 'viticulturist', 'email_verified_at' => now()]);
        $this->actingAs($this->issuer);
    }

    public function test_it_issues_a_draft_with_the_next_issuer_number_and_keeps_everything_else(): void
    {
        $invoice = $this->draft();
        $before = $this->counter();
        $untouched = $this->untouchedValues($invoice);

        $issued = $this->emit($invoice);

        $this->assertSame('sent', $issued->status);
        $this->assertSame('2026-11-02', $issued->invoice_date->format('Y-m-d'));
        $this->assertMatchesRegularExpression('/^FAC-\d{4}-'.str_pad((string) $before, 4, '0', STR_PAD_LEFT).'$/', $issued->invoice_number);
        $this->assertSame($before + 1, $this->counter());
        $this->assertSame($untouched, $this->untouchedValues($invoice));
    }

    public function test_it_captures_the_billing_data_of_the_client_at_issue_time(): void
    {
        $invoice = $this->draft();
        Client::whereKey($invoice->client_id)->update(['company_name' => 'Razón vigente S.L.']);

        $this->emit($invoice);

        $this->assertSame('Razón vigente S.L.', $invoice->fresh()->billing_company_name);
    }

    public function test_it_moves_no_stock(): void
    {
        $invoice = $this->draft();
        $lot = ProductLot::create([
            'user_id' => $this->issuer->id, 'name' => 'Lote', 'unit' => 'botellas', 'status' => 'available',
            'initial_quantity' => 100, 'available_quantity' => 80, 'reserved_quantity' => 20, 'sold_quantity' => 0,
        ]);
        InvoiceItem::withoutEvents(fn () => InvoiceItem::create([
            'invoice_id' => $invoice->id, 'concept_type' => 'wine', 'wine_lot_id' => $lot->id, 'name' => 'Vino',
            'quantity' => 10, 'unit_price' => 10, 'discount_percentage' => 0, 'discount_amount' => 0, 'tax_rate' => 21,
            'tax_base' => 100, 'tax_amount' => 21, 'subtotal' => 100, 'total' => 121,
        ]));

        $this->emit($invoice);

        $this->assertEquals(20, (float) $lot->fresh()->reserved_quantity);
        $this->assertEquals(80, (float) $lot->fresh()->available_quantity);
        $this->assertSame(0, InvoiceStockMovement::count());
    }

    public function test_a_second_issue_keeps_the_number_and_the_counter(): void
    {
        $invoice = $this->draft();
        $number = $this->emit($invoice)->invoice_number;
        $counter = $this->counter();

        $this->assertRejected(fn () => $this->emit($invoice));

        $this->assertSame($number, $invoice->fresh()->invoice_number);
        $this->assertSame($counter, $this->counter());
    }

    public function test_it_rejects_another_owner_or_another_type(): void
    {
        $invoice = $this->draft();
        $stranger = User::factory()->create(['role' => 'viticulturist', 'email_verified_at' => now()]);
        $service = app(InvoiceEmissionService::class);

        $this->assertRejected(fn () => $service->emit($invoice->id, $stranger->id, '2026-11-02'));
        $this->assertRejected(fn () => $service->emit($invoice->id, $this->issuer->id, '2026-11-02', 'wine_sale'));

        $this->assertSame('draft', $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->invoice_number);
    }

    public function test_a_failure_while_saving_leaves_the_draft_and_the_counter_untouched(): void
    {
        $invoice = $this->draft();
        $before = $this->counter();
        Invoice::updated(fn () => throw new RuntimeException('fallo posterior al guardado'));

        $this->assertRejected(fn () => $this->emit($invoice), 'fallo posterior al guardado');

        $this->assertSame('draft', $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->invoice_number);
        $this->assertSame($before, $this->counter());
    }

    public function test_the_viticulturist_list_still_replaces_the_number_a_draft_carried(): void
    {
        $invoice = $this->draft(['invoice_type' => 'harvest_sale', 'invoice_number' => 'HS-2026-0007']);

        Livewire::test(Index::class)
            ->set('emitirInvoiceId', $invoice->id)
            ->set('emitirDate', '2026-11-02')
            ->call('confirmEmitir');

        $this->assertStringStartsWith('FAC-', $invoice->fresh()->invoice_number);
    }

    public function test_the_viticulturist_edit_screen_issues_through_the_same_service(): void
    {
        $invoice = $this->draft();
        $before = $this->counter();

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('invoice_date_modal', '2026-11-02')
            ->call('markAsSent');

        $this->assertSame('sent', $invoice->fresh()->status);
        $this->assertStringStartsWith('FAC-', $invoice->fresh()->invoice_number);
        $this->assertSame($before + 1, $this->counter());
    }

    private function emit(Invoice $invoice): Invoice
    {
        return app(InvoiceEmissionService::class)->emit($invoice->id, $this->issuer->id, '2026-11-02');
    }

    private function assertRejected(callable $emission, ?string $message = null): void
    {
        try {
            $emission();
        } catch (RuntimeException $e) {
            $this->assertSame($message ?? __('La factura ya no está en borrador.'), $e->getMessage());

            return;
        }

        $this->fail('La emisión debía rechazarse.');
    }

    /** @return array<string, mixed> */
    private function untouchedValues(Invoice $invoice): array
    {
        return $invoice->fresh()->only([
            'subtotal', 'discount_amount', 'tax_base', 'tax_amount', 'total_amount', 'payment_status', 'delivery_status',
        ]);
    }

    private function counter(): int
    {
        return (int) InvoicingSetting::getOrCreateForUser($this->issuer->id)->invoice_counter;
    }

    /** @param array<string, mixed> $overrides */
    private function draft(array $overrides = []): Invoice
    {
        $client = Client::factory()->create(['user_id' => $this->issuer->id, 'company_name' => 'Nombre inicial S.L.']);
        ClientAddress::create(['client_id' => $client->id, 'first_name' => 'Ana', 'address' => 'Calle 1', 'is_default' => true]);

        return Invoice::factory()->create($overrides + [
            'user_id' => $this->issuer->id,
            'client_id' => $client->id,
            'invoice_type' => 'standard',
            'status' => 'draft',
            'payment_status' => 'unpaid',
            'delivery_status' => 'pending',
            'corrective' => false,
            'corrected_invoice_id' => null,
            'invoice_number' => null,
            'subtotal' => 100, 'tax_base' => 100, 'tax_amount' => 21, 'total_amount' => 121, 'discount_amount' => 0,
        ]);
    }
}
