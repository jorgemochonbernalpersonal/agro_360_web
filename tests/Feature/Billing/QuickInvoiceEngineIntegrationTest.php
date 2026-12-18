<?php

namespace Tests\Feature\Billing;

use App\Livewire\Winery\Billing\ProductSale\Index;
use App\Models\Client;
use App\Models\ClientAddress;
use App\Models\Invoice;
use App\Models\ProductLot;
use App\Models\Tax;
use App\Services\Billing\BillingEngineSelector;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\WineryTestCase;

class QuickInvoiceEngineIntegrationTest extends WineryTestCase
{
    private ProductLot $lot;

    private mixed $component;

    protected function setUp(): void
    {
        parent::setUp();
        $winery = $this->makeWinery();
        $this->actingAs($winery);
        $client = Client::create(['user_id' => $winery->id, 'client_type' => 'company', 'company_name' => 'Cliente S.L.', 'email' => 'c@test.com', 'active' => true]);
        $address = ClientAddress::create(['client_id' => $client->id, 'first_name' => 'T', 'address' => 'Calle 1', 'is_default' => true]);
        $tax = Tax::create(['name' => 'IVA 21%', 'code' => 'IVA', 'rate' => 21, 'active' => true, 'is_default' => false]);
        $this->lot = ProductLot::create(['user_id' => $winery->id, 'name' => 'Rioja', 'available_quantity' => 100, 'reserved_quantity' => 0, 'sold_quantity' => 0, 'unit' => 'botellas', 'price_per_unit' => 12.5, 'archived' => false]);
        $this->component = fn (string $qty, string $price) => Livewire::test(Index::class)
            ->set('quickClientId', (string) $client->id)
            ->set('quickClientAddressId', (string) $address->id)
            ->set('quickLotId', (string) $this->lot->id)
            ->set('quickConceptName', 'Rioja')
            ->set('quickQty', $qty)
            ->set('quickPrice', $price)
            ->set('quickTaxId', (string) $tax->id)
            ->call('confirmQuick');
    }

    public function test_invalid_numeric_text_with_the_engine_on_shows_an_error_and_writes_nothing(): void
    {
        $this->enableEngine();

        ($this->component)('1e3', '1')->assertOk();

        $this->assertSame(0, Invoice::count());
        $this->assertSame('100.000', (string) $this->lot->fresh()->available_quantity);
    }

    public function test_too_many_decimals_with_the_engine_on_are_rejected_without_writing(): void
    {
        $this->enableEngine();

        ($this->component)('1', '1.12345')->assertOk();

        $this->assertSame(0, Invoice::count());
    }

    public function test_valid_quick_invoice_with_the_engine_persists_exact_amounts_and_moves_stock(): void
    {
        $this->enableEngine();

        ($this->component)('2.500', '4.2000')->assertOk();

        $item = DB::table('invoice_items')->latest('id')->first();
        $this->assertSame('2.500', $item->quantity);
        $this->assertSame('10.500', $item->subtotal);
        $this->assertSame('2.210', $item->tax_amount);
        $this->assertSame('12.710', $item->total);
        $this->assertSame('12.710', DB::table('invoices')->latest('id')->value('total_amount'));
        $this->assertSame('97.500', (string) $this->lot->fresh()->available_quantity);
    }

    public function test_engine_off_keeps_the_legacy_quick_invoice(): void
    {
        ($this->component)('2.5', '4.2')->assertOk();

        $this->assertSame(1, Invoice::count());
        $this->assertSame('97.500', (string) $this->lot->fresh()->available_quantity);
    }

    private function enableEngine(): void
    {
        config(['billing.engine_flows' => [BillingEngineSelector::PRODUCT_SALE]]);
    }
}
