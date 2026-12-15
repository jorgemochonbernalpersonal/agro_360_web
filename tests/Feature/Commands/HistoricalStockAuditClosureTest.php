<?php

namespace Tests\Feature\Commands;

use App\Models\Harvest;
use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\BuildsLegacySaleFootprints;

/**
 * AUD-STOCK-01 closure · adversarial aggregate identity, reservation deficit, date filters and overlapping findings.
 * Synthetic data only.
 */
class HistoricalStockAuditClosureTest extends TestCase
{
    use BuildsLegacySaleFootprints;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuditScenario();
    }

    public function test_equal_totals_with_unpaired_quantities_do_not_confirm_a_specific_invoice(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $this->saleInvoice([[$harvest, 400]]);
        $this->deliverLegacy($invoice);
        DB::table('container_histories')->where('harvest_id', $harvest->id)->where('operation_type', 'sale')->delete();
        $this->physicalExit($harvest, 300);
        $this->physicalExit($harvest, 100);

        $report = $this->runAudit(['--invoice' => $invoice->id]);
        $finding = $this->findingsFor($report, $invoice->id)[0];

        $this->assertSame('DUPLICATE_PROBABLE', $finding['category']);
        $this->assertSame('probable', $finding['certainty']);
        $this->assertSame('0.000', $report['summary']['confirmed_quantities_kg']['ledger']);
        $this->assertStringContainsString('no emparejan una a una', implode(' ', $finding['limitations']));
    }

    public function test_old_delivery_with_other_reservations_shows_ledger_duplicate_physical_exit_and_reservation_deficit(): void
    {
        $harvest = $this->auditHarvest();
        $invoiceA = $this->saleInvoice([[$harvest, 400]]);
        $invoiceB = $this->saleInvoice([[$harvest, 400]]);
        $this->deliverLegacy($invoiceA);

        $report = $this->runAudit(['--harvest' => $harvest->id]);

        $double = $this->findingsFor($report, $invoiceA->id)[0];
        $this->assertSame('DUPLICATE_CONFIRMED', $double['category']);
        $this->assertSame('400.000', $double['ledger_difference_kg']);
        $this->assertSame('0.000', $double['physical_difference_kg']);
        $this->assertSame('sin_diferencia_fisica', $double['physical_difference_meaning']);
        $this->assertSame(600.0, (float) DB::table('container_current_states')->where('harvest_id', $harvest->id)->value('current_quantity'));

        $deficit = collect($report['findings'])->firstWhere('code', 'RESERVATION_DEFICIT');
        $this->assertSame('probable', $deficit['certainty']);
        $this->assertSame('400.000', $deficit['reservation_deficit_kg']);
        $this->assertNull($deficit['invoice_id'], 'The ledger cannot name the harmed invoice.');
        $this->assertSame('400.000', $report['summary']['reservation_deficit_kg']);
        $this->assertSame('RESERVATION_ONLY', $this->findingsFor($report, $invoiceB->id)[0]['code']);
        $this->assertSame('LEGITIMATE_OPERATION', $this->findingsFor($report, $invoiceB->id)[0]['category']);
        $this->assertArrayHasKey('non_additive_quantities', $report['summary']);
    }

    public function test_reservation_deficit_with_three_invoices_names_none(): void
    {
        $harvest = $this->auditHarvest();
        $invoiceA = $this->saleInvoice([[$harvest, 300]]);
        $invoiceB = $this->saleInvoice([[$harvest, 300]]);
        $invoiceC = $this->saleInvoice([[$harvest, 300]]);
        $this->deliverLegacy($invoiceA);

        $report = $this->runAudit(['--harvest' => $harvest->id]);

        $deficit = collect($report['findings'])->firstWhere('code', 'RESERVATION_DEFICIT');
        $this->assertSame('300.000', $deficit['reservation_deficit_kg']);
        $this->assertStringContainsString('(2)', $deficit['reason']);
        $this->assertNull($deficit['invoice_id']);
        foreach ([$invoiceB, $invoiceC] as $pending) {
            $this->assertSame(['RESERVATION_ONLY'], array_column($this->findingsFor($report, $pending->id), 'code'));
        }
    }

    public function test_reservation_deficit_is_not_hidden_by_a_date_filter(): void
    {
        $harvest = $this->auditHarvest();
        $invoiceA = $this->saleInvoice([[$harvest, 400]]);
        $invoiceB = $this->saleInvoice([[$harvest, 400]]);
        $this->deliverLegacy($invoiceA);
        $this->setInvoiceDate($invoiceB, '2020-01-01 10:00:00');

        $report = $this->runAudit(['--harvest' => $harvest->id, '--from' => now()->subDay()->toDateString()]);

        $this->assertSame('400.000', collect($report['findings'])->firstWhere('code', 'RESERVATION_DEFICIT')['reservation_deficit_kg']);
        $this->assertEmpty($this->findingsFor($report, $invoiceB->id));
    }

    public function test_no_reservation_deficit_for_a_normal_pending_invoice(): void
    {
        $harvest = $this->auditHarvest();
        $this->saleInvoice([[$harvest, 400]]);

        $report = $this->runAudit(['--harvest' => $harvest->id]);

        $this->assertNull(collect($report['findings'])->firstWhere('code', 'RESERVATION_DEFICIT'));
        $this->assertSame('0.000', $report['summary']['reservation_deficit_kg']);
    }

    public function test_delivery_without_physical_exit_is_excess_in_container_not_a_loss(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $this->deliverLegacy($invoice);

        $report = $this->runAudit(['--invoice' => $invoice->id]);
        $finding = $this->findingsFor($report, $invoice->id)[0];

        $this->assertSame('LEDGER_SALE_PHYSICAL_NOT_REMOVED', $finding['code']);
        $this->assertSame('exceso_fisico_en_contenedor', $finding['physical_difference_meaning']);
        $this->assertStringContainsString('no es una pérdida', $report['summary']['physical_quantity_meaning']);
        $this->assertStringNotContainsString('sumar existencias', $finding['recommendation']);
    }

    public function test_reservation_before_from_and_delivery_inside_the_interval_stays_legitimate(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        DB::table('harvest_stocks')->where('harvest_id', $harvest->id)->update(['created_at' => '2020-01-01 08:00:00', 'updated_at' => '2020-01-01 08:00:00']);
        $this->deliverNow($invoice);

        $report = $this->runAudit(['--invoice' => $invoice->id, '--from' => now()->subDay()->toDateString(), '--to' => now()->addDay()->toDateString()]);

        $this->assertSame(['SALE_CONFIRMED_ONCE'], array_column($this->findingsFor($report), 'code'));
        $this->assertSame(0, $report['summary']['harvests_with_findings']);
    }

    public function test_reversal_after_the_interval_prevents_a_confirmed_duplicate(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $this->saleInvoice([[$harvest, 400]]);
        $this->deliverLegacy($invoice);
        $latest = $this->latestLedger($harvest->id);
        DB::table('harvest_stocks')->insert(array_merge((array) $latest, [
            'id' => null, 'movement_type' => 'return', 'invoice_item_id' => $invoice->items()->value('id'),
            'sold_qty' => (float) $latest->sold_qty - 400, 'available_qty' => (float) $latest->available_qty + 400,
            'created_at' => now()->addDays(30)->toDateTimeString(), 'updated_at' => now()->addDays(30)->toDateTimeString(),
        ]));

        $report = $this->runAudit(['--invoice' => $invoice->id, '--to' => now()->toDateString()]);
        $finding = $this->findingsFor($report, $invoice->id)[0];

        $this->assertSame('MANUAL_REVIEW', $finding['category']);
        $this->assertSame('0.000', $report['summary']['confirmed_quantities_kg']['ledger']);
    }

    public function test_a_harvest_older_than_the_interval_is_still_reconstructed_in_full(): void
    {
        $harvest = $this->auditHarvest();
        DB::table('harvests')->where('id', $harvest->id)->update(['created_at' => '2019-05-01 00:00:00']);
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $this->saleInvoice([[$harvest, 400]]);
        $this->deliverLegacy($invoice);

        $report = $this->runAudit(['--invoice' => $invoice->id, '--from' => now()->subDay()->toDateString()]);

        $this->assertSame('DUPLICATE_CONFIRMED', $this->findingsFor($report, $invoice->id)[0]['category']);
    }

    public function test_two_legitimate_sales_on_each_side_of_the_boundary_stay_legitimate(): void
    {
        $harvest = $this->auditHarvest();
        $before = $this->saleInvoice([[$harvest, 300]]);
        $inside = $this->saleInvoice([[$harvest, 300]]);
        $this->deliverNow($before);
        $this->deliverNow($inside);
        $this->setInvoiceDate($before, now()->subMonths(2)->toDateTimeString());

        $filtered = $this->runAudit(['--harvest' => $harvest->id, '--from' => now()->subDay()->toDateString()]);
        $all = $this->runAudit(['--harvest' => $harvest->id]);

        $this->assertSame(['SALE_CONFIRMED_ONCE'], array_column($this->findingsFor($filtered), 'code'));
        $this->assertSame(0, $filtered['summary']['harvests_with_findings']);
        $this->assertSame(['SALE_CONFIRMED_ONCE', 'SALE_CONFIRMED_ONCE'], array_column($this->findingsFor($all), 'code'));
        $this->assertSame($all['summary']['harvests_with_findings'], $filtered['summary']['harvests_with_findings']);
    }

    public function test_date_filter_meaning_is_part_of_the_report(): void
    {
        $harvest = $this->auditHarvest();
        $this->saleInvoice([[$harvest, 100]]);

        $report = $this->runAudit(['--harvest' => $harvest->id, '--from' => '2020-01-01']);

        $this->assertStringContainsString('sin recortar por fecha', $report['meta']['scope']['date_filter_meaning']);
        $this->assertStringContainsString('fotografía histórica', $report['meta']['scope']['date_filter_meaning']);
    }

    public function test_overlapping_harvest_and_container_findings_are_not_added_together(): void
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]]);
        $this->deliverNow($invoice);
        DB::table('container_current_states')->where('harvest_id', $harvest->id)->decrement('current_quantity', 50);

        $report = $this->runAudit(['--harvest' => $harvest->id]);
        $codes = array_column($this->findingsFor($report), 'code');

        $this->assertContains('PHYSICAL_STATE_MISMATCH', $codes);
        $this->assertContains('CONTAINER_OCCUPANCY_MISMATCH', $codes);
        $this->assertSame(2, $report['summary']['findings_by_category']['STOCK_INCONSISTENCY']);
        $this->assertSame(1, $report['summary']['harvests_with_findings']);
        $this->assertSame(0, $report['summary']['invoices_with_findings']);
        $this->assertSame('0.000', $report['summary']['confirmed_quantities_kg']['physical']);
        $this->assertSame('0.000', $report['summary']['estimated_quantities_kg']['physical']);
    }

    public function test_summary_counts_invoices_and_harvests_separately_from_findings(): void
    {
        $harvest = $this->auditHarvest();
        $invoiceA = $this->saleInvoice([[$harvest, 400]]);
        $this->saleInvoice([[$harvest, 400]]);
        $this->deliverLegacy($invoiceA);

        $summary = $this->runAudit(['--harvest' => $harvest->id])['summary'];

        $this->assertSame(1, $summary['harvests_with_findings']);
        $this->assertSame(1, $summary['invoices_with_findings']);
        $this->assertSame(1, $summary['findings_by_category']['DUPLICATE_CONFIRMED']);
        $this->assertSame(1, $summary['findings_by_category']['STOCK_INCONSISTENCY']);
    }

    private function physicalExit(Harvest $harvest, float $kg): void
    {
        DB::table('container_histories')->insert([
            'container_id' => $harvest->container_id, 'harvest_id' => $harvest->id, 'operation_type' => 'sale',
            'quantity' => -$kg, 'start_date' => now(), 'created_at' => $this->stamp(), 'updated_at' => $this->stamp(),
        ]);
    }

    private function setInvoiceDate(Invoice $invoice, string $at): void
    {
        DB::table('invoices')->where('id', $invoice->id)->update(['created_at' => $at]);
    }
}
