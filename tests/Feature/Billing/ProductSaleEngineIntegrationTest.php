<?php

namespace Tests\Feature\Billing;

use App\Livewire\Winery\Billing\ProductSale\Create;
use App\Models\Client;
use App\Models\ClientAddress;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ProductLot;
use App\Models\Tax;
use App\Models\User;
use App\Services\Billing\BillingEngineSelector;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\WineryTestCase;

class ProductSaleEngineIntegrationTest extends WineryTestCase
{
    private User $winery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->winery = $this->makeWinery();
        $this->actingAs($this->winery);
    }

    public function test_engine_off_by_default_keeps_legacy_persistence(): void
    {
        $lot = $this->lot();
        $this->save($this->item($lot, $this->tax(), '3.333', '1.0050', '10'));

        $item = $this->row('invoice_items');
        $this->assertSame('0.330', $item->discount_amount);
    }

    public function test_engine_on_persists_exact_engine_amounts_and_the_observer_does_not_overwrite_them(): void
    {
        $this->enableEngine();
        $lot = $this->lot();
        $this->save($this->item($lot, $this->tax(), '3.333', '1.0050', '10'))->assertHasNoErrors();

        $item = $this->row('invoice_items');
        $this->assertSame('3.333', $item->quantity);
        $this->assertSame('1.0050', $item->unit_price);
        $this->assertSame('3.350', $item->subtotal);
        $this->assertSame('0.340', $item->discount_amount);
        $this->assertSame('3.010', $item->tax_base);
        $this->assertSame('0.630', $item->tax_amount);
        $this->assertSame('3.640', $item->total);
    }

    public function test_header_equals_the_sum_of_persisted_lines(): void
    {
        $this->enableEngine();
        $lot = $this->lot();
        $items = array_merge($this->item($lot, $tax = $this->tax(), '0.333', '1.0000'), $this->item($this->lot(), $tax, '0.333', '1.0000'), $this->item($this->lot(), $tax, '0.333', '1.0000'));
        $this->save($items)->assertHasNoErrors();

        $invoice = $this->row('invoices');
        $sum = DB::table('invoice_items')->where('invoice_id', $invoice->id)->selectRaw('SUM(subtotal) s, SUM(discount_amount) d, SUM(tax_base) b, SUM(tax_amount) t, SUM(total) tt')->first();
        $this->assertSame('0.990', $invoice->subtotal);
        $this->assertSame('0.210', $invoice->tax_amount);
        $this->assertSame('1.200', $invoice->total_amount);
        $this->assertEquals($invoice->subtotal, $sum->s);
        $this->assertEquals($invoice->tax_base, $sum->b);
        $this->assertEquals($invoice->tax_amount, $sum->t);
        $this->assertEquals($invoice->total_amount, $sum->tt);
    }

    public function test_fractional_quantity_moves_the_exact_stock_amount(): void
    {
        $this->enableEngine();
        $lot = $this->lot(10);
        $this->save($this->item($lot, $this->tax(), '2.500', '4.2000'))->assertHasNoErrors();

        $this->assertSame('7.500', (string) $lot->fresh()->available_quantity);
        $this->assertSame('2.500', (string) $lot->fresh()->reserved_quantity);
    }

    public function test_gift_persists_zero_amounts_with_the_engine(): void
    {
        $this->enableEngine();
        $lot = $this->lot();
        $this->save($this->item($lot, $this->tax(), '6', '12.5000'), true)->assertHasNoErrors();

        $this->assertSame('0.000', $this->row('invoices')->total_amount);
        $this->assertSame('0.000', $this->row('invoice_items')->total);
        $this->assertSame('6.000', $this->row('invoice_items')->quantity);
    }

    public function test_limit_violation_creates_nothing_and_does_not_touch_stock(): void
    {
        $this->enableEngine();
        $lot = $this->lot(500);
        $this->save($this->item($lot, $this->tax(), '9999999.999', '1.0000'));

        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, InvoiceItem::count());
        $this->assertSame('500.000', (string) $lot->fresh()->available_quantity);
    }

    public function test_negative_price_is_rejected_without_writing(): void
    {
        $this->enableEngine();
        $lot = $this->lot();
        $this->save($this->item($lot, $this->tax(), '1', '-5'));

        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, InvoiceItem::count());
    }

    public function test_legacy_items_created_outside_the_flow_still_use_the_model_calculation(): void
    {
        $this->enableEngine();
        $invoice = Invoice::create(['user_id' => $this->winery->id, 'invoice_type' => 'grape_purchase', 'status' => 'draft', 'delivery_status' => 'pending', 'payment_status' => 'unpaid']);

        $item = InvoiceItem::create(['invoice_id' => $invoice->id, 'name' => 'Uva', 'concept_type' => 'other', 'quantity' => '3.333', 'unit_price' => '1.0050', 'discount_percentage' => '10', 'tax_rate' => '21']);

        $this->assertSame('0.33', number_format((float) $item->fresh()->discount_amount, 2));
        $this->assertFalse($item->economicsPrecomputed);
    }

    public function test_totals_for_the_screen_never_raise_on_invalid_typing(): void
    {
        $this->enableEngine();
        $lot = $this->lot();

        Livewire::test(Create::class)->set('items', $this->item($lot, $this->tax(), 'abc', '1'))->assertOk();
    }

    private function enableEngine(): void
    {
        config(['billing.engine_flows' => [BillingEngineSelector::PRODUCT_SALE]]);
    }

    private function save(array $items, bool $gift = false): mixed
    {
        $client = Client::create(['user_id' => $this->winery->id, 'client_type' => 'company', 'company_name' => 'Cliente S.L.', 'email' => 'c@test.com', 'active' => true]);
        $address = ClientAddress::create(['client_id' => $client->id, 'first_name' => 'T', 'address' => 'Calle 1', 'is_default' => true]);

        return Livewire::test(Create::class)
            ->set('client_id', (string) $client->id)
            ->set('client_address_id', (string) $address->id)
            ->set('order_date', '2026-10-31')
            ->set('is_gift', $gift)
            ->set('items', $items)
            ->call('save');
    }

    private function tax(int $rate = 21): Tax
    {
        return Tax::create(['name' => "IVA {$rate}%", 'code' => 'IVA', 'rate' => $rate, 'active' => true, 'is_default' => false]);
    }

    private function lot(int $available = 500): ProductLot
    {
        return ProductLot::create([
            'user_id' => $this->winery->id, 'name' => 'Rioja', 'available_quantity' => $available,
            'reserved_quantity' => 0, 'sold_quantity' => 0, 'unit' => 'botellas', 'price_per_unit' => 12.5, 'archived' => false,
        ]);
    }

    private function item(ProductLot $lot, Tax $tax, mixed $qty, mixed $price, mixed $discount = 0): array
    {
        return [[
            'wine_lot_id' => $lot->id, 'name' => 'Rioja', 'description' => '', 'sku' => '', 'quantity' => $qty,
            'available_qty' => 500, 'unit_price' => $price, 'discount_percentage' => $discount,
            'tax_id' => $tax->id, 'concept_type' => 'wine',
        ]];
    }

    private function row(string $table): object
    {
        return DB::table($table)->latest('id')->first();
    }
}
