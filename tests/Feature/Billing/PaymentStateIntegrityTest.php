<?php

namespace Tests\Feature\Billing;

use App\Livewire\Producer\Invoices\Edit as ProducerEdit;
use App\Livewire\Viticulturist\Invoices\Edit as ViticulturistEdit;
use App\Livewire\Winery\Billing\ProductSale\Edit as WineryEdit;
use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentStateIntegrityTest extends TestCase
{
    use CreatesLotInvoices, RefreshDatabase;

    /** @return array<string, array{string, class-string, string}> */
    public static function screens(): array
    {
        return [
            'productor' => ['producer', ProducerEdit::class, 'producer_sale'],
            'viticultor' => ['producer', ViticulturistEdit::class, 'producer_sale'],
            'bodega' => ['winery', WineryEdit::class, 'wine_sale'],
        ];
    }

    #[DataProvider('screens')]
    public function test_a_stale_screen_does_not_overwrite_a_payment_it_did_not_touch(string $role, string $screen, string $type): void
    {
        [$invoice, $stale] = $this->staleScreen($role, $screen, $type);
        $this->collect($invoice);

        $stale->set('delivery_status', 'in_transit')->call('saveStatuses');

        $this->assertPaid($invoice);
        $this->assertSame('in_transit', $invoice->fresh()->delivery_status);
        $stale->assertSet('payment_status', 'paid');
    }

    #[DataProvider('screens')]
    public function test_a_stale_screen_cannot_replace_a_newer_payment_state(string $role, string $screen, string $type): void
    {
        [$invoice, $stale] = $this->staleScreen($role, $screen, $type);
        $this->collect($invoice);

        $stale->set('payment_status', 'overdue')->call('saveStatuses');

        $this->assertPaid($invoice);
        $stale->assertSet('payment_status', 'paid');
    }

    #[DataProvider('screens')]
    public function test_a_stale_screen_does_not_undo_a_newer_transit(string $role, string $screen, string $type): void
    {
        [$invoice, $stale] = $this->staleScreen($role, $screen, $type);
        Invoice::whereKey($invoice->id)->update(['delivery_status' => 'in_transit']);

        $stale->set('payment_status', 'overdue')->call('saveStatuses');

        $this->assertSame('in_transit', $invoice->fresh()->delivery_status);
        $this->assertSame('overdue', $invoice->fresh()->payment_status);
    }

    #[DataProvider('screens')]
    public function test_a_fresh_screen_can_still_revert_a_payment(string $role, string $screen, string $type): void
    {
        [$invoice, $component] = $this->staleScreen($role, $screen, $type);

        $component->set('payment_status', 'paid')->set('payment_date', '2026-10-01')->call('saveStatuses');
        $component->set('payment_status', 'unpaid')->call('saveStatuses');

        $this->assertSame('unpaid', $invoice->fresh()->payment_status);
        $this->assertNull($invoice->fresh()->payment_date);
    }

    public function test_saving_the_lines_of_a_stale_wine_sale_keeps_the_payment(): void
    {
        [$invoice, $stale] = $this->staleScreen('winery', WineryEdit::class, 'wine_sale');
        $this->collect($invoice);

        $stale->set('observations', 'Nota')->call('save')->assertHasNoErrors();

        $this->assertSame('Nota', $invoice->fresh()->observations);
        $this->assertPaid($invoice);
    }

    /**
     * @param class-string $screen
     *
     * @return array{Invoice, Testable}
     */
    private function staleScreen(string $role, string $screen, string $type): array
    {
        $this->actingAsIssuer($role);
        $invoice = $this->lotInvoice($type);
        $parameters = $screen === WineryEdit::class ? ['id' => $invoice->id] : ['invoice' => $invoice];

        return [$invoice, Livewire::test($screen, $parameters)];
    }

    private function collect(Invoice $invoice): void
    {
        $invoice->fresh()->update(['payment_status' => 'paid', 'payment_date' => '2026-10-05', 'payment_type' => 'cash']);
    }

    private function assertPaid(Invoice $invoice): void
    {
        $persisted = $invoice->fresh();

        $this->assertSame(
            ['paid', '2026-10-05', 'cash'],
            [$persisted->payment_status, $persisted->payment_date?->format('Y-m-d'), $persisted->payment_type],
        );
    }
}
