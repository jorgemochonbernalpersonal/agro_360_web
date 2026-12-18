<?php

namespace Tests\Feature\Billing;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicingSetting;
use App\Models\Tax;
use App\Models\User;
use App\Services\Billing\BillingEngineSelector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WineSaleApiEngineIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $winery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->winery = User::factory()->winery()->create(['can_login' => true]);
        Sanctum::actingAs($this->winery, ['*']);
    }

    public function test_engine_off_keeps_the_legacy_three_decimal_calculation(): void
    {
        $this->store(['subtotal' => 100.5, 'tax_rate' => 21])->assertStatus(201);

        $row = DB::table('invoices')->latest('id')->first();
        $this->assertSame('21.105', $row->tax_amount);
        $this->assertSame('121.605', $row->total_amount);
    }

    public function test_engine_on_persists_exact_cent_amounts_from_json_numbers(): void
    {
        $this->enableEngine();
        $this->store(['subtotal' => 100.5, 'tax_rate' => 21])->assertStatus(201);

        $row = DB::table('invoices')->latest('id')->first();
        $this->assertSame('100.500', $row->subtotal);
        $this->assertSame('100.500', $row->tax_base);
        $this->assertSame('21.110', $row->tax_amount);
        $this->assertSame('121.610', $row->total_amount);
        $this->assertSame('21.00', $row->tax_rate);
    }

    public function test_engine_on_accepts_decimal_strings_and_explicit_zero_rate(): void
    {
        $this->enableEngine();
        $this->store(['subtotal' => '50', 'tax_rate' => 0])->assertStatus(201);

        $row = DB::table('invoices')->latest('id')->first();
        $this->assertSame('0.000', $row->tax_amount);
        $this->assertSame('50.000', $row->total_amount);
    }

    public function test_engine_on_never_trusts_a_client_total(): void
    {
        $this->enableEngine();
        $this->store(['subtotal' => 100, 'tax_rate' => 21, 'total_amount' => 5])->assertStatus(201);

        $this->assertSame('121.000', DB::table('invoices')->latest('id')->value('total_amount'));
    }

    public function test_engine_on_keeps_the_response_shape(): void
    {
        $this->enableEngine();

        $this->store(['subtotal' => 100, 'tax_rate' => 21])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonStructure(['data' => ['id', 'subtotal', 'tax_amount', 'total_amount']]);
    }

    public function test_engine_on_rejects_scientific_notation_with_422_on_the_field(): void
    {
        $this->enableEngine();

        $this->store(['subtotal' => '1e3', 'tax_rate' => 21])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['subtotal']);
        $this->assertSame(0, Invoice::count());
    }

    public function test_engine_on_rejects_a_third_decimal_instead_of_rounding_it(): void
    {
        $this->enableEngine();

        $this->store(['subtotal' => 10.005, 'tax_rate' => 21])->assertStatus(422)->assertJsonValidationErrors(['subtotal']);
        $this->assertSame(0, Invoice::count());
    }

    public function test_engine_on_rejects_json_numbers_that_are_not_exact_decimals(): void
    {
        $this->enableEngine();

        $this->store(['subtotal' => 0.1 + 0.2, 'tax_rate' => 21])->assertStatus(422)->assertJsonValidationErrors(['subtotal']);
    }

    public function test_engine_on_rejects_amounts_above_the_limit(): void
    {
        $this->enableEngine();

        $this->store(['subtotal' => 99999999.99, 'tax_rate' => 21])->assertStatus(422)->assertJsonValidationErrors(['subtotal']);
        $this->assertSame(0, Invoice::count());
    }

    public function test_engine_on_requires_the_rate_when_a_subtotal_is_sent(): void
    {
        $this->enableEngine();

        $this->store(['subtotal' => 100])->assertStatus(422)->assertJsonValidationErrors(['tax_rate']);
    }

    public function test_engine_on_requires_a_subtotal_when_a_total_is_sent(): void
    {
        $this->enableEngine();

        $this->store(['total_amount' => 100])->assertStatus(422)->assertJsonValidationErrors(['subtotal']);
    }

    public function test_engine_on_without_amounts_creates_the_draft_as_before(): void
    {
        $this->enableEngine();

        $this->store([])->assertStatus(201);
        $this->assertSame('0.000', DB::table('invoices')->latest('id')->value('total_amount'));
    }

    public function test_a_rejected_request_does_not_consume_an_invoice_number(): void
    {
        $this->enableEngine();
        $settings = InvoicingSetting::getOrCreateForUser($this->winery->id);
        $before = $settings->fresh()->only($settings->getFillable());

        $this->store(['subtotal' => '1e3', 'tax_rate' => 21])->assertStatus(422);

        $this->assertEquals($before, $settings->fresh()->only($settings->getFillable()));
    }

    public function test_engine_enabled_for_another_flow_does_not_change_the_api(): void
    {
        config(['billing.engine_flows' => [BillingEngineSelector::PRODUCER_SALE, BillingEngineSelector::STANDARD_INVOICE]]);
        $this->store(['subtotal' => 100.5, 'tax_rate' => 21])->assertStatus(201);

        $this->assertSame('121.605', DB::table('invoices')->latest('id')->value('total_amount'));
    }

    public function test_update_recomputes_a_flat_invoice_with_the_engine(): void
    {
        $this->enableEngine();
        $id = $this->store(['subtotal' => 100.5, 'tax_rate' => 21])->json('data.id');

        $this->change($id, ['tax_rate' => 10])->assertStatus(200);

        $row = DB::table('invoices')->where('id', $id)->first();
        $this->assertSame('10.050', $row->tax_amount);
        $this->assertSame('110.550', $row->total_amount);
    }

    public function test_update_recomputes_the_header_from_the_lines_with_the_engine(): void
    {
        $this->enableEngine();
        $id = $this->store([])->json('data.id');
        $tax = Tax::create(['name' => 'IVA 21%', 'code' => 'IVA', 'rate' => 21, 'active' => true, 'is_default' => false]);
        $this->line($id, $tax, '3.000', '1.0050', '10.00', ['subtotal' => '3.020', 'discount_amount' => '0.300', 'tax_base' => '2.720', 'tax_amount' => '0.570', 'total' => '3.290']);

        $this->change($id, ['observations' => 'ok'])->assertStatus(200);

        $row = DB::table('invoices')->where('id', $id)->first();
        $this->assertSame('3.020', $row->subtotal);
        $this->assertSame('0.570', $row->tax_amount);
        $this->assertSame('3.290', $row->total_amount);
    }

    public function test_update_refuses_lines_whose_stored_amounts_differ_from_the_engine(): void
    {
        $this->enableEngine();
        $id = $this->store(['subtotal' => 10, 'tax_rate' => 21])->json('data.id');
        $tax = Tax::create(['name' => 'IVA 21%', 'code' => 'IVA', 'rate' => 21, 'active' => true, 'is_default' => false]);
        $this->line($id, $tax, '3.000', '1.0050', '10.00', ['subtotal' => '3.010', 'discount_amount' => '0.300', 'tax_base' => '2.710', 'tax_amount' => '0.570', 'total' => '3.280']);
        $before = DB::table('invoices')->where('id', $id)->first();

        $this->change($id, ['observations' => 'cambio'])->assertStatus(422)->assertJsonValidationErrors(['items']);

        $this->assertEquals($before, DB::table('invoices')->where('id', $id)->first());
    }

    public function test_update_rejects_a_rate_with_extra_decimals_instead_of_rounding_it(): void
    {
        $this->enableEngine();
        $id = $this->store(['subtotal' => 100, 'tax_rate' => 21])->json('data.id');

        $this->change($id, ['tax_rate' => 21.005])->assertStatus(422)->assertJsonValidationErrors(['tax_rate']);

        $this->assertSame('21.00', DB::table('invoices')->where('id', $id)->value('tax_rate'));
    }

    public function test_update_with_the_engine_off_keeps_the_legacy_recalculation(): void
    {
        $id = $this->store(['subtotal' => 100.5, 'tax_rate' => 21])->json('data.id');

        $this->change($id, ['tax_rate' => 10])->assertStatus(200);

        $this->assertSame('110.550', DB::table('invoices')->where('id', $id)->value('total_amount'));
    }

    public function test_update_still_refuses_non_draft_invoices_and_foreign_ones(): void
    {
        $this->enableEngine();
        $id = $this->store(['subtotal' => 100, 'tax_rate' => 21])->json('data.id');
        DB::table('invoices')->where('id', $id)->update(['status' => 'sent']);

        $this->change($id, ['tax_rate' => 10])->assertStatus(422);

        $other = User::factory()->winery()->create(['can_login' => true]);
        $foreign = Invoice::create(['user_id' => $other->id, 'invoice_number' => 'X-1', 'invoice_date' => '2026-06-01', 'invoice_type' => 'standard', 'status' => 'draft', 'payment_status' => 'unpaid']);
        $this->change($foreign->id, ['tax_rate' => 10])->assertStatus(404);
    }

    private function enableEngine(): void
    {
        config(['billing.engine_flows' => [BillingEngineSelector::PRODUCT_SALE]]);
    }

    private function store(array $body): \Illuminate\Testing\TestResponse
    {
        $client = Client::factory()->individual()->create(['user_id' => $this->winery->id, 'active' => true]);

        return $this->postJson('/api/v1/winery/invoices', array_merge(['client_id' => $client->id, 'invoice_date' => '2026-06-01'], $body));
    }

    private function change(int $id, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->putJson("/api/v1/winery/invoices/{$id}", $body);
    }

    private function line(int $invoiceId, Tax $tax, string $qty, string $price, string $discount, array $amounts): void
    {
        InvoiceItem::withoutEvents(fn () => InvoiceItem::create(array_merge([
            'invoice_id' => $invoiceId, 'name' => 'Vino', 'concept_type' => 'wine', 'quantity' => $qty, 'unit_price' => $price,
            'discount_percentage' => $discount, 'tax_id' => $tax->id, 'tax_rate' => '21.00',
        ], $amounts)));
    }
}
