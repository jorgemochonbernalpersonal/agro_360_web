<?php

namespace Tests\Feature\Billing;

use App\Livewire\Viticulturist\Invoices\Create;
use App\Models\Client;
use App\Models\ClientAddress;
use App\Models\Invoice;
use App\Models\Tax;
use App\Services\Billing\BillingEngineSelector;
use Livewire\Livewire;
use Tests\Feature\ViticulturistTestCase;

class EconomicFormValidationTest extends ViticulturistTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->makeViticulturist());
    }

    public function test_engine_on_rejects_scientific_notation_and_excess_decimals_per_field(): void
    {
        config(['billing.engine_flows' => [BillingEngineSelector::STANDARD_INVOICE]]);

        $component = $this->create([$this->line('1e3', '1.00001', '100.5')]);

        $component->assertHasErrors(['items.0.quantity', 'items.0.unit_price', 'items.0.discount_percentage']);
        $this->assertSame(0, Invoice::count());
    }

    public function test_engine_on_rejects_four_decimal_quantity_and_negative_price(): void
    {
        config(['billing.engine_flows' => [BillingEngineSelector::STANDARD_INVOICE]]);

        $this->create([$this->line('1.0001', '-1', '0')])->assertHasErrors(['items.0.quantity', 'items.0.unit_price']);
    }

    public function test_engine_on_accepts_exact_scales(): void
    {
        config(['billing.engine_flows' => [BillingEngineSelector::STANDARD_INVOICE]]);

        $this->create([$this->line('3.333', '1.0050', '10')])->assertHasNoErrors();
        $this->assertSame(1, Invoice::count());
    }

    public function test_engine_off_keeps_the_legacy_rules_unchanged(): void
    {
        $this->create([$this->line('1e3', '1.00001', '100')])->assertHasNoErrors(['items.0.quantity', 'items.0.unit_price', 'items.0.discount_percentage']);
    }

    public function test_engine_enabled_for_another_flow_does_not_change_this_form(): void
    {
        config(['billing.engine_flows' => [BillingEngineSelector::PRODUCT_SALE]]);

        $this->create([$this->line('1e3', '1', '0')])->assertHasNoErrors(['items.0.quantity']);
    }

    private function line(mixed $qty, mixed $price, mixed $discount): array
    {
        $tax = Tax::create(['name' => 'IVA 21%', 'code' => 'IVA', 'rate' => 21, 'active' => true, 'is_default' => false]);

        return ['id' => null, 'harvest_id' => null, 'name' => 'Uva', 'description' => '', 'sku' => '', 'quantity' => $qty, 'unit' => 'kg',
            'unit_price' => $price, 'discount_percentage' => $discount, 'tax_id' => $tax->id, 'concept_type' => 'other'];
    }

    private function create(array $items): mixed
    {
        $client = Client::create(['user_id' => auth()->id(), 'client_type' => 'company', 'company_name' => 'Cliente S.L.', 'email' => 'c@test.com', 'active' => true]);
        $address = ClientAddress::create(['client_id' => $client->id, 'first_name' => 'T', 'address' => 'Calle 1', 'is_default' => true]);

        return Livewire::test(Create::class)
            ->set('client_id', $client->id)
            ->set('client_address_id', $address->id)
            ->set('invoice_date', '2026-10-15')
            ->set('delivery_note_date', '2026-10-15')
            ->set('items', $items)
            ->call('save');
    }
}
