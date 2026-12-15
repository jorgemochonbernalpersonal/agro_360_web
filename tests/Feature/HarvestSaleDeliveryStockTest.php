<?php

namespace Tests\Feature;

use App\Livewire\Viticulturist\Billing\HarvestSale\Index;
use App\Models\Container;
use App\Models\ContainerCurrentState;
use App\Models\Harvest;
use App\Models\HarvestStock;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use Livewire\Livewire;
use Tests\Traits\CreatesDeliveryScenario;

class HarvestSaleDeliveryStockTest extends WineryTestCase
{
    use CreatesDeliveryScenario;

    private Container $container;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpScenario();
        $this->container = $this->makeContainer();
        $this->seller = User::factory()->create(['role' => User::ROLE_VITICULTURIST]);
        $this->actingAs($this->seller);
    }

    public function test_delivery_takes_the_sold_quantity_out_of_stock_exactly_once(): void
    {
        $harvest = $this->harvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);

        $this->deliver($invoice);

        $this->assertSame('delivered', $invoice->fresh()->delivery_status);
        $this->assertStock($harvest, physical: 600.0, reserved: 0.0, sold: 400.0);
        $this->assertSame(600.0, (float) $this->container->fresh()->used_capacity);
        $this->assertSame(1000.0, (float) $harvest->fresh()->total_weight);
    }

    public function test_delivery_leaves_the_reservation_of_another_invoice_untouched(): void
    {
        $harvest = $this->harvest();
        $delivered = $this->saleInvoice([[$harvest, 400]]);
        $this->saleInvoice([[$harvest, 400]]);

        $this->deliver($delivered);

        $this->assertStock($harvest, physical: 600.0, reserved: 400.0, sold: 400.0);
    }

    public function test_delivering_twice_moves_the_stock_once(): void
    {
        $harvest = $this->harvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);

        $this->deliver($invoice);
        $this->deliver($invoice);

        $this->assertStock($harvest, physical: 600.0, reserved: 0.0, sold: 400.0);
    }

    public function test_repeated_harvest_lines_and_two_harvests_are_each_counted_once(): void
    {
        [$first, $second] = [$this->harvest(), $this->harvest()];
        $invoice = $this->saleInvoice([[$first, 100], [$second, 300], [$first, 150]]);

        $this->deliver($invoice);

        $this->assertStock($first, physical: 750.0, reserved: 0.0, sold: 250.0);
        $this->assertStock($second, physical: 700.0, reserved: 0.0, sold: 300.0);
        $this->assertSame(1450.0, (float) $this->container->fresh()->used_capacity);
    }

    public function test_delivery_without_enough_reservation_changes_nothing(): void
    {
        $harvest = $this->harvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        InvoiceItem::where('invoice_id', $invoice->id)->update(['quantity' => 500]);
        $rows = HarvestStock::count();

        $this->deliver($invoice);

        $this->assertSame('pending', $invoice->fresh()->delivery_status);
        $this->assertSame($rows, HarvestStock::count());
        $this->assertSame(1000.0, (float) $this->container->fresh()->used_capacity);
    }

    public function test_a_failure_on_a_later_harvest_reverts_the_earlier_one(): void
    {
        [$first, $second] = [$this->harvest(), $this->harvest()];
        $invoice = $this->saleInvoice([[$first, 400], [$second, 300]]);
        InvoiceItem::where('invoice_id', $invoice->id)->where('harvest_id', $second->id)->update(['quantity' => 500]);
        $rows = HarvestStock::count();

        $this->deliver($invoice);

        $this->assertSame('pending', $invoice->fresh()->delivery_status);
        $this->assertSame($rows, HarvestStock::count());
        $this->assertStock($first, physical: 1000.0, reserved: 400.0, sold: 0.0);
        $this->assertStock($second, physical: 1000.0, reserved: 300.0, sold: 0.0);
        $this->assertSame(2000.0, (float) $this->container->fresh()->used_capacity);
    }

    public function test_cancelling_before_delivery_returns_the_reservation(): void
    {
        $harvest = $this->harvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);

        Livewire::test(Index::class)->call('cancel', $invoice->id);

        $this->assertSame('cancelled', $invoice->fresh()->status);
        $this->assertStock($harvest, physical: 1000.0, reserved: 0.0, sold: 0.0);
        $this->assertSame(1000.0, (float) $this->ledger($harvest)->available_qty);
    }

    public function test_a_delivered_sale_cannot_be_cancelled(): void
    {
        $harvest = $this->harvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $this->deliver($invoice);
        $rows = HarvestStock::count();

        Livewire::test(Index::class)->call('cancel', $invoice->id);

        $this->assertSame('delivered', $invoice->fresh()->delivery_status);
        $this->assertNotSame('cancelled', $invoice->fresh()->status);
        $this->assertSame($rows, HarvestStock::count());
    }

    private function deliver(Invoice $invoice): void
    {
        Livewire::test(Index::class)->call('markDelivered', $invoice->id);
    }

    private function harvest(): Harvest
    {
        return $this->makeWineryReception(['container_id' => $this->container->id]);
    }

    /** @param list<array{Harvest, int}> $lines */
    private function saleInvoice(array $lines): Invoice
    {
        $invoice = Invoice::factory()->create([
            'user_id' => $this->seller->id,
            'invoice_type' => 'harvest_sale',
            'status' => 'draft',
            'payment_status' => 'unpaid',
            'delivery_status' => 'pending',
        ]);

        foreach ($lines as [$harvest, $quantity]) {
            InvoiceItem::factory()->create([
                'invoice_id' => $invoice->id,
                'harvest_id' => $harvest->id,
                'quantity' => $quantity,
            ]);
        }

        return $invoice;
    }

    private function ledger(Harvest $harvest): HarvestStock
    {
        return HarvestStock::where('harvest_id', $harvest->id)->orderByDesc('id')->firstOrFail();
    }

    private function assertStock(Harvest $harvest, float $physical, float $reserved, float $sold): void
    {
        $ledger = $this->ledger($harvest);
        $state = ContainerCurrentState::where('harvest_id', $harvest->id)->where('container_id', $this->container->id)->firstOrFail();

        $this->assertSame($reserved, (float) $ledger->reserved_qty, 'ledger reserved');
        $this->assertSame($sold, (float) $ledger->sold_qty, 'ledger sold');
        $this->assertSame($physical, (float) $state->current_quantity, 'state physical');
    }
}
