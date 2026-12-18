<?php

namespace Tests\Feature\Billing;

use App\Livewire\Viticulturist\Invoices\Create;
use App\Livewire\Viticulturist\Invoices\Edit;
use App\Models\Client;
use App\Models\ClientAddress;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Tax;
use App\Models\User;
use App\Services\Billing\BillingEngineSelector;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\ViticulturistTestCase;

class StandardInvoiceEngineIntegrationTest extends ViticulturistTestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->makeViticulturist();
        $this->actingAs($this->owner);
    }

    public function test_engine_off_by_default_keeps_the_legacy_calculation(): void
    {
        $this->create([$this->line($this->tax(), '3.333', '1.0050', '10')])->assertHasNoErrors();

        $this->assertSame('0.330', $this->row('invoice_items')->discount_amount);
    }

    public function test_engine_on_persists_exact_amounts_with_the_net_line_subtotal_convention(): void
    {
        $this->enableEngine();
        $this->create([$this->line($this->tax(), '3.333', '1.0050', '10')])->assertHasNoErrors();

        $item = $this->row('invoice_items');
        $this->assertSame('3.333', $item->quantity);
        $this->assertSame('1.0050', $item->unit_price);
        $this->assertSame('0.340', $item->discount_amount);
        $this->assertSame('3.010', $item->subtotal);
        $this->assertSame('3.010', $item->tax_base);
        $this->assertSame('0.630', $item->tax_amount);
        $this->assertSame('3.640', $item->total);
        $invoice = $this->row('invoices');
        $this->assertSame('3.010', $invoice->subtotal);
        $this->assertSame('0.340', $invoice->discount_amount);
        $this->assertSame('0.630', $invoice->tax_amount);
        $this->assertSame('3.640', $invoice->total_amount);
    }

    public function test_float_payloads_that_are_exact_are_accepted(): void
    {
        $this->enableEngine();
        $this->create([$this->line($this->tax(), 100, 2.5)])->assertHasNoErrors();

        $this->assertSame('302.500', $this->row('invoices')->total_amount);
    }

    public function test_limit_violation_writes_nothing(): void
    {
        $this->enableEngine();
        $this->create([$this->line($this->tax(), '9999999.999', '1.0000')]);

        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, InvoiceItem::count());
    }

    public function test_invalid_input_in_the_second_line_rolls_back_the_whole_document(): void
    {
        $this->enableEngine();
        $tax = $this->tax();
        $this->create([$this->line($tax, '1', '1'), $this->line($tax, '1', '-2', 0, 'Mala')]);

        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, InvoiceItem::count());
    }

    public function test_edit_with_the_engine_recomputes_and_replaces_the_lines(): void
    {
        $this->enableEngine();
        $tax = $this->tax();
        $this->create([$this->line($tax, '1', '10')])->assertHasNoErrors();
        $invoice = Invoice::first();

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('items', [$this->line($tax, '0.333', '1.0000'), $this->line($tax, '0.333', '1.0000', 0, 'B')])
            ->call('update')
            ->assertHasNoErrors();

        $this->assertSame(2, InvoiceItem::where('invoice_id', $invoice->id)->count());
        $fresh = DB::table('invoices')->where('id', $invoice->id)->first();
        $this->assertSame('0.660', $fresh->subtotal);
        $this->assertSame('0.140', $fresh->tax_amount);
        $this->assertSame('0.800', $fresh->total_amount);
        $this->assertSame('0.400', DB::table('invoice_items')->where('invoice_id', $invoice->id)->whereNull('deleted_at')->value('total'));
    }

    public function test_historical_documents_are_not_modified_by_opening_them_with_the_engine_on(): void
    {
        $tax = $this->tax();
        $this->create([$this->line($tax, '2.500', '3.3333')])->assertHasNoErrors();
        $invoice = Invoice::first();
        $before = DB::table('invoice_items')->where('invoice_id', $invoice->id)->first();

        $this->enableEngine();
        Livewire::test(Edit::class, ['invoice' => $invoice])->assertOk();

        $this->assertEquals($before, DB::table('invoice_items')->where('invoice_id', $invoice->id)->first());
    }

    public function test_engine_on_for_standard_invoice_does_not_change_other_flows_calculation(): void
    {
        $this->enableEngine();
        $service = new \App\Services\InvoiceService;

        $line = $service->calculateVatLine(['quantity' => '3.333', 'unit_price' => '1.0050', 'discount_percentage' => '10'], $this->tax());

        $this->assertIsFloat($line['total']);
    }

    public function test_the_maximum_line_persists_and_reads_back_exactly(): void
    {
        $this->enableEngine();
        $this->create([$this->line($this->tax(), '826446.280', '10.0000')])->assertHasNoErrors();

        $item = $this->row('invoice_items');
        $this->assertSame('8264462.800', $item->subtotal);
        $this->assertSame('1735537.190', $item->tax_amount);
        $this->assertSame('9999999.990', $item->total);
        $this->assertSame('9999999.990', $this->row('invoices')->total_amount);
    }

    public function test_one_thousandth_over_the_maximum_line_is_rejected_without_writing(): void
    {
        $this->enableEngine();
        $this->create([$this->line($this->tax(), '826446.281', '10.0000')]);

        $this->assertSame(0, Invoice::count());
    }

    public function test_the_test_database_sql_mode_is_strict_enough_to_reject_silent_truncation(): void
    {
        $mode = (string) DB::selectOne('SELECT @@sql_mode AS mode')->mode;

        $this->assertStringContainsString('STRICT_TRANS_TABLES', $mode);
    }

    private function enableEngine(): void
    {
        config(['billing.engine_flows' => [BillingEngineSelector::STANDARD_INVOICE]]);
    }

    private function tax(int $rate = 21): Tax
    {
        return Tax::create(['name' => "IVA {$rate}%", 'code' => 'IVA', 'rate' => $rate, 'active' => true, 'is_default' => false]);
    }

    private function client(): Client
    {
        $client = Client::create(['user_id' => $this->owner->id, 'client_type' => 'company', 'company_name' => 'Cliente S.L.', 'email' => 'c@test.com', 'active' => true]);
        ClientAddress::create(['client_id' => $client->id, 'first_name' => 'T', 'address' => 'Calle 1', 'is_default' => true]);

        return $client->fresh('addresses');
    }

    private function line(Tax $tax, mixed $qty, mixed $price, mixed $discount = 0, string $name = 'Uva'): array
    {
        return ['id' => null, 'harvest_id' => null, 'name' => $name, 'description' => '', 'sku' => '', 'quantity' => $qty, 'unit' => 'kg',
            'unit_price' => $price, 'discount_percentage' => $discount, 'tax_id' => $tax->id, 'concept_type' => 'other'];
    }

    private function create(array $items): mixed
    {
        $client = $this->client();

        return Livewire::test(Create::class)
            ->set('client_id', $client->id)
            ->set('client_address_id', $client->addresses->first()->id)
            ->set('invoice_date', '2026-10-15')
            ->set('delivery_note_date', '2026-10-15')
            ->set('items', $items)
            ->call('save');
    }

    private function row(string $table): object
    {
        return DB::table($table)->latest('id')->first();
    }
}
