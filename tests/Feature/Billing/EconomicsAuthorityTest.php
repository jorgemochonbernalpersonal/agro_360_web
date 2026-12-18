<?php

namespace Tests\Feature\Billing;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use App\Services\Billing\BillingEngineSelector;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EconomicsAuthorityTest extends TestCase
{
    use RefreshDatabase;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->winery()->create();
        $this->invoice = Invoice::create(['user_id' => $user->id, 'invoice_type' => 'standard', 'status' => 'draft', 'delivery_status' => 'pending', 'payment_status' => 'unpaid']);
        config(['billing.engine_flows' => [BillingEngineSelector::PRODUCT_SALE]]);
    }

    public function test_the_marker_cannot_be_set_by_mass_assignment(): void
    {
        $item = $this->invoice->items()->make($this->attributes() + ['economicsPrecomputed' => true]);

        $this->assertFalse($item->economicsPrecomputed);
    }

    public function test_a_request_style_payload_cannot_skip_the_recalculation(): void
    {
        $item = $this->invoice->items()->make($this->attributes() + ['economicsPrecomputed' => true, 'total' => '9999.000']);
        $this->invoice->items()->save($item);

        $this->assertSame('3.280', $item->fresh()->total);
    }

    public function test_persist_line_clears_the_marker_after_saving(): void
    {
        $item = app(InvoiceService::class)->persistLine($this->invoice, $this->engineAttributes(), BillingEngineSelector::PRODUCT_SALE);

        $this->assertFalse($item->economicsPrecomputed);
    }

    public function test_persist_line_keeps_the_engine_amounts_and_does_not_leak_to_the_next_line(): void
    {
        $service = app(InvoiceService::class);
        $first = $service->persistLine($this->invoice, $this->engineAttributes(), BillingEngineSelector::PRODUCT_SALE);
        $second = $this->invoice->items()->create($this->attributes());

        $this->assertSame('2.720', $first->fresh()->tax_base);
        $this->assertSame('2.710', $second->fresh()->tax_base);
    }

    public function test_updating_an_unrelated_column_does_not_recalculate_the_engine_amounts(): void
    {
        $item = app(InvoiceService::class)->persistLine($this->invoice, $this->engineAttributes(), BillingEngineSelector::PRODUCT_SALE);

        InvoiceItem::find($item->id)->update(['description' => 'nota']);

        $row = InvoiceItem::find($item->id);
        $this->assertSame('2.720', $row->tax_base);
        $this->assertSame('3.290', $row->total);
    }

    public function test_changing_an_economic_input_still_recalculates_with_the_model_formula(): void
    {
        $item = $this->invoice->items()->create($this->attributes());

        InvoiceItem::find($item->id)->update(['quantity' => '4.000']);

        $this->assertSame('3.620', InvoiceItem::find($item->id)->tax_base);
    }

    public function test_the_marker_is_not_a_persisted_attribute(): void
    {
        $item = app(InvoiceService::class)->persistLine($this->invoice, $this->engineAttributes(), BillingEngineSelector::PRODUCT_SALE);

        $this->assertArrayNotHasKey('economicsPrecomputed', $item->fresh()->getAttributes());
    }

    private function attributes(): array
    {
        return ['name' => 'Vino', 'concept_type' => 'wine', 'quantity' => '3.000', 'unit_price' => '1.0050', 'discount_percentage' => '10.00', 'tax_rate' => '21.00'];
    }

    private function engineAttributes(): array
    {
        return $this->attributes() + ['subtotal' => '3.020', 'discount_amount' => '0.300', 'tax_base' => '2.720', 'tax_amount' => '0.570', 'total' => '3.290'];
    }
}
