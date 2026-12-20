<?php

namespace Tests\Feature\Billing;

use App\Livewire\Viticulturist\Invoices\Edit;
use App\Livewire\Viticulturist\Invoices\Index;
use App\Models\ClientAddress;
use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InvoiceContextIntegrityTest extends TestCase
{
    use CreatesLotInvoices, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsIssuer('producer');
    }

    /** @return array<string, array{string}> */
    public static function withdrawals(): array
    {
        return ['cancelar' => ['cancel'], 'eliminar' => ['delete']];
    }

    #[DataProvider('withdrawals')]
    public function test_withdrawing_a_producer_draft_from_the_general_list_releases_its_lot(string $action): void
    {
        $invoice = $this->lotInvoice('producer_sale');

        Livewire::test(Index::class)->call($action, $invoice->id);

        $this->assertLot(available: 90, reserved: 10, sold: 0);
    }

    #[DataProvider('withdrawals')]
    public function test_withdrawing_after_a_cancelled_delivery_releases_nothing_again(string $action): void
    {
        $invoice = $this->lotInvoice('producer_sale', ['delivery_status' => 'cancelled']);

        Livewire::test(Index::class)->call($action, $invoice->id);

        $this->assertLot(available: 80, reserved: 20, sold: 0);
    }

    /** @return array<string, array{string, float, float, float}> */
    public static function rectifiedDeliveries(): array
    {
        return [
            'pendiente' => ['pending', 90, 10, 0],
            'entregada' => ['delivered', 90, 20, 0],
            'cancelada' => ['cancelled', 80, 20, 0],
        ];
    }

    #[DataProvider('rectifiedDeliveries')]
    public function test_rectifying_from_the_general_list_returns_the_lot_once(
        string $delivery,
        float $available,
        float $reserved,
        float $sold,
    ): void {
        if ($delivery === 'delivered') {
            $this->lot->update(['sold_quantity' => 10, 'available_quantity' => 80, 'reserved_quantity' => 20]);
        }
        $invoice = $this->lotInvoice('producer_sale', [
            'status' => 'sent', 'invoice_number' => 'FAC-2026-0900', 'delivery_status' => $delivery,
        ]);

        Livewire::test(Index::class)
            ->call('openCorrectiveModal', $invoice->id)
            ->call('confirmCorrective');

        $this->assertTrue(Invoice::where('corrected_invoice_id', $invoice->id)->exists());
        $this->assertLot($available, $reserved, $sold);
    }

    public function test_a_delivery_confirmed_from_the_general_screen_moves_the_lot(): void
    {
        $invoice = $this->lotInvoice('producer_sale');

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('delivery_status', 'delivered')
            ->call('saveStatuses')
            ->call('confirmDeliveryStatus');

        $this->assertSame('delivered', $invoice->fresh()->delivery_status);
        $this->assertLot(available: 80, reserved: 10, sold: 10);
    }

    #[DataProvider('withdrawals')]
    public function test_a_harvest_sale_is_only_withdrawn_from_its_own_screen(string $action): void
    {
        $invoice = $this->lotInvoice('harvest_sale');

        Livewire::test(Index::class)->call($action, $invoice->id);

        $this->assertSame('draft', $invoice->fresh()?->status);
    }

    public function test_the_general_screen_cannot_change_the_delivery_of_a_harvest_sale(): void
    {
        $invoice = $this->lotInvoice('harvest_sale');

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('delivery_status', 'delivered')
            ->call('saveStatuses')
            ->call('confirmDeliveryStatus');

        $this->assertSame('pending', $invoice->fresh()->delivery_status);
    }

    /** @return array<string, array{?string, string}> */
    public static function editedLines(): array
    {
        return [
            'factura propia' => [null, 'Cambiada'],
            'venta del productor' => ['producer_sale', 'Vino'],
            'venta de cosecha' => ['harvest_sale', 'Vino'],
            'liquidación de uva' => ['grape_purchase', 'Vino'],
        ];
    }

    #[DataProvider('editedLines')]
    public function test_the_general_screen_only_rewrites_the_lines_of_its_own_documents(?string $type, string $expected): void
    {
        $invoice = $this->lotInvoice((string) $type, ['invoice_type' => $type]);
        $invoice->items()->update(['concept_type' => 'other', 'wine_lot_id' => null]);
        $invoice->update(['client_address_id' => ClientAddress::create([
            'client_id' => $invoice->client_id, 'first_name' => 'Test', 'address' => 'Calle Uno 1', 'is_default' => true,
        ])->id]);

        Livewire::test(Edit::class, ['invoice' => $invoice->fresh()])
            ->set('items.0.name', 'Cambiada')
            ->call('update')
            ->assertHasNoErrors();

        $this->assertSame([$expected], $invoice->items()->pluck('name')->all());
    }

    public function test_a_paid_wine_sale_draft_cannot_be_cancelled_from_the_general_list(): void
    {
        $invoice = $this->lotInvoice('wine_sale', ['payment_status' => 'paid', 'payment_date' => now()]);

        Livewire::test(Index::class)->call('cancel', $invoice->id);

        $this->assertSame('draft', $invoice->fresh()->status);
        $this->assertLot(available: 80, reserved: 20, sold: 0);
    }
}
