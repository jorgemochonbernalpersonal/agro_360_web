<?php

namespace Tests\Feature\Billing;

use App\Livewire\Viticulturist\Invoices\Edit as ViticulturistEdit;
use App\Livewire\Viticulturist\Invoices\Index;
use App\Livewire\Winery\Billing\ProductSale\Edit as WineryEdit;
use App\Models\ClientAddress;
use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReviewFindingsTest extends TestCase
{
    use CreatesLotInvoices, RefreshDatabase;

    public function test_cancelling_the_delivery_of_a_rectified_invoice_releases_nothing_again(): void
    {
        $this->actingAsIssuer('producer');
        $invoice = $this->lotInvoice('producer_sale', ['status' => 'sent', 'invoice_number' => 'FAC-2026-0900']);
        Livewire::test(Index::class)->call('openCorrectiveModal', $invoice->id)->call('confirmCorrective');
        $this->assertLot(available: 90, reserved: 10, sold: 0);

        Livewire::test(ViticulturistEdit::class, ['invoice' => $invoice->fresh()])
            ->set('delivery_status', 'cancelled')
            ->call('saveStatuses')
            ->call('confirmDeliveryStatus');

        $this->assertSame('pending', $invoice->fresh()->delivery_status);
        $this->assertLot(available: 90, reserved: 10, sold: 0);
    }

    /** @return array<string, array{string, string}> */
    public static function deliveredDrafts(): array
    {
        return [
            'cancelar venta del productor' => ['producer_sale', 'cancel'],
            'eliminar venta de vino' => ['wine_sale', 'delete'],
        ];
    }

    #[DataProvider('deliveredDrafts')]
    public function test_a_delivered_sale_cannot_be_withdrawn_from_the_general_list(string $type, string $action): void
    {
        $this->actingAsIssuer('producer');
        $invoice = $this->lotInvoice($type, ['delivery_status' => 'delivered']);

        Livewire::test(Index::class)->call($action, $invoice->id);

        $this->assertSame('draft', $invoice->fresh()?->status);
        $this->assertLot(available: 80, reserved: 20, sold: 0);
    }

    public function test_the_general_screen_does_not_rewrite_a_sale_with_wine_lots(): void
    {
        $this->actingAsIssuer('producer');
        $invoice = $this->lotInvoice('wine_sale');
        $invoice->update(['client_address_id' => ClientAddress::create([
            'client_id' => $invoice->client_id, 'first_name' => 'Test', 'address' => 'Calle Uno 1', 'is_default' => true,
        ])->id]);

        Livewire::test(ViticulturistEdit::class, ['invoice' => $invoice->fresh()])
            ->set('items.0.concept_type', 'other')
            ->call('update');

        $this->assertSame([$this->lot->id], $invoice->items()->pluck('wine_lot_id')->all());
    }

    public function test_a_stale_payment_stops_the_delivery_before_any_movement(): void
    {
        $this->actingAsIssuer('winery');
        $invoice = $this->lotInvoice('wine_sale');
        $stale = Livewire::test(WineryEdit::class, ['id' => $invoice->id])
            ->set('payment_status', 'overdue')
            ->set('delivery_status', 'delivered')
            ->call('saveStatuses');
        Invoice::findOrFail($invoice->id)->update(['payment_status' => 'paid']);

        $stale->call('confirmDeliveryStatus');

        $this->assertSame('pending', $invoice->fresh()->delivery_status);
        $this->assertSame('paid', $invoice->fresh()->payment_status);
        $this->assertLot(available: 80, reserved: 20, sold: 0);
        $stale->assertSet('payment_status', 'paid');
    }

    public function test_a_screen_without_remembered_statuses_saves_nothing(): void
    {
        $this->actingAsIssuer('winery');
        $invoice = $this->lotInvoice('wine_sale');
        $component = new WineryEdit;
        $component->invoice = $invoice;
        $component->delivery_status = 'in_transit';
        $component->payment_status = 'overdue';

        $component->saveStatuses();

        $this->assertSame('pending', $invoice->fresh()->delivery_status);
        $this->assertSame('unpaid', $invoice->fresh()->payment_status);
    }
}
