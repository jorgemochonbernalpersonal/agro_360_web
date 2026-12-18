<?php

namespace Tests\Feature\Billing;

use App\Livewire\Viticulturist\Invoices\Index;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicingSetting;
use App\Models\User;
use Livewire\Livewire;
use Tests\Feature\ViticulturistTestCase;

class IssuanceRectificationPaymentContractTest extends ViticulturistTestCase
{
    private User $owner;

    private InvoicingSetting $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->makeViticulturist();
        $this->settings = InvoicingSetting::createDefaultForUser($this->owner->id);
        $this->actingAs($this->owner);
    }

    public function test_issuing_a_draft_assigns_a_number_and_the_date_and_keeps_amounts(): void
    {
        $invoice = $this->invoiceFor($this->owner, ['status' => 'draft']);
        $counter = (int) $this->settings->fresh()->invoice_counter;

        Livewire::test(Index::class)
            ->call('openEmitirModal', $invoice->id)
            ->set('emitirDate', '2026-10-05')
            ->call('confirmEmitir');

        $invoice->refresh();
        $this->assertSame('sent', $invoice->status);
        $this->assertMatchesRegularExpression('/^FAC-\d{4}-'.str_pad((string) $counter, 4, '0', STR_PAD_LEFT).'$/', $invoice->invoice_number);
        $this->assertSame('2026-10-05', $invoice->invoice_date->toDateString());
        $this->assertEqualsWithDelta(302.5, (float) $invoice->total_amount, 0.0001);
        $this->assertSame('pending', $invoice->delivery_status);
    }

    public function test_issuing_twice_consumes_a_single_number(): void
    {
        $invoice = $this->invoiceFor($this->owner, ['status' => 'draft']);
        $before = (int) $this->settings->fresh()->invoice_counter;

        $component = Livewire::test(Index::class)
            ->call('openEmitirModal', $invoice->id)
            ->set('emitirDate', '2026-10-05')
            ->call('confirmEmitir');
        $number = $invoice->fresh()->invoice_number;

        $component->set('emitirInvoiceId', $invoice->id)->set('emitirDate', '2026-10-06')->call('confirmEmitir');

        $this->assertSame($number, $invoice->fresh()->invoice_number);
        $this->assertSame($before + 1, (int) $this->settings->fresh()->invoice_counter);
        $this->assertSame('2026-10-05', $invoice->fresh()->invoice_date->toDateString());
    }

    public function test_issuing_requires_a_date_and_leaves_the_draft_untouched(): void
    {
        $invoice = $this->invoiceFor($this->owner, ['status' => 'draft']);
        $before = (int) $this->settings->fresh()->invoice_counter;

        Livewire::test(Index::class)
            ->call('openEmitirModal', $invoice->id)
            ->set('emitirDate', '')
            ->call('confirmEmitir')
            ->assertHasErrors(['emitirDate']);

        $this->assertSame('draft', $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->invoice_number);
        $this->assertSame($before, (int) $this->settings->fresh()->invoice_counter);
    }

    public function test_a_user_cannot_issue_an_invoice_of_another_user(): void
    {
        $other = $this->makeOtherViticulturist();
        $foreign = $this->invoiceFor($other, ['status' => 'draft']);

        Livewire::test(Index::class)
            ->set('emitirInvoiceId', $foreign->id)
            ->set('emitirDate', '2026-10-05')
            ->call('confirmEmitir');

        $this->assertSame('draft', $foreign->fresh()->status);
        $this->assertNull($foreign->fresh()->invoice_number);
    }

    public function test_rectifying_a_sent_invoice_creates_a_negated_document_and_leaves_the_original_intact(): void
    {
        $original = $this->sentInvoice();
        $snapshot = $original->only(['subtotal', 'tax_amount', 'total_amount', 'status', 'invoice_number', 'payment_status']);

        Livewire::test(Index::class)
            ->call('openCorrectiveModal', $original->id)
            ->set('correctiveDate', '2026-11-02')
            ->set('correctiveReason', 'Error en el precio')
            ->call('confirmCorrective');

        $corrective = Invoice::where('corrected_invoice_id', $original->id)->firstOrFail();
        $this->assertTrue((bool) $corrective->corrective);
        $this->assertMatchesRegularExpression('/^R-2026-\d{4}$/', $corrective->invoice_number);
        $this->assertSame('sent', $corrective->status);
        $this->assertSame('unpaid', $corrective->payment_status);
        $this->assertSame('cancelled', $corrective->delivery_status);
        $this->assertEqualsWithDelta(-302.5, (float) $corrective->total_amount, 0.0001);
        $this->assertEqualsWithDelta(-250.0, (float) $corrective->subtotal, 0.0001);
        $this->assertEqualsWithDelta(-52.5, (float) $corrective->tax_amount, 0.0001);
        $this->assertStringContainsString('Error en el precio', (string) $corrective->observations);
        $this->assertSame($original->client_id, $corrective->client_id);

        $this->assertEquals($snapshot, $original->fresh()->only(array_keys($snapshot)));
    }

    public function test_rectified_lines_negate_quantity_and_amounts_and_keep_unit_price(): void
    {
        $original = $this->sentInvoice();

        Livewire::test(Index::class)
            ->call('openCorrectiveModal', $original->id)
            ->set('correctiveDate', '2026-11-02')
            ->call('confirmCorrective');

        $corrective = Invoice::where('corrected_invoice_id', $original->id)->firstOrFail();
        $sourceLine = $original->items()->first();
        $line = $corrective->items()->first();

        $this->assertSame(1, $corrective->items()->count());
        $this->assertEqualsWithDelta(-(float) $sourceLine->quantity, (float) $line->quantity, 0.0001);
        $this->assertEqualsWithDelta((float) $sourceLine->unit_price, (float) $line->unit_price, 0.0001);
        $this->assertEqualsWithDelta(-(float) $sourceLine->total, (float) $line->total, 0.0001);
        $this->assertEqualsWithDelta(-(float) $sourceLine->tax_amount, (float) $line->tax_amount, 0.0001);
    }

    public function test_an_invoice_can_only_be_rectified_once(): void
    {
        $original = $this->sentInvoice();

        $component = Livewire::test(Index::class)
            ->call('openCorrectiveModal', $original->id)
            ->set('correctiveDate', '2026-11-02')
            ->call('confirmCorrective');

        $component->set('correctiveId', $original->id)->set('correctiveDate', '2026-11-03')->call('confirmCorrective');

        $this->assertSame(1, Invoice::where('corrected_invoice_id', $original->id)->count());
    }

    public function test_drafts_and_rectifications_are_not_offered_for_rectification(): void
    {
        $draft = $this->invoiceFor($this->owner, ['status' => 'draft']);
        $original = $this->sentInvoice();
        $corrective = $this->invoiceFor($this->owner, [
            'status' => 'sent', 'corrective' => true, 'corrected_invoice_id' => $original->id, 'invoice_number' => 'R-2026-0001',
        ]);

        Livewire::test(Index::class)
            ->call('openCorrectiveModal', $draft->id)
            ->assertSet('correctiveModal', false)
            ->call('openCorrectiveModal', $corrective->id)
            ->assertSet('correctiveModal', false);

        $this->assertSame(1, Invoice::where('corrective', true)->count());
    }

    public function test_a_user_cannot_rectify_an_invoice_of_another_user(): void
    {
        $foreign = $this->invoiceFor($this->makeOtherViticulturist(), ['status' => 'sent', 'invoice_number' => 'FAC-2026-0099']);

        Livewire::test(Index::class)
            ->call('openCorrectiveModal', $foreign->id)
            ->assertSet('correctiveModal', false)
            ->set('correctiveId', $foreign->id)
            ->set('correctiveDate', '2026-11-02')
            ->call('confirmCorrective');

        $this->assertSame(0, Invoice::where('corrected_invoice_id', $foreign->id)->count());
    }

    public function test_the_rectification_series_does_not_consume_the_invoice_counter(): void
    {
        $original = $this->sentInvoice();
        $before = (int) $this->settings->fresh()->invoice_counter;

        Livewire::test(Index::class)
            ->call('openCorrectiveModal', $original->id)
            ->set('correctiveDate', '2026-11-02')
            ->call('confirmCorrective');

        $this->assertSame($before, (int) $this->settings->fresh()->invoice_counter);
    }

    public function test_marking_a_sent_invoice_as_paid_records_the_payment_date(): void
    {
        $invoice = $this->sentInvoice();

        Livewire::test(Index::class)->call('markPaid', $invoice->id);

        $this->assertSame('paid', $invoice->fresh()->payment_status);
        $this->assertNotNull($invoice->fresh()->payment_date);
    }

    public function test_a_cancelled_invoice_cannot_be_marked_as_paid(): void
    {
        $invoice = $this->invoiceFor($this->owner, ['status' => 'cancelled']);

        Livewire::test(Index::class)->call('markPaid', $invoice->id);

        $this->assertSame('unpaid', $invoice->fresh()->payment_status);
    }

    public function test_a_user_cannot_mark_an_invoice_of_another_user_as_paid(): void
    {
        $foreign = $this->invoiceFor($this->makeOtherViticulturist(), ['status' => 'sent', 'invoice_number' => 'FAC-2026-0098']);

        Livewire::test(Index::class)->call('markPaid', $foreign->id);

        $this->assertSame('unpaid', $foreign->fresh()->payment_status);
    }

    private function sentInvoice(): Invoice
    {
        $invoice = $this->invoiceFor($this->owner, ['status' => 'sent', 'invoice_number' => 'FAC-2026-0001', 'invoice_date' => '2026-10-01']);
        InvoiceItem::withoutEvents(fn () => InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'concept_type' => 'other',
            'name' => 'Servicio',
            'quantity' => 5,
            'unit_price' => 50,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'tax_rate' => 21,
            'tax_base' => 250,
            'tax_amount' => 52.5,
            'subtotal' => 250,
            'total' => 302.5,
        ]));

        return $invoice;
    }

    private function invoiceFor(User $user, array $attributes = []): Invoice
    {
        $client = Client::factory()->create(['user_id' => $user->id]);

        return Invoice::withoutEvents(fn () => Invoice::create(array_merge([
            'user_id' => $user->id,
            'client_id' => $client->id,
            'invoice_type' => 'wine_sale',
            'delivery_note_code' => 'ALB-'.uniqid(),
            'order_date' => '2026-10-01',
            'status' => 'draft',
            'payment_status' => 'unpaid',
            'delivery_status' => 'pending',
            'subtotal' => 250,
            'discount_amount' => 0,
            'tax_base' => 250,
            'tax_amount' => 52.5,
            'total_amount' => 302.5,
        ], $attributes)));
    }
}
