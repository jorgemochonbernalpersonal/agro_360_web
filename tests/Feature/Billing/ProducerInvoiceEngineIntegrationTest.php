<?php

namespace Tests\Feature\Billing;

use App\Livewire\Producer\Invoices\Create;
use App\Livewire\Producer\Invoices\Edit;
use App\Models\Client;
use App\Models\ClientAddress;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ProductLot;
use App\Models\Tax;
use App\Models\User;
use App\Services\Billing\BillingEngineSelector;
use App\Services\Billing\EconomicInputException;
use App\Services\ProducerInvoiceService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\ProducerTestCase;

class ProducerInvoiceEngineIntegrationTest extends ProducerTestCase
{
    private User $producer;

    private Client $client;

    private ClientAddress $address;

    protected function setUp(): void
    {
        parent::setUp();
        $this->producer = $this->makeProducer();
        $this->actingAs($this->producer);
        $this->client = Client::create(['user_id' => $this->producer->id, 'client_type' => 'company', 'company_name' => 'Cliente S.L.', 'email' => 'c@test.com', 'active' => true]);
        $this->address = ClientAddress::create(['client_id' => $this->client->id, 'first_name' => 'T', 'address' => 'Calle 1', 'is_default' => true]);
    }

    public function test_engine_off_by_default_keeps_the_legacy_calculation(): void
    {
        $this->create([$this->line($this->lot(), $this->tax(), '3', '1.0050', '10')])->assertHasNoErrors();

        $item = $this->row('invoice_items');
        $this->assertSame('0.300', $item->discount_amount);
        $this->assertSame('3.010', $item->subtotal);
        $this->assertSame('2.710', $item->tax_base);
    }

    public function test_engine_on_persists_exact_amounts_in_lines_and_header(): void
    {
        $this->enableEngine();
        $this->create([$this->line($this->lot(), $this->tax(), '3', '1.0050', '10')])->assertHasNoErrors();

        $item = $this->row('invoice_items');
        $this->assertSame('3.000', $item->quantity);
        $this->assertSame('1.0050', $item->unit_price);
        $this->assertSame('0.300', $item->discount_amount);
        $this->assertSame('3.020', $item->subtotal);
        $this->assertSame('2.720', $item->tax_base);
        $this->assertSame('0.570', $item->tax_amount);
        $this->assertSame('3.290', $item->total);
        $invoice = $this->row('invoices');
        $this->assertSame('producer_sale', $invoice->invoice_type);
        $this->assertSame('3.020', $invoice->subtotal);
        $this->assertSame('0.300', $invoice->discount_amount);
        $this->assertSame('0.570', $invoice->tax_amount);
        $this->assertSame('3.290', $invoice->total_amount);
    }

    public function test_header_is_the_sum_of_the_rounded_lines(): void
    {
        $this->enableEngine();
        $tax = $this->tax();
        $lot = $this->lot();
        $this->create([$this->line($lot, $tax, '1', '0.3330'), $this->line($lot, $tax, '1', '0.3330'), $this->line($lot, $tax, '1', '0.3330')])->assertHasNoErrors();

        $sum = DB::table('invoice_items')->whereNull('deleted_at')->sum('total');
        $this->assertSame('1.200', $this->row('invoices')->total_amount);
        $this->assertEquals(1.2, (float) $sum);
    }

    public function test_engine_on_reserves_stock_exactly_as_before(): void
    {
        $this->enableEngine();
        $lot = $this->lot(100);
        $this->create([$this->line($lot, $this->tax(), '12', '8.5')])->assertHasNoErrors();

        $lot->refresh();
        $this->assertSame('88.000', (string) $lot->available_quantity);
        $this->assertSame('12.000', (string) $lot->reserved_quantity);
    }

    public function test_scientific_notation_is_a_validation_error_on_the_field_and_writes_nothing(): void
    {
        $this->enableEngine();
        $lot = $this->lot(100);
        $this->create([$this->line($lot, $this->tax(), '1e1', '1')])->assertHasErrors(['items.0.quantity']);

        $this->assertSame(0, Invoice::count());
        $this->assertSame('100.000', (string) $lot->fresh()->available_quantity);
    }

    public function test_excess_decimals_and_negative_price_are_validation_errors(): void
    {
        $this->enableEngine();
        $this->create([$this->line($this->lot(), $this->tax(), '1.0001', '-3')])->assertHasErrors(['items.0.quantity', 'items.0.unit_price']);
        $this->assertSame(0, Invoice::count());
    }

    public function test_a_tax_missing_from_the_users_catalog_is_rejected_when_the_engine_is_on(): void
    {
        $this->enableEngine();
        $lot = $this->lot(100);
        $this->tax();
        $inactive = Tax::create(['name' => 'Retirado', 'code' => 'IVA', 'rate' => 21, 'active' => false, 'is_default' => false]);

        $this->create([$this->line($lot, $inactive, '5', '2')]);

        $this->assertSame(0, Invoice::count());
        $this->assertSame('100.000', (string) $lot->fresh()->available_quantity);
    }

    public function test_the_same_missing_tax_keeps_the_legacy_zero_percent_when_the_engine_is_off(): void
    {
        $lot = $this->lot(100);
        $this->tax();
        $inactive = Tax::create(['name' => 'Retirado', 'code' => 'IVA', 'rate' => 21, 'active' => false, 'is_default' => false]);

        $this->create([$this->line($lot, $inactive, '5', '2')])->assertHasNoErrors();

        $this->assertSame('0.000', $this->row('invoice_items')->tax_amount);
    }

    public function test_an_explicit_zero_percent_tax_is_legitimate(): void
    {
        $this->enableEngine();
        $this->create([$this->line($this->lot(), $this->tax(0), '4', '2.5')])->assertHasNoErrors();

        $this->assertSame('0.000', $this->row('invoice_items')->tax_amount);
        $this->assertSame('10.000', $this->row('invoices')->total_amount);
    }

    public function test_invalid_second_line_rolls_back_document_and_stock(): void
    {
        $this->enableEngine();
        $lot = $this->lot(100);
        $tax = $this->tax();
        $bad = $this->line($lot, $tax, '2', '1');
        $bad['tax_id'] = 999999;

        $this->create([$this->line($lot, $tax, '3', '1'), $bad]);

        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, InvoiceItem::count());
        $this->assertSame('100.000', (string) $lot->fresh()->available_quantity);
        $this->assertSame('0.000', (string) $lot->fresh()->reserved_quantity);
    }

    public function test_line_limit_violation_writes_nothing(): void
    {
        $this->enableEngine();
        $lot = $this->lot(100);
        $this->create([$this->line($lot, $this->tax(), '9999999.999', '1.0000')]);

        $this->assertSame(0, Invoice::count());
        $this->assertSame('100.000', (string) $lot->fresh()->available_quantity);
    }

    public function test_edit_with_the_engine_replaces_lines_and_restocks_correctly(): void
    {
        $this->enableEngine();
        $lot = $this->lot(100);
        $tax = $this->tax();
        $this->create([$this->line($lot, $tax, '10', '2')])->assertHasNoErrors();
        $invoice = Invoice::first();

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('items', [$this->line($lot, $tax, '4', '1.0050', '10')])
            ->call('update')
            ->assertHasNoErrors();

        $fresh = DB::table('invoices')->where('id', $invoice->id)->first();
        $this->assertSame(1, $this->liveItems($invoice)->count());
        $this->assertSame('4.020', $fresh->subtotal);
        $this->assertSame('4.380', $fresh->total_amount);
        $lot->refresh();
        $this->assertSame('96.000', (string) $lot->available_quantity);
        $this->assertSame('4.000', (string) $lot->reserved_quantity);
    }

    public function test_a_failing_engine_update_leaves_lines_and_stock_untouched(): void
    {
        $this->enableEngine();
        $lot = $this->lot(100);
        $tax = $this->tax();
        $this->create([$this->line($lot, $tax, '10', '2')])->assertHasNoErrors();
        $invoice = Invoice::first();
        $before = DB::table('invoices')->where('id', $invoice->id)->first();

        $bad = $this->line($lot, $tax, '4', '2');
        $bad['tax_id'] = 999999;
        $taxRates = Tax::all()->keyBy('id');

        try {
            app(ProducerInvoiceService::class)->updateInvoice($invoice, [], [$bad], $taxRates, $this->producer->id);
            $this->fail('Se esperaba EconomicInputException');
        } catch (EconomicInputException $e) {
            $this->assertSame('TAX_REFERENCE_INVALID', $e->errorCode);
        }

        $this->assertEquals($before, DB::table('invoices')->where('id', $invoice->id)->first());
        $this->assertSame(1, $this->liveItems($invoice)->count());
        $this->assertSame('90.000', (string) $lot->fresh()->available_quantity);
        $this->assertSame('10.000', (string) $lot->fresh()->reserved_quantity);
    }

    public function test_foreign_lot_is_still_rejected_with_the_engine_on(): void
    {
        $this->enableEngine();
        $other = $this->makeOtherProducer();
        $foreign = ProductLot::create(['user_id' => $other->id, 'name' => 'Ajeno', 'available_quantity' => 50, 'reserved_quantity' => 0, 'sold_quantity' => 0, 'unit' => 'botellas', 'price_per_unit' => 1, 'archived' => false]);

        $this->create([$this->line($foreign, $this->tax(), '5', '1')]);

        $this->assertSame(0, Invoice::count());
        $this->assertSame('50.000', (string) $foreign->fresh()->available_quantity);
    }

    public function test_engine_enabled_for_other_flows_does_not_change_the_producer(): void
    {
        config(['billing.engine_flows' => [BillingEngineSelector::PRODUCT_SALE, BillingEngineSelector::STANDARD_INVOICE]]);
        $this->create([$this->line($this->lot(), $this->tax(), '3', '1.0050', '10')])->assertHasNoErrors();

        $this->assertSame('3.010', $this->row('invoice_items')->subtotal);
    }

    private function enableEngine(): void
    {
        config(['billing.engine_flows' => [BillingEngineSelector::PRODUCER_SALE]]);
    }

    private function tax(int $rate = 21): Tax
    {
        return Tax::create(['name' => "IVA {$rate}%", 'code' => 'IVA', 'rate' => $rate, 'active' => true, 'is_default' => false]);
    }

    private function lot(int $available = 500): ProductLot
    {
        return ProductLot::create([
            'user_id' => $this->producer->id, 'name' => 'Reserva', 'available_quantity' => $available,
            'reserved_quantity' => 0, 'sold_quantity' => 0, 'unit' => 'botellas', 'price_per_unit' => 8.5, 'archived' => false,
        ]);
    }

    private function line(ProductLot $lot, Tax $tax, mixed $qty, mixed $price, mixed $discount = 0): array
    {
        return ['harvest_id' => null, 'wine_lot_id' => $lot->id, 'concept_type' => 'wine', 'name' => 'Reserva', 'description' => '', 'sku' => '',
            'quantity' => $qty, 'unit' => 'botella', 'available_qty' => 500, 'unit_price' => $price, 'discount_percentage' => $discount, 'tax_id' => $tax->id];
    }

    private function create(array $items): mixed
    {
        return Livewire::test(Create::class)
            ->set('client_id', (string) $this->client->id)
            ->set('client_address_id', (string) $this->address->id)
            ->set('invoice_date', now()->toDateString())
            ->set('delivery_note_date', now()->toDateString())
            ->set('items', $items)
            ->call('save');
    }

    private function liveItems(Invoice $invoice): \Illuminate\Support\Collection
    {
        return DB::table('invoice_items')->where('invoice_id', $invoice->id)->whereNull('deleted_at')->get();
    }

    private function row(string $table): object
    {
        return DB::table($table)->latest('id')->first();
    }
}
