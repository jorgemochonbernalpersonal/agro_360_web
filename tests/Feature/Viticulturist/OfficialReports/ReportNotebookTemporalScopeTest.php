<?php

namespace Tests\Feature\Viticulturist\OfficialReports;

use App\Jobs\GenerateOfficialReportJob;
use App\Livewire\Viticulturist\DigitalNotebook\CreateHarvest;
use App\Models\AgriculturalActivity;
use App\Models\Campaign;
use App\Models\DigitalSignature;
use App\Models\Harvest;
use App\Models\OfficialReport;
use App\Models\PhytosanitaryTreatment;
use App\Models\PlotPlanting;
use App\Models\SigpacCode;
use App\Services\OfficialReportService;
use App\Services\Reports\ReportActivityLoader;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

/**
 * Contract of the temporal scope of the full notebook for a requested period.
 *
 * A harvest is listed when its registration date (activity_date) is inside the period OR its real
 * picking (harvest_start_date..harvest_end_date, end defaulting to start) overlaps it, once.
 * The PDF, the statistics and the PAC conclusion are computed over that same set.
 */
class ReportNotebookTemporalScopeTest extends TestCase
{
    use HistoricalForeignProductScenario, RefreshDatabase;

    private const PASSWORD = 'firma-secreta';

    private const NOTEBOOK = 'full_digital_notebook';

    private const PERIOD = ['start_date' => '2026-05-01', 'end_date' => '2026-05-31'];

    private bool $preventedLazyLoading;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 6, 20)->setTime(10, 0));
        Storage::fake('local');
        Mail::fake();
        Notification::fake();
        $this->preventedLazyLoading = Model::preventsLazyLoading();
        Model::preventLazyLoading(false);
        $this->fakePdfEngine();
        $this->scenario();
        DigitalSignature::createOrUpdateForUser($this->owner->id, self::PASSWORD);
        $this->plot->update(['area' => 5]);
        $this->plot->sigpacCodes()->attach(SigpacCode::create(['code' => '2807900000100001001'])->id);
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading($this->preventedLazyLoading);

        parent::tearDown();
    }

    public function test_a_registration_and_picking_inside_the_period_list_the_harvest_once_and_flag_it(): void
    {
        $this->treat('2026-05-10', 10);
        $this->harvest(start: '2026-05-15');

        $report = $this->issue(self::PERIOD);

        $this->assertSame(1, $report->report_metadata['harvest_count']);
        $this->assertIncident($report);
    }

    public function test_b_a_picking_inside_the_period_registered_after_it_is_listed_and_flagged(): void
    {
        $this->treat('2026-05-10', 10);
        $this->harvest(start: '2026-05-15', registered: '2026-06-05');

        $report = $this->issue(self::PERIOD);

        $this->assertSame(1, $report->report_metadata['harvest_count']);
        $this->assertIncident($report);
        $this->assertConsistent($report, 2);
    }

    public function test_c_a_picking_after_the_period_registered_inside_it_is_still_listed(): void
    {
        $this->treat('2026-05-10', 10);
        $this->harvest(start: '2026-06-10', registered: '2026-05-15');

        $report = $this->issue(self::PERIOD);

        $this->assertSame(1, $report->report_metadata['harvest_count']);
        $this->assertTrue($report->report_metadata['pac_compliance']['is_compliant']);
        $this->assertConsistent($report, 2);
    }

    public function test_c_a_listed_harvest_is_flagged_by_a_treatment_the_period_does_not_list(): void
    {
        $this->treat('2026-06-01', 10);
        $this->harvest(start: '2026-06-05', registered: '2026-05-25');

        $report = $this->issue(self::PERIOD);

        $this->assertSame(1, $report->report_metadata['harvest_count']);
        $this->assertSame(0, $report->report_metadata['phytosanitary_count']);
        $this->assertIncident($report);
    }

    public function test_d_a_picking_that_crosses_the_start_is_listed_whatever_its_registration_date(): void
    {
        $this->treat('2026-04-20', 10);
        $this->treat('2026-05-05', 1);
        $this->harvest(start: '2026-04-28', end: '2026-05-03');

        $report = $this->issue(self::PERIOD);

        $this->assertSame(1, $report->report_metadata['harvest_count']);
        $this->assertIncident($report);
        $this->assertConsistent($report, 2);
    }

    public function test_d_a_picking_that_ends_on_the_first_day_of_the_period_overlaps_it(): void
    {
        $this->treat('2026-04-20', 10);
        $this->treat('2026-05-05', 1);
        $this->harvest(start: '2026-04-28', end: '2026-05-01');

        $this->assertSame(1, $this->issue(self::PERIOD)->report_metadata['harvest_count']);
    }

    public function test_d_a_picking_that_ended_the_day_before_the_period_does_not_overlap_it(): void
    {
        $this->treat('2026-05-05', 1);
        $this->harvest(start: '2026-04-28', end: '2026-04-30');

        $this->assertSame(0, $this->issue(self::PERIOD)->report_metadata['harvest_count']);
    }

    public function test_e_a_picking_that_crosses_the_end_is_listed_whatever_its_registration_date(): void
    {
        $this->treat('2026-05-25', 10);
        $this->harvest(start: '2026-05-30', end: '2026-06-02', registered: '2026-06-02');

        $report = $this->issue(self::PERIOD);

        $this->assertSame(1, $report->report_metadata['harvest_count']);
        $this->assertIncident($report);
    }

    public function test_e_a_picking_that_starts_the_day_after_the_period_registered_after_it_is_not_listed(): void
    {
        $this->treat('2026-05-05', 1);
        $this->harvest(start: '2026-06-01', registered: '2026-06-01');

        $this->assertSame(0, $this->issue(self::PERIOD)->report_metadata['harvest_count']);
    }

    public function test_f_a_harvest_with_inconsistent_real_dates_registered_inside_the_period_is_an_incident(): void
    {
        $this->treat('2026-05-01', 1);
        $harvest = $this->harvest(start: '2026-05-20');
        $harvest->update(['harvest_end_date' => '2026-05-10']);

        $report = $this->issue(self::PERIOD);

        $this->assertSame(1, $report->report_metadata['harvest_count']);
        $this->assertIncident($report);
    }

    public function test_f_real_dates_are_never_inferred_for_a_harvest_with_inconsistent_dates_registered_outside(): void
    {
        $this->treat('2026-05-01', 1);
        $harvest = $this->harvest(start: '2026-05-20', registered: '2026-06-05');
        $harvest->update(['harvest_end_date' => '2026-05-10']);

        $this->assertSame(0, $this->issue(self::PERIOD)->report_metadata['harvest_count']);
    }

    public function test_f_a_harvest_without_end_date_is_judged_as_a_single_picking_day(): void
    {
        $this->treat('2026-05-10', 10);
        $harvest = $this->harvest(start: '2026-05-15', registered: '2026-06-05');
        $harvest->update(['harvest_end_date' => null]);

        $report = $this->issue(self::PERIOD);

        $this->assertSame(1, $report->report_metadata['harvest_count']);
        $this->assertIncident($report);
    }

    public function test_g_a_treatment_of_a_previous_owner_flags_the_harvest_without_leaking_it(): void
    {
        $this->foreignTreatment('2026-05-10', 10);
        $this->harvest(start: '2026-05-15', registered: '2026-06-05');

        $report = $this->issue(self::PERIOD);
        $everything = json_encode($report->report_metadata, JSON_UNESCAPED_UNICODE).$this->pdf($report);

        $this->assertSame(1, $report->report_metadata['harvest_count']);
        $this->assertIncident($report);
        $this->assertStringNotContainsString(self::FOREIGN_NAME, $everything);
        $this->assertStringNotContainsString(self::FOREIGN_NUMBER, $everything);
    }

    public function test_h_a_harvest_matching_both_criteria_is_listed_and_counted_once(): void
    {
        $this->treat('2026-05-10', 10);
        $this->harvest(start: '2026-05-15');

        $report = $this->issue(self::PERIOD);
        $ids = $this->listedIds();

        $this->assertSame(1, $report->report_metadata['harvest_count']);
        $this->assertSame($ids, array_values(array_unique($ids)));
        $this->assertSame(2, $report->report_metadata['total_activities']);
    }

    public function test_i_an_ordinary_activity_registered_outside_the_period_is_not_listed(): void
    {
        $this->treat('2026-05-10', 1);
        $this->activityOn('2026-06-10', $this->owner->id);

        $report = $this->issue(self::PERIOD);

        $this->assertSame(1, $report->report_metadata['phytosanitary_count']);
        $this->assertSame(1, $report->report_metadata['total_activities']);
    }

    public function test_j_a_harvest_of_another_campaign_is_never_listed(): void
    {
        $this->treat('2026-05-10', 1);
        $this->harvest(start: '2026-05-15', registered: '2026-06-05');
        Harvest::latest('id')->first()->activity->update(['campaign_id' => $this->otherCampaign()->id]);

        $report = $this->issue(self::PERIOD);

        $this->assertSame(0, $report->report_metadata['harvest_count']);
    }

    public function test_j_a_harvest_of_another_holder_is_never_listed(): void
    {
        $this->treat('2026-05-10', 1);
        $this->harvest(start: '2026-05-15', registered: '2026-06-05');
        Harvest::latest('id')->first()->activity->update(['viticulturist_id' => $this->stranger->id]);

        $report = $this->issue(self::PERIOD);

        $this->assertSame(0, $report->report_metadata['harvest_count']);
        $this->assertSame(0, $report->report_metadata['total_activities'] - $report->report_metadata['phytosanitary_count']);
    }

    public function test_k_a_period_with_no_activity_and_no_picking_is_not_issued(): void
    {
        $this->treat('2026-02-01', 1);
        $this->harvest(start: '2026-08-10', registered: '2026-08-10');

        $report = $this->issue(self::PERIOD);

        $this->assertNotSame('completed', $report->processing_status);
        $this->assertNull($report->pdf_path);
        $this->assertNull($report->signature_metadata);
    }

    public function test_l_a_picking_of_the_period_registered_outside_is_enough_to_issue_the_notebook(): void
    {
        $this->treat('2026-04-01', 1);
        $this->harvest(start: '2026-05-15', registered: '2026-06-05');

        $report = $this->issue(self::PERIOD);

        $this->assertSame('completed', $report->processing_status, (string) $report->processing_error);
        $this->assertSame(1, $report->report_metadata['total_activities']);
        $this->assertSame(1, $report->report_metadata['harvest_count']);
        $this->assertNotNull($report->signature_hash);
    }

    public function test_m_a_non_compliant_picking_registered_outside_the_period_is_never_read_as_100(): void
    {
        $this->treat('2026-05-10', 10);
        $this->harvest(start: '2026-05-15', registered: '2026-06-05');

        $report = $this->issue(self::PERIOD);

        $this->assertIncident($report);
        $this->assertNotEquals(100, $report->report_metadata['compliance_percentage']);
    }

    public function test_n_an_unverifiable_picking_registered_outside_the_period_is_never_read_as_compliant(): void
    {
        $this->treat('2026-05-12', 1);
        $this->activityOn('2026-03-01', $this->owner->id);
        $this->harvest(start: '2026-05-20', registered: '2026-06-05');

        $report = $this->issue(self::PERIOD);

        $this->assertSame(1, $report->report_metadata['harvest_count']);
        $this->assertIncident($report);
    }

    public function test_the_metadata_records_the_requested_period_and_the_selection_criterion(): void
    {
        $this->harvest(start: '2026-05-15');

        $report = $this->issue(['start_date' => '2026-05-10', 'end_date' => '2026-05-20']);

        $this->assertSame('2026-05-10', $report->report_metadata['period_start']);
        $this->assertSame('2026-05-20', $report->report_metadata['period_end']);
        $this->assertSame('activity_date_or_harvest_overlap', $report->report_metadata['selection']);
        $this->assertStringContainsString('10/05/2026 - 20/05/2026', $this->pdf($report));
    }

    public function test_the_document_states_that_pickings_overlapping_the_period_are_included(): void
    {
        $this->harvest(start: '2026-05-15');

        $pdf = $this->pdf($this->issue(self::PERIOD));

        $this->assertStringContainsString('vendimia', mb_strtolower($pdf));
        $this->assertStringContainsString(__('Incluye las actividades registradas en el periodo y las vendimias cuya recolección real coincide con él.'), $pdf);
    }

    public function test_a_report_without_period_lists_every_activity_of_the_campaign_and_claims_no_selection(): void
    {
        $this->treat('2026-05-10', 10);
        $this->harvest(start: '2026-05-15', registered: '2026-06-05');

        $report = $this->issue([]);

        $this->assertSame(1, $report->report_metadata['harvest_count']);
        $this->assertArrayNotHasKey('selection', $report->report_metadata);
        $this->assertIncident($report);
    }

    public function test_the_signed_payload_and_the_public_verification_do_not_change_for_the_new_selection(): void
    {
        $this->treat('2026-05-10', 10);
        $this->harvest(start: '2026-05-15', registered: '2026-06-05');

        $report = $this->issue(self::PERIOD);
        $metadata = $report->signature_metadata;

        $this->assertSame(['password_verified', 'signed_by_name', 'signed_by_email', 'signature_algorithm', 'signature_version', 'nonce', 'pdf_hash', 'signed_payload'], array_keys($metadata));
        $this->assertSame(hash('sha256', $this->pdf($report)), $metadata['pdf_hash']);
        $this->get(route('reports.verify', $report->verification_code))->assertOk()->assertSee('Informe verificado', false);
    }

    public function test_the_synchronous_generator_lists_the_whole_campaign_including_late_registered_pickings(): void
    {
        $this->treat('2026-05-10', 10);
        $this->harvest(start: '2026-05-15', registered: '2026-06-05');

        $report = app(OfficialReportService::class)->generateFullNotebookReport($this->owner->id, $this->campaign->id, self::PASSWORD);

        $this->assertSame(1, $report->report_metadata['harvest_count']);
        $this->assertStringContainsString('COSECHAS', $this->pdf($report));
    }

    /** @return list<int> */
    private function listedIds(): array
    {
        return app(ReportActivityLoader::class)
            ->notebookQuery($this->owner->id, $this->campaign->id, self::PERIOD['start_date'], self::PERIOD['end_date'])
            ->pluck('agricultural_activities.id')->all();
    }

    private function assertConsistent(OfficialReport $report, int $expectedTotal): void
    {
        $pac = $report->report_metadata['pac_compliance'];

        $this->assertSame($expectedTotal, $report->report_metadata['total_activities']);
        $this->assertSame($expectedTotal, $pac['stats']['total_activities']);
    }

    private function otherCampaign(): Campaign
    {
        return Campaign::create(['name' => 'Otra', 'year' => 2025, 'viticulturist_id' => $this->owner->id, 'start_date' => '2025-01-01', 'end_date' => '2025-12-31', 'active' => false]);
    }

    private function assertIncident(OfficialReport $report): void
    {
        $pac = $report->report_metadata['pac_compliance'];

        $this->assertSame('completed', $report->processing_status, (string) $report->processing_error);
        $this->assertFalse($pac['is_compliant']);
        $this->assertNotEmpty($pac['errors']);
        $this->assertLessThan(100, $report->report_metadata['compliance_percentage']);
    }

    private function pdf(OfficialReport $report): string
    {
        return Storage::disk('local')->get($report->pdf_path);
    }

    private function issue(array $dates): OfficialReport
    {
        $this->travel(1)->seconds();
        $report = OfficialReport::factory()->create([
            'user_id' => $this->owner->id, 'report_type' => self::NOTEBOOK, 'processing_status' => 'pending',
            'period_start' => $dates['start_date'] ?? '2026-04-01', 'period_end' => $dates['end_date'] ?? '2026-06-30',
            'report_metadata' => [], 'pdf_path' => null, 'signature_metadata' => null,
        ]);

        (new GenerateOfficialReportJob($report->id, $this->owner->id, self::NOTEBOOK, $dates + ['campaign_id' => $this->campaign->id]))
            ->handle(app(OfficialReportService::class));

        return $report->fresh();
    }

    private function treat(string $date, int $days): void
    {
        $activity = $this->activityOn($date, $this->owner->id);
        PhytosanitaryTreatment::create([
            'activity_id' => $activity->id,
            'product_id' => $this->product('own', ['withdrawal_period_days' => $days, 'registration_status' => 'active'])->id,
            'area_treated' => 1, 'dose_per_hectare' => 1, 'treatment_justification' => 'Mildiu', 'applicator_ropo_number' => 'ROPO-1',
            'reentry_period_days' => 1, 'spray_volume' => 100,
        ]);
    }

    private function foreignTreatment(string $date, int $days): void
    {
        $activity = $this->activityOn($date, $this->stranger->id);
        PhytosanitaryTreatment::create([
            'activity_id' => $activity->id,
            'product_id' => $this->product('foreign', ['withdrawal_period_days' => $days, 'registration_status' => 'active'])->id,
            'area_treated' => 1,
        ]);
    }

    private function activityOn(string $date, int $viticulturistId): AgriculturalActivity
    {
        return AgriculturalActivity::create([
            'activity_type' => 'phytosanitary', 'viticulturist_id' => $viticulturistId, 'activity_date' => $date,
            'plot_id' => $this->plot->id, 'phenological_stage' => 'brotacion', 'campaign_id' => $this->campaign->id,
        ]);
    }

    private function harvest(string $start, ?string $end = null, ?string $registered = null): Harvest
    {
        Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $this->plot->id)
            ->set('plot_planting_id', PlotPlanting::where('plot_id', $this->plot->id)->value('id'))
            ->set('activity_date', $registered ?? $start)->set('harvest_start_date', $start)
            ->set('total_weight', 1000)->set('destination_type', 'self_consumption')
            ->set('workType', 'individual')->set('crew_member_id', $this->owner->id)
            ->set('withdrawalAcknowledged', true)->set('withdrawalReason', 'Motivo suficientemente largo para la prueba')
            ->call('save')->assertHasNoErrors();

        $harvest = Harvest::with('activity')->latest('id')->firstOrFail();
        $harvest->activity->update(['campaign_id' => $this->campaign->id]);
        $end && $harvest->update(['harvest_end_date' => $end]);

        return $harvest;
    }

    private function fakePdfEngine(): void
    {
        $this->app->bind('dompdf.wrapper', fn () => new class
        {
            private string $view = '';

            private array $data = [];

            public function loadView(string $view, array $data = []): self
            {
                $this->view = $view;
                $this->data = $data;

                return $this;
            }

            public function setPaper(): self
            {
                return $this;
            }

            public function output(): string
            {
                return view($this->view, $this->data)->render();
            }
        });
        \Barryvdh\DomPDF\Facade\Pdf::clearResolvedInstances();
    }
}
