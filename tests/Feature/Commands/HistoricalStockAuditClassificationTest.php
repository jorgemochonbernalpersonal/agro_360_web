<?php

namespace Tests\Feature\Commands;

use App\Models\Container;
use App\Models\Harvest;
use App\Models\Invoice;
use App\Models\User;
use App\Services\ContainerStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\BuildsLegacySaleFootprints;

/**
 * AUD-STOCK-01 · classification of what delivered harvest sales left in the ledger.
 * Every scenario is synthetic; the pre-fix footprint was captured from the real old code.
 */
class HistoricalStockAuditClassificationTest extends TestCase
{
    use BuildsLegacySaleFootprints;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuditScenario();
    }

    public function test_case_1_correct_sale_is_not_a_duplicate(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $this->deliverNow($invoice);

        $report = $this->runAudit(['--seller' => $this->seller->id]);

        $finding = $this->findingsFor($report, $invoice->id)[0];
        $this->assertSame('LEGITIMATE_OPERATION', $finding['category']);
        $this->assertSame('SALE_CONFIRMED_ONCE', $finding['code']);
        $this->assertSame(0, $report['summary']['harvests_with_findings']);
        $this->assertSame('0.000', $report['summary']['confirmed_quantities_kg']['ledger']);
        $this->assertSame(600.0, (float) DB::table('container_current_states')->where('harvest_id', $harvest->id)->value('current_quantity'));
    }

    public function test_case_2_historical_double_sale_is_confirmed_with_exact_quantity(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $this->saleInvoice([[$harvest, 400]]);
        $this->deliverLegacy($invoice);

        $finding = $this->one($invoice);

        $this->assertSame('DUPLICATE_CONFIRMED', $finding['category']);
        $this->assertSame('DOUBLE_LEDGER_SALE', $finding['code']);
        $this->assertSame('confirmed', $finding['certainty']);
        $this->assertSame('400.000', $finding['ledger_difference_kg']);
        $this->assertSame('0.000', $finding['physical_difference_kg']);
        $this->assertCount(2, $finding['movement_ids'] === [] ? [] : array_slice($finding['movement_ids'], -2));
        $this->assertSame(800.0, (float) $this->latestLedger($harvest->id)->sold_qty);
    }

    public function test_the_double_sale_is_not_reported_as_a_stock_inconsistency(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $this->saleInvoice([[$harvest, 400]]);
        $this->deliverLegacy($invoice);

        $report = $this->runAudit(['--harvest' => $harvest->id]);

        $this->assertSame(['RESERVATION_DEFICIT'], array_column(array_filter($report['findings'], fn ($f) => $f['category'] === 'STOCK_INCONSISTENCY'), 'code'));
        $this->assertSame('400.000', $report['summary']['confirmed_quantities_kg']['ledger']);
        $this->assertSame(1, $report['summary']['harvests_with_findings']);
    }

    public function test_screen_row_without_observer_row_leaves_sold_grapes_in_the_container(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $this->deliverLegacy($invoice);

        $finding = $this->one($invoice);

        $this->assertSame('DUPLICATE_CONFIRMED', $finding['category']);
        $this->assertSame('LEDGER_SALE_PHYSICAL_NOT_REMOVED', $finding['code']);
        $this->assertSame('400.000', $finding['ledger_difference_kg']);
        $this->assertSame('400.000', $finding['physical_difference_kg']);
        $this->assertSame(1000.0, (float) DB::table('container_current_states')->where('harvest_id', $harvest->id)->value('current_quantity'));
    }

    public function test_case_3_two_equal_legitimate_sales_are_not_duplicates(): void
    {
        $harvest = $this->auditHarvest();
        $first = $this->saleInvoice([[$harvest, 400]]);
        $second = $this->saleInvoice([[$harvest, 400]]);
        $this->deliverNow($first);
        $this->deliverNow($second);

        $report = $this->runAudit(['--harvest' => $harvest->id]);

        $this->assertSame(2, $report['summary']['findings_by_category']['LEGITIMATE_OPERATION']);
        $this->assertSame(0, $report['summary']['harvests_with_findings']);
        $this->assertSame(200.0, (float) DB::table('container_current_states')->where('harvest_id', $harvest->id)->value('current_quantity'));
    }

    public function test_cases_4_and_5_reservation_is_not_a_loss_and_delivery_is_one_exit(): void
    {
        $harvest = $this->auditHarvest();
        $reserved = $this->saleInvoice([[$harvest, 400]]);

        $this->assertSame('RESERVATION_ONLY', $this->one($reserved)['code']);
        $clean = $this->runAudit(['--harvest' => $harvest->id]);
        $this->assertSame(0, $clean['summary']['harvests_with_findings']);
        $this->assertSame(1000.0, (float) DB::table('container_current_states')->where('harvest_id', $harvest->id)->value('current_quantity'));

        $this->deliverNow($reserved);

        $this->assertSame('SALE_CONFIRMED_ONCE', $this->one($reserved)['code']);
        $this->assertSame(0, $this->runAudit(['--harvest' => $harvest->id])['summary']['harvests_with_findings']);
        $this->assertSame(1, DB::table('harvest_stocks')->where('harvest_id', $harvest->id)->where('movement_type', 'sale')->count());
    }

    public function test_case_6_cancellation_before_delivery_loses_nothing(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $invoice->update(['status' => 'cancelled']);

        $finding = $this->one($invoice);

        $this->assertSame('LEGITIMATE_OPERATION', $finding['category']);
        $this->assertSame('CANCELLED_WITH_NET_ZERO_SOLD', $finding['code']);
    }

    public function test_case_7_cancellation_after_delivery_follows_the_real_reversal(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $this->deliverNow($invoice);
        $invoice->refresh()->update(['status' => 'cancelled']);

        $finding = $this->one($invoice);

        $returned = (float) DB::table('container_current_states')->where('harvest_id', $harvest->id)->value('current_quantity');
        $this->assertSame(1000.0, $returned);
        $this->assertSame('CANCELLED_WITH_NET_ZERO_SOLD', $finding['code']);
        $this->assertSame('LEGITIMATE_OPERATION', $finding['category']);
    }

    public function test_case_8_transfer_after_sale_is_not_a_second_sale(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $this->deliverNow($invoice);
        $target = $this->makeContainer(['name' => 'Destino']);
        app(ContainerStockService::class)->transferContainer($harvest->fresh(), $this->container->id, $target->id);
        DB::table('harvests')->where('id', $harvest->id)->update(['container_id' => $target->id]);

        $report = $this->runAudit(['--harvest' => $harvest->id]);

        $this->assertSame('SALE_CONFIRMED_ONCE', $this->findingsFor($report, $invoice->id)[0]['code']);
        $this->assertSame(0, $report['summary']['harvests_with_findings']);
    }

    public function test_case_9_shared_container_attributes_each_harvest_separately(): void
    {
        $affected = $this->auditHarvest(1000);
        $neighbour = $this->auditHarvest(500);
        $invoice = $this->saleInvoice([[$affected, 400]]);
        $this->saleInvoice([[$affected, 400]]);
        $clean = $this->saleInvoice([[$neighbour, 100]]);
        $this->deliverLegacy($invoice);
        $this->deliverNow($clean);

        $report = $this->runAudit(['--seller' => $this->seller->id]);

        $this->assertSame('DUPLICATE_CONFIRMED', $this->findingsFor($report, $invoice->id)[0]['category']);
        $this->assertSame('LEGITIMATE_OPERATION', $this->findingsFor($report, $clean->id)[0]['category']);
        $this->assertSame(['RESERVATION_DEFICIT'], array_column(array_filter($report['findings'], fn ($f) => $f['category'] === 'STOCK_INCONSISTENCY'), 'code'));
        $this->assertSame(1, $report['summary']['harvests_with_findings']);
    }

    public function test_case_10_incomplete_history_invents_nothing(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        DB::table('invoices')->where('id', $invoice->id)->update(['delivery_status' => 'delivered']);
        $bare = $this->auditHarvest();
        $bareInvoice = $this->saleInvoice([[$bare, 100]]);
        DB::table('harvest_stocks')->where('harvest_id', $bare->id)->delete();

        $report = $this->runAudit(['--seller' => $this->seller->id]);

        $this->assertSame('INCOMPLETE_HISTORY', $this->findingsFor($report, $invoice->id)[0]['category']);
        $this->assertSame('DELIVERED_WITHOUT_LEDGER_SALE', $this->findingsFor($report, $invoice->id)[0]['code']);
        $codes = array_column(array_filter($report['findings'], fn ($f) => $f['harvest_id'] === $bare->id), 'code');
        $this->assertContains('NO_LEDGER', $codes);
        $this->assertNull(collect($report['findings'])->firstWhere('code', 'NO_LEDGER')['ledger_difference_kg']);
        $this->assertSame('0.000', $report['summary']['confirmed_quantities_kg']['ledger']);
        $this->assertNotNull($bareInvoice);
    }

    public function test_case_11_pattern_without_enough_references_stays_probable(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $this->saleInvoice([[$harvest, 400]]);
        $this->deliverLegacy($invoice);
        DB::table('container_histories')->where('harvest_id', $harvest->id)->where('operation_type', 'sale')->delete();

        $report = $this->runAudit(['--invoice' => $invoice->id]);
        $finding = $this->findingsFor($report, $invoice->id)[0];

        $this->assertSame('DUPLICATE_PROBABLE', $finding['category']);
        $this->assertSame('probable', $finding['certainty']);
        $this->assertSame('0.000', $report['summary']['confirmed_quantities_kg']['ledger']);
        $this->assertSame('400.000', $report['summary']['estimated_quantities_kg']['ledger']);
    }

    public function test_case_12_invoice_with_several_harvests_attributes_quantities_per_harvest(): void
    {
        [$first, $second] = [$this->auditHarvest(1000), $this->auditHarvest(800)];
        $invoice = $this->saleInvoice([[$first, 300], [$second, 200]]);
        $this->saleInvoice([[$first, 300], [$second, 200]]);
        $this->deliverLegacy($invoice);

        $report = $this->runAudit(['--invoice' => $invoice->id]);

        $byHarvest = collect($this->findingsFor($report, $invoice->id))->keyBy('harvest_id');
        $this->assertSame('300.000', $byHarvest[$first->id]['ledger_difference_kg']);
        $this->assertSame('200.000', $byHarvest[$second->id]['ledger_difference_kg']);
        $this->assertSame('500.000', $report['summary']['confirmed_quantities_kg']['ledger']);
        $this->assertSame(2, $report['summary']['harvests_with_findings']);
    }

    public function test_case_13_repeated_harvest_lines_are_one_finding_with_the_summed_quantity(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 100], [$harvest, 150]]);
        $this->saleInvoice([[$harvest, 500]]);
        $this->deliverLegacy($invoice);

        $finding = $this->one($invoice);

        $this->assertSame('DUPLICATE_CONFIRMED', $finding['category']);
        $this->assertSame('250.000', $finding['ledger_difference_kg']);
        $this->assertCount(2, $finding['invoice_item_ids']);
    }

    public function test_case_14_duplicate_followed_by_container_move_is_not_resolved_automatically(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $this->saleInvoice([[$harvest, 400]]);
        $this->deliverLegacy($invoice);
        DB::table('container_histories')->insert([
            'container_id' => $this->container->id, 'harvest_id' => $harvest->id, 'operation_type' => 'transfer', 'quantity' => -100,
            'start_date' => now(), 'created_at' => $this->stamp(), 'updated_at' => $this->stamp(),
        ]);

        $finding = $this->one($invoice);

        $this->assertSame('MANUAL_REVIEW', $finding['category']);
        $this->assertFalse($finding['reconstruction_unambiguous']);
        $this->assertSame(1, $finding['later_activity']['container_moves']);
    }

    public function test_case_14_duplicate_followed_by_another_sale_stays_confirmed_but_not_reconstructable(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $this->saleInvoice([[$harvest, 400]]);
        $this->deliverLegacy($invoice);
        $later = $this->saleInvoice([[$harvest, 100]]);
        $this->deliverNow($later);

        $finding = $this->one($invoice);

        $this->assertSame('DUPLICATE_CONFIRMED', $finding['category']);
        $this->assertFalse($finding['reconstruction_unambiguous']);
        $this->assertSame(1, $finding['later_activity']['later_sales']);
        $this->assertStringContainsString('movimientos posteriores', $finding['recommendation']);
    }

    public function test_case_15_a_discrepancy_without_the_defect_is_not_attributed_to_it(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $this->deliverNow($invoice);
        DB::table('container_current_states')->where('harvest_id', $harvest->id)->decrement('current_quantity', 50);

        $report = $this->runAudit(['--harvest' => $harvest->id]);

        $mismatch = collect($report['findings'])->firstWhere('code', 'PHYSICAL_STATE_MISMATCH');
        $this->assertSame('STOCK_INCONSISTENCY', $mismatch['category']);
        $this->assertSame('-50.000', $mismatch['physical_difference_kg']);
        $this->assertSame(0, $report['summary']['findings_by_category']['DUPLICATE_CONFIRMED']);
        $this->assertSame('0.000', $report['summary']['confirmed_quantities_kg']['ledger']);
    }

    public function test_case_21_fractional_quantities_are_exact(): void
    {
        $harvest = $this->auditHarvest(1000);
        $invoice = $this->saleInvoice([[$harvest, 400.25]]);
        $this->saleInvoice([[$harvest, 400.25]]);
        $this->deliverLegacy($invoice);

        $finding = $this->one($invoice);

        $this->assertSame('400.250', $finding['ledger_difference_kg']);
    }

    public function test_case_23_empty_audit_is_a_valid_report(): void
    {
        $stranger = User::factory()->create(['role' => User::ROLE_VITICULTURIST]);

        $report = $this->runAudit(['--seller' => $stranger->id]);

        $this->assertSame([], $report['findings']);
        $this->assertSame(0, $report['summary']['harvests_analyzed']);
        $this->assertSame('0.000', $report['summary']['confirmed_quantities_kg']['ledger']);
        $this->assertNotEmpty($report['summary']['limitations']);
    }

    public function test_shared_container_occupancy_mismatch_is_reported_at_container_level(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 100]]);
        $this->deliverNow($invoice);
        Container::where('id', $this->container->id)->update(['used_capacity' => 1234]);

        $report = $this->runAudit(['--harvest' => $harvest->id]);

        $finding = collect($report['findings'])->firstWhere('code', 'CONTAINER_OCCUPANCY_MISMATCH');
        $this->assertSame('probable', $finding['certainty']);
        $this->assertSame($this->container->id, $finding['container_id']);
        $this->assertSame('334.000', $finding['physical_difference_kg']);
    }

    /** @return array<string, mixed> */
    private function one(Invoice $invoice, ?Harvest $harvest = null): array
    {
        $report = $this->runAudit(['--invoice' => $invoice->id]);
        $found = array_values(array_filter($this->findingsFor($report, $invoice->id), fn ($f) => $harvest === null || $f['harvest_id'] === $harvest->id));
        $this->assertCount(1, $found, json_encode($found));

        return $found[0];
    }
}
