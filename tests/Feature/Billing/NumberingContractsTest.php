<?php

namespace Tests\Feature\Billing;

use App\Livewire\Viticulturist\Invoices\Edit;
use App\Livewire\Viticulturist\Invoices\Index;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicingSetting;
use App\Models\User;
use App\Models\WineryViticulturist;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Feature\ViticulturistTestCase;

class NumberingContractsTest extends ViticulturistTestCase
{
    private User $owner;

    private InvoicingSetting $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->makeViticulturist();
        $this->settings = InvoicingSetting::createDefaultForUser($this->owner->id);
    }

    public function test_emission_continues_from_the_configured_counter_and_leaves_existing_numbers_untouched(): void
    {
        $this->actingAs($this->owner);
        $this->settings->update(['invoice_counter' => 57]);
        $old = [$this->invoiceFor(['status' => 'sent', 'invoice_number' => 'FAC-2024-0009']), $this->invoiceFor(['status' => 'sent', 'invoice_number' => 'LEGACY/7'])];
        $draft = $this->invoiceFor(['status' => 'draft']);

        $this->emit($draft, '2026-10-05');

        $this->assertMatchesRegularExpression('/^FAC-\d{4}-0057$/', $draft->fresh()->invoice_number);
        $this->assertSame(58, (int) $this->settings->fresh()->invoice_counter);
        $this->assertSame(['FAC-2024-0009', 'LEGACY/7'], array_map(fn ($invoice) => $invoice->fresh()->invoice_number, $old));
    }

    public function test_a_failure_while_issuing_rolls_back_the_counter_and_leaves_the_draft_untouched(): void
    {
        $this->actingAs($this->owner);
        $draft = $this->invoiceFor(['status' => 'draft']);
        $before = (int) $this->settings->fresh()->invoice_counter;
        Invoice::updating(fn () => throw new \RuntimeException('forced failure'));

        $this->emit($draft, '2026-10-05');

        $this->assertSame($before, (int) $this->settings->fresh()->invoice_counter);
        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertNull($draft->fresh()->invoice_number);
    }

    public function test_diagnostic_issued_number_takes_its_year_from_the_current_date_not_from_the_invoice_date(): void
    {
        $this->actingAs($this->owner);
        $draft = $this->invoiceFor(['status' => 'draft']);

        $this->emit($draft, '2020-12-31');

        $this->assertStringContainsString((string) now()->year, $draft->fresh()->invoice_number);
        $this->assertSame('2020-12-31', $draft->fresh()->invoice_date->toDateString());
    }

    public function test_diagnostic_edit_screen_issues_through_a_direct_call_even_if_the_invoice_is_already_issued(): void
    {
        $this->actingAs($this->owner);
        $issued = $this->invoiceFor(['status' => 'sent', 'invoice_number' => 'FAC-2026-0050', 'invoice_date' => '2026-10-01']);
        $before = (int) $this->settings->fresh()->invoice_counter;

        Livewire::test(Edit::class, ['invoice' => $issued])->set('invoice_date_modal', '2026-11-01')->call('markAsSent');

        if (getenv('CONCURRENCY_VERBOSE')) {
            fwrite(STDERR, "\nedit on issued (was FAC-2026-0050): number {$issued->fresh()->invoice_number}, counter consumed ".((int) $this->settings->fresh()->invoice_counter - $before));
        }
        $this->assertSame('sent', $issued->fresh()->status);
    }

    public function test_acceptance_issuing_an_already_issued_invoice_keeps_its_number_and_consumes_none(): void
    {
        $this->markTestIncomplete('Desired behavior pending U5-B: Edit::markAsSent does not re-check the persisted status.');

        $this->actingAs($this->owner);
        $issued = $this->invoiceFor(['status' => 'sent', 'invoice_number' => 'FAC-2026-0050', 'invoice_date' => '2026-10-01']);
        $before = (int) $this->settings->fresh()->invoice_counter;

        Livewire::test(Edit::class, ['invoice' => $issued])->set('invoice_date_modal', '2026-11-01')->call('markAsSent');

        $this->assertSame('FAC-2026-0050', $issued->fresh()->invoice_number);
        $this->assertSame($before, (int) $this->settings->fresh()->invoice_counter);
    }

    public function test_diagnostic_rectification_with_a_gap_in_the_series_fails_without_partial_documents(): void
    {
        $this->actingAs($this->owner);
        $original = $this->sentInvoiceWithLine();
        foreach (['R-2026-0001', 'R-2026-0003'] as $number) {
            $this->invoiceFor(['status' => 'sent', 'corrective' => true, 'invoice_number' => $number, 'invoice_date' => '2026-05-01']);
        }
        $total = Invoice::count();

        Livewire::test(Index::class)
            ->call('openCorrectiveModal', $original->id)
            ->set('correctiveDate', '2026-11-02')
            ->call('confirmCorrective');

        $this->assertSame($total, Invoice::count());
        $this->assertSame(0, Invoice::where('corrected_invoice_id', $original->id)->count());
        $this->assertSame('FAC-2026-0100', $original->fresh()->invoice_number);
    }

    public function test_acceptance_rectification_never_reuses_a_number_of_the_series(): void
    {
        $this->markTestIncomplete('Desired behavior pending U5-B: the rectification number is count + 1 and collides when the series has gaps.');

        $this->actingAs($this->owner);
        $original = $this->sentInvoiceWithLine();
        foreach (['R-2026-0001', 'R-2026-0003'] as $number) {
            $this->invoiceFor(['status' => 'sent', 'corrective' => true, 'invoice_number' => $number, 'invoice_date' => '2026-05-01']);
        }

        Livewire::test(Index::class)
            ->call('openCorrectiveModal', $original->id)
            ->set('correctiveDate', '2026-11-02')
            ->call('confirmCorrective');

        $created = Invoice::where('corrected_invoice_id', $original->id)->pluck('invoice_number');
        $this->assertCount(1, $created);
        $this->assertNotContains($created->first(), ['R-2026-0001', 'R-2026-0003']);
    }

    public function test_diagnostic_a_manipulated_identifier_reaches_the_rectification_of_a_rectification(): void
    {
        $this->actingAs($this->owner);
        $original = $this->sentInvoiceWithLine();
        $rectification = $this->invoiceFor(['status' => 'sent', 'corrective' => true, 'corrected_invoice_id' => $original->id, 'invoice_number' => 'R-2026-0001', 'invoice_date' => '2026-05-01']);

        Livewire::test(Index::class)
            ->set('correctiveId', $rectification->id)
            ->set('correctiveDate', '2026-11-02')
            ->call('confirmCorrective');

        if (getenv('CONCURRENCY_VERBOSE')) {
            fwrite(STDERR, "\nrectification of a rectification: ".Invoice::where('corrected_invoice_id', $rectification->id)->count().' created');
        }
        $this->assertSame('R-2026-0001', $rectification->fresh()->invoice_number);
    }

    public function test_acceptance_a_rectification_cannot_be_rectified_through_a_manipulated_identifier(): void
    {
        $this->markTestIncomplete('Desired behavior pending U5-B: confirmCorrective does not check corrective, only openCorrectiveModal does.');

        $this->actingAs($this->owner);
        $original = $this->sentInvoiceWithLine();
        $rectification = $this->invoiceFor(['status' => 'sent', 'corrective' => true, 'corrected_invoice_id' => $original->id, 'invoice_number' => 'R-2026-0001', 'invoice_date' => '2026-05-01']);

        Livewire::test(Index::class)
            ->set('correctiveId', $rectification->id)
            ->set('correctiveDate', '2026-11-02')
            ->call('confirmCorrective');

        $this->assertSame(0, Invoice::where('corrected_invoice_id', $rectification->id)->count());
    }

    public function test_diagnostic_wine_api_draft_consumes_a_definitive_number_at_creation(): void
    {
        $winery = User::factory()->winery()->create(['can_login' => true]);
        $settings = InvoicingSetting::createDefaultForUser($winery->id);
        $before = (int) $settings->invoice_counter;
        Sanctum::actingAs($winery, ['*']);

        $this->postJson('/api/v1/winery/invoices', [
            'client_id' => Client::factory()->individual()->create(['user_id' => $winery->id, 'active' => true])->id,
            'invoice_date' => '2026-06-01',
        ])->assertStatus(201);

        $draft = Invoice::where('user_id', $winery->id)->firstOrFail();
        $this->assertSame('draft', $draft->status);
        if (getenv('CONCURRENCY_VERBOSE')) {
            fwrite(STDERR, "\nwine API draft: number {$draft->invoice_number}, counter consumed ".((int) $settings->fresh()->invoice_counter - $before));
        }
    }

    public function test_diagnostic_grape_api_draft_consumes_a_definitive_number_at_creation(): void
    {
        $winery = User::factory()->winery()->create(['can_login' => true]);
        $settings = InvoicingSetting::createDefaultForUser($winery->id);
        $before = (int) $settings->invoice_counter;
        $viticulturist = User::factory()->viticulturist()->create(['can_login' => true]);
        WineryViticulturist::create([
            'winery_id' => $winery->id, 'viticulturist_id' => $viticulturist->id,
            'assigned_by' => $winery->id, 'source' => WineryViticulturist::SOURCE_OWN,
        ]);
        Sanctum::actingAs($winery, ['*']);

        $this->postJson('/api/v1/winery/grape-invoices', [
            'viticulturist_id' => $viticulturist->id,
            'invoice_date' => '2026-06-01',
            'items' => [['name' => 'Tempranillo', 'quantity' => 1000, 'unit' => 'kg', 'unit_price' => 0.85, 'tax_rate' => 21]],
        ])->assertStatus(201);

        $draft = Invoice::where('user_id', $winery->id)->firstOrFail();
        $this->assertSame('draft', $draft->status);
        if (getenv('CONCURRENCY_VERBOSE')) {
            fwrite(STDERR, "\ngrape API draft: number {$draft->invoice_number}, counter consumed ".((int) $settings->fresh()->invoice_counter - $before));
        }
    }

    public function test_acceptance_a_draft_created_through_the_api_does_not_consume_the_definitive_counter(): void
    {
        $this->markTestIncomplete('Desired behavior pending U5-B: both draft APIs call generateAndIncrementInvoiceCode outside any transaction.');

        $winery = User::factory()->winery()->create(['can_login' => true]);
        $settings = InvoicingSetting::createDefaultForUser($winery->id);
        $before = (int) $settings->invoice_counter;
        Sanctum::actingAs($winery, ['*']);

        $this->postJson('/api/v1/winery/invoices', [
            'client_id' => Client::factory()->individual()->create(['user_id' => $winery->id, 'active' => true])->id,
            'invoice_date' => '2026-06-01',
        ])->assertStatus(201);

        $this->assertSame($before, (int) $settings->fresh()->invoice_counter);
    }

    public function test_a_rejected_api_request_does_not_consume_a_number(): void
    {
        $winery = User::factory()->winery()->create(['can_login' => true]);
        $settings = InvoicingSetting::createDefaultForUser($winery->id);
        $before = (int) $settings->invoice_counter;
        Sanctum::actingAs($winery, ['*']);

        $this->postJson('/api/v1/winery/invoices', ['client_id' => 999999, 'invoice_date' => '2026-06-01'])->assertStatus(422);

        $this->assertSame($before, (int) $settings->fresh()->invoice_counter);
        $this->assertSame(0, Invoice::where('user_id', $winery->id)->count());
    }

    private function emit(Invoice $invoice, string $date): void
    {
        Livewire::test(Index::class)
            ->call('openEmitirModal', $invoice->id)
            ->set('emitirDate', $date)
            ->call('confirmEmitir');
    }

    private function sentInvoiceWithLine(): Invoice
    {
        $invoice = $this->invoiceFor(['status' => 'sent', 'invoice_number' => 'FAC-2026-0100', 'invoice_date' => '2026-10-01']);
        InvoiceItem::withoutEvents(fn () => InvoiceItem::create([
            'invoice_id' => $invoice->id, 'concept_type' => 'other', 'name' => 'Servicio', 'quantity' => 5, 'unit_price' => 50,
            'discount_percentage' => 0, 'discount_amount' => 0, 'tax_rate' => 21, 'tax_base' => 250, 'tax_amount' => 52.5,
            'subtotal' => 250, 'total' => 302.5,
        ]));

        return $invoice;
    }

    private function invoiceFor(array $attributes = []): Invoice
    {
        $client = Client::factory()->create(['user_id' => $this->owner->id]);

        return Invoice::withoutEvents(fn () => Invoice::create(array_merge([
            'user_id' => $this->owner->id,
            'client_id' => $client->id,
            'invoice_type' => 'wine_sale',
            'delivery_note_code' => 'ALB-'.uniqid(),
            'order_date' => '2026-10-01',
            'status' => 'draft',
            'payment_status' => 'unpaid',
            'delivery_status' => 'pending',
            'subtotal' => 250, 'discount_amount' => 0, 'tax_base' => 250, 'tax_amount' => 52.5, 'total_amount' => 302.5,
        ], $attributes)));
    }
}
