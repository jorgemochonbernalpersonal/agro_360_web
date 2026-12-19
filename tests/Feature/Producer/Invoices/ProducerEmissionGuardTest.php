<?php

namespace Tests\Feature\Producer\Invoices;

use App\Livewire\Producer\Invoices\Edit;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoicingSetting;
use App\Models\User;
use App\Services\InvoiceEmissionGuard;
use Livewire\Livewire;
use RuntimeException;
use Tests\Feature\ProducerTestCase;

class ProducerEmissionGuardTest extends ProducerTestCase
{
    private User $producer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->producer = $this->makeProducer();
        $this->actingAs($this->producer);
    }

    public function test_emitting_a_draft_assigns_the_next_number_once(): void
    {
        $invoice = $this->draft();
        $before = $this->counter();

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->call('openInvoiceModal')
            ->call('markAsSent')
            ->assertHasNoErrors();

        $invoice->refresh();
        $this->assertSame('sent', $invoice->status);
        $this->assertMatchesRegularExpression('/^FAC-\d{4}-'.str_pad((string) $before, 4, '0', STR_PAD_LEFT).'$/', $invoice->invoice_number);
        $this->assertSame($before + 1, $this->counter());
    }

    public function test_a_stale_screen_cannot_emit_an_already_issued_invoice_again(): void
    {
        $invoice = $this->draft();

        $stale = Livewire::test(Edit::class, ['invoice' => $invoice])->call('openInvoiceModal');

        Livewire::test(Edit::class, ['invoice' => $invoice])->call('openInvoiceModal')->call('markAsSent');
        $issued = $invoice->fresh();
        $counter = $this->counter();

        $stale->call('markAsSent');

        $this->assertSame($issued->invoice_number, $invoice->fresh()->invoice_number);
        $this->assertSame($counter, $this->counter());
    }

    public function test_the_guard_rejects_an_invoice_of_another_owner_or_type(): void
    {
        $invoice = $this->draft();
        $other = $this->makeOtherProducer();

        foreach ([[$other->id, 'producer_sale'], [$this->producer->id, 'wine_sale']] as [$owner, $type]) {
            try {
                app(InvoiceEmissionGuard::class)->lockDraftForEmission($invoice->id, $owner, $type);
                $this->fail('La guardia debía rechazar la factura.');
            } catch (RuntimeException) {
                $this->assertSame('draft', $invoice->fresh()->status);
            }
        }
    }

    private function counter(): int
    {
        return (int) InvoicingSetting::getOrCreateForUser($this->producer->id)->invoice_counter;
    }

    private function draft(): Invoice
    {
        return Invoice::factory()->create([
            'user_id' => $this->producer->id,
            'client_id' => Client::factory()->create(['user_id' => $this->producer->id])->id,
            'invoice_type' => 'producer_sale',
            'status' => 'draft',
            'payment_status' => 'unpaid',
            'delivery_status' => 'pending',
            'corrective' => false,
            'corrected_invoice_id' => null,
            'invoice_number' => null,
            'subtotal' => 100, 'tax_base' => 100, 'tax_amount' => 21, 'total_amount' => 121, 'discount_amount' => 0,
        ]);
    }
}
