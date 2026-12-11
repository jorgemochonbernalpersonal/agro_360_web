<?php

namespace Tests\Feature\Viticulturist\OfficialReports;

use App\Jobs\GenerateOfficialReportJob;
use App\Livewire\Viticulturist\OfficialReports\Create;
use App\Mail\ReportGenerationFailedMail;
use App\Models\AgriculturalActivity;
use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\CulturalWork;
use App\Models\DigitalSignature;
use App\Models\Fertilization;
use App\Models\Irrigation;
use App\Models\OfficialReport;
use App\Models\PhytosanitaryProduct;
use App\Models\PhytosanitaryTreatment;
use App\Models\SigpacCode;
use App\Notifications\ReportFailedNotification;
use App\Services\OfficialReportService;
use App\Services\Reports\ReportIssuanceGuard;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

class ReportIssuanceIntegrityTest extends TestCase
{
    use HistoricalForeignProductScenario, RefreshDatabase;

    private const SIGNATURE_PASSWORD = 'firma-secreta';

    private const PHYTO = 'phytosanitary_treatments';

    private const NOTEBOOK = 'full_digital_notebook';

    private const INTERNAL_PATH = '/var/www/secret/storage/fonts';

    private const OWN_CREW = 'Cuadrilla Propia';

    private const FOREIGN_CREW = 'CUADRILLA-AJENA-XYZ';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 5, 20)->setTime(10, 0));
        Storage::fake('local');
        Mail::fake();
        Notification::fake();
        $this->fakePdfEngine();
    }

    public static function completeProducts(): array
    {
        return [
            'own, viticulturist' => ['own', 'viticulturist', 'Producto propio', 'ES-11111111'],
            'own, producer' => ['own', 'producer', 'Producto propio', 'ES-11111111'],
            'global' => ['global', 'viticulturist', 'Producto de catalogo', 'ES-22222222'],
        ];
    }

    public static function blockedCases(): array
    {
        return [
            'foreign private product' => ['foreign', 'Producto no disponible'],
            'missing treatment row' => ['no_treatment', 'Tratamiento sin datos'],
            'orphan product id' => ['orphan', 'Producto no disponible'],
            'missing registration number' => ['no_registration', 'Falta el número de registro'],
            'missing dose' => ['no_dose', 'Falta la dosis'],
            'missing treated area' => ['no_area', 'Falta la superficie tratada'],
        ];
    }

    #[DataProvider('completeProducts')]
    public function test_queued_and_synchronous_paths_print_the_same_complete_data(
        string $product,
        string $role,
        string $name,
        string $number
    ): void {
        $this->prepare($role);
        $this->completeTreatment($this->product($product));

        $sync = $this->syncPhyto();
        $job = $this->runJob(self::PHYTO);

        foreach ([$sync, $job] as $report) {
            $this->assertIssued($report);
            $row = $this->pdfRow($report);
            $this->assertSame([$name, $number, '2.500 L', '1.00 ha'], array_slice($row, 2, 4));
            $this->assertSame(['37 días', '22/05/2026'], array_slice($row, 9, 2));
            $this->assertStringContainsString('12.50', $row[8]);
            $this->assertSame([$name], $report->report_metadata['products_used']);
            $this->assertEquals(1.0, $report->report_metadata['total_area_treated']);
        }

        $this->assertSame($this->pdfRow($sync), $this->pdfRow($job));
        $this->assertTrue($job->report_metadata['pac_compliance']['is_compliant']);
        $this->assertSame(1, $job->report_metadata['pac_compliance']['stats']['with_valid_sigpac']);
    }

    public function test_a_real_zero_interval_is_issued_as_zero(): void
    {
        $this->prepare();
        $this->completeTreatment($this->product('own', ['withdrawal_period_days' => 0]));

        foreach ([$this->syncPhyto(), $this->runJob(self::PHYTO)] as $report) {
            $this->assertIssued($report);
            $this->assertSame('0 días', $this->pdfRow($report)[9]);
        }
    }

    #[DataProvider('blockedCases')]
    public function test_queued_phytosanitary_report_is_not_issued(string $case, string $reason): void
    {
        $this->prepare();
        $this->seedBlockedCase($case);

        $report = $this->runJob(self::PHYTO);

        $this->assertNotIssued($report);
        $this->assertStringContainsString($reason, $report->processing_error);
        $this->assertStringContainsString('15/04/2026', $report->processing_error);
        $this->assertNoForeignData($report->processing_error.json_encode($report->report_metadata));
        Notification::assertSentTo($this->owner, ReportFailedNotification::class);
    }

    #[DataProvider('blockedCases')]
    public function test_synchronous_phytosanitary_report_creates_nothing(string $case, string $reason): void
    {
        $this->prepare();
        $this->seedBlockedCase($case);

        $message = $this->failureMessage(fn () => $this->syncPhyto());

        $this->assertStringContainsString($reason, $message);
        $this->assertNoForeignData($message);
        $this->assertSame(0, OfficialReport::count());
        $this->assertSame([], Storage::disk('local')->allFiles('official_reports'));
    }

    #[DataProvider('blockedCases')]
    public function test_full_notebook_is_not_issued_in_either_path(string $case, string $reason): void
    {
        $this->prepare();
        $this->seedBlockedCase($case);

        $message = $this->failureMessage(fn () => $this->syncNotebook());
        $this->assertStringContainsString($reason, $message);
        $this->assertSame(0, OfficialReport::count());

        $report = $this->runJob(self::NOTEBOOK);

        $this->assertNotIssued($report);
        $this->assertNoForeignData($report->processing_error.$message);
    }

    public function test_pac_errors_block_the_phytosanitary_report_on_the_server(): void
    {
        $this->prepare();
        $this->completeTreatment($this->product('own'), ['treatment_justification' => null]);

        $report = $this->runJob(self::PHYTO);
        $message = $this->failureMessage(fn () => $this->syncPhyto());

        $this->assertNotIssued($report);
        $this->assertStringContainsString('Falta justificación', $report->processing_error);
        $this->assertStringContainsString('Falta justificación', $message);
        $this->assertArrayNotHasKey('compliance_percentage', $report->report_metadata ?? []);
    }

    public function test_pac_errors_do_not_block_the_notebook_but_are_recorded(): void
    {
        $this->prepare();
        $this->completeTreatment($this->product('own'), ['treatment_justification' => null]);

        $report = $this->runJob(self::NOTEBOOK);

        $this->assertIssued($report);
        $this->assertFalse($report->report_metadata['pac_compliance']['is_compliant']);
    }

    public function test_queued_notebook_prints_dose_and_other_activity_data(): void
    {
        $this->prepare();
        $this->completeTreatment($this->product('own'));
        Fertilization::create([
            'activity_id' => $this->activity('fertilization', 20)->id,
            'fertilizer_name' => 'Abono NPK propio', 'quantity' => 125,
        ]);

        $sync = $this->syncNotebook();
        $job = $this->runJob(self::NOTEBOOK);

        foreach ([$sync, $job] as $report) {
            $this->assertIssued($report);
            $row = $this->pdfRow($report);
            $this->assertSame('Producto propio', $row[2]);
            $this->assertStringContainsString('2.500', $row[3]);
            $this->assertStringContainsString('Abono NPK propio', $this->pdf($report));
            $this->assertStringContainsString('125', $this->pdf($report));
        }

        $this->assertSame($this->pdfRow($sync), $this->pdfRow($job));
        $this->assertTrue($job->report_metadata['pac_compliance']['stats']['with_sigpac'] > 0);
    }

    public function test_individual_applicator_does_not_break_the_report_and_crew_name_is_printed(): void
    {
        $this->prepare();
        $activity = $this->completeTreatment($this->product('own'));
        $member = CrewMember::create(['viticulturist_id' => $this->owner->id]);
        $activity->update(['crew_member_id' => $member->id]);

        $sync = $this->syncPhyto();

        $this->assertIssued($sync);
        $this->assertIssued($this->runJob(self::PHYTO));
        // Known gap outside this change: the XML exporter cannot handle a worker without a name.
        $this->assertNull($sync->xml_path);

        $crew = Crew::create(['name' => 'Cuadrilla Norte', 'viticulturist_id' => $this->owner->id]);
        $activity->update(['crew_member_id' => null, 'crew_id' => $crew->id]);
        $this->travel(1)->minutes();

        $this->assertSame('Cuadrilla Norte', $this->pdfRow($this->syncPhyto())[7]);
        $this->assertSame('Cuadrilla Norte', $this->pdfRow($this->runJob(self::PHYTO))[7]);
    }

    #[DataProvider('roles')]
    public function test_phytosanitary_report_prints_only_crews_of_the_activity_owner(string $role): void
    {
        $this->prepare($role);
        $activities = $this->seedCrewCases();
        $stored = $this->storedActivityData();

        foreach ([$this->syncPhyto(), $this->runJob(self::PHYTO)] as $report) {
            $this->assertIssued($report);
            $own = $this->pdfRow($report, '15/04/2026');
            $this->assertSame(self::OWN_CREW, $own[7]);

            foreach (['16/04/2026', '17/04/2026', '18/04/2026'] as $date) {
                $row = $this->pdfRow($report, $date);
                $this->assertSame('N/A', $row[7] ?? null, $date);
                $this->assertSame(array_slice($own, 2, 4), array_slice($row, 2, 4), $date);
                $this->assertSame($own[9], $row[9], $date);
            }

            $this->assertSame(4, $report->report_metadata['total_treatments']);
            $this->assertEquals(4.0, $report->report_metadata['total_area_treated']);
            $this->assertNoForeignCrew($report);
        }

        $this->assertSame($stored, $this->storedActivityData());
        $this->assertSame(self::FOREIGN_CREW, $activities['foreign']->fresh()->crew->name);
    }

    #[DataProvider('roles')]
    public function test_full_notebook_prints_only_crews_of_the_activity_owner(string $role): void
    {
        $this->prepare($role);
        $activities = $this->seedCrewCases();
        $foreignCrewId = $activities['foreign']->crew_id;
        Fertilization::create([
            'activity_id' => $this->activity('fertilization', 20)->id,
            'fertilizer_name' => 'Abono propio', 'quantity' => 125,
        ]);
        Irrigation::create(['activity_id' => $this->activity('irrigation', 19)->id, 'water_volume' => 40]);
        CulturalWork::create(['activity_id' => $this->activity('cultural', 18)->id, 'work_type' => 'poda']);
        AgriculturalActivity::whereIn('activity_type', ['fertilization', 'irrigation', 'cultural'])
            ->update(['crew_id' => $foreignCrewId]);

        foreach ([$this->syncNotebook(), $this->runJob(self::NOTEBOOK)] as $report) {
            $this->assertIssued($report);
            $own = $this->pdfRow($report, '15/04/2026');
            $this->assertSame(self::OWN_CREW, $own[6]);

            foreach (['16/04/2026', '17/04/2026', '18/04/2026'] as $date) {
                $row = $this->pdfRow($report, $date);
                $this->assertSame('N/A', $row[6] ?? null, $date);
                $this->assertSame(array_slice($own, 2, 3), array_slice($row, 2, 3), $date);
            }

            $this->assertStringContainsString('Abono propio', $this->pdf($report));
            $this->assertSame(7, $report->report_metadata['total_activities']);
            $this->assertNoForeignCrew($report);
        }
    }

    public function test_data_is_revalidated_when_the_job_runs(): void
    {
        $this->prepare();
        $this->completeTreatment($this->product('own'));
        Queue::fake();
        $this->reportForm()->set('password', self::SIGNATURE_PASSWORD)->call('confirmAndGenerateReport');
        $report = OfficialReport::firstOrFail();

        PhytosanitaryTreatment::query()->update(['product_id' => $this->product('foreign')->id]);
        $this->job($report, self::PHYTO)->handle(app(OfficialReportService::class));

        $this->assertNotIssued($report->fresh());
        $this->assertNoForeignData($report->fresh()->toJson());
    }

    public function test_job_pdf_failure_is_neutral_retryable_and_never_a_success(): void
    {
        $this->prepare();
        $this->completeTreatment($this->product('own'));
        $this->fakePdfEngine(fails: true);
        $report = $this->pendingReport(self::PHYTO);
        $job = $this->job($report, self::PHYTO);

        $thrown = $this->failureMessage(fn () => $job->handle(app(OfficialReportService::class)));

        $this->assertStringContainsString(self::INTERNAL_PATH, $thrown);
        $this->assertNotIssued($report->fresh());
        $this->assertStringNotContainsString(self::INTERNAL_PATH, $report->fresh()->processing_error);
        Notification::assertSentTo($this->owner, ReportFailedNotification::class,
            fn ($notification) => ! str_contains($notification->errorMessage, self::INTERNAL_PATH));
        Mail::assertSent(ReportGenerationFailedMail::class,
            fn ($mail) => ! str_contains($mail->errorMessage, self::INTERNAL_PATH));

        $job->failed(new \RuntimeException(self::INTERNAL_PATH));

        $this->assertStringNotContainsString(self::INTERNAL_PATH, $report->fresh()->processing_error);

        $this->fakePdfEngine();
        $job->handle(app(OfficialReportService::class));

        $this->assertIssued($report->fresh());
    }

    public function test_synchronous_pdf_failure_leaves_no_successful_report(): void
    {
        $this->prepare();
        $this->completeTreatment($this->product('own'));
        $this->fakePdfEngine(fails: true);

        foreach ([fn () => $this->syncPhyto(), fn () => $this->syncNotebook()] as $generate) {
            $message = $this->failureMessage($generate);

            $this->assertStringNotContainsString(self::INTERNAL_PATH, $message);
            $report = OfficialReport::latest('id')->firstOrFail();
            $this->assertNotIssued($report);
            $this->assertStringNotContainsString(self::INTERNAL_PATH, $report->processing_error);
        }
    }

    public function test_previously_signed_report_survives_new_issuances_of_the_same_period(): void
    {
        $this->prepare();
        $this->completeTreatment($this->product('own'));
        $first = $this->runJob(self::PHYTO);
        $original = $this->pdf($first);
        $snapshot = $first->getAttributes();

        PhytosanitaryProduct::query()->update(['name' => 'Renombrado']);
        $second = $this->runJob(self::PHYTO);

        $this->assertIssued($second);
        $this->assertNotSame($first->pdf_path, $second->pdf_path);
        $this->assertSame($original, $this->pdf($first));
        $this->assertTrue($this->verifies($first));

        PhytosanitaryTreatment::query()->update(['product_id' => $this->product('foreign')->id]);
        $this->assertNotIssued($this->runJob(self::PHYTO));
        $this->job($first, self::PHYTO)->handle(app(OfficialReportService::class));

        $this->assertSame($original, $this->pdf($first));
        $unchanged = $first->fresh()->getAttributes();
        foreach (['signature_hash', 'signature_metadata', 'report_metadata', 'pdf_path', 'is_valid', 'processing_status'] as $column) {
            $this->assertSame($snapshot[$column], $unchanged[$column], $column);
        }
    }

    public function test_an_error_after_signing_never_turns_an_issued_report_into_a_failure(): void
    {
        $this->prepare();
        $this->completeTreatment($this->product('own'));
        Mail::shouldReceive('to')->andThrow(new \TypeError('broken mail template'));

        $report = $this->pendingReport(self::PHYTO);

        try {
            $this->job($report, self::PHYTO)->handle(app(OfficialReportService::class));
        } catch (\TypeError) {
            // Whether the job rethrows is not the point: the stored report is.
        }

        $this->assertIssued($report->fresh());
        Notification::assertNotSentTo($this->owner, ReportFailedNotification::class);
    }

    public function test_an_interval_that_was_not_loaded_blocks_instead_of_reading_as_zero(): void
    {
        $this->prepare();
        $this->completeTreatment($this->product('own'));
        // The column is NOT NULL, so an unselected column is the only way the value can be absent.
        $activities = AgriculturalActivity::with([
            'plot',
            'phytosanitaryTreatment.product:id,user_id,name,registration_number',
        ])->get();

        $message = $this->failureMessage(
            fn () => app(ReportIssuanceGuard::class)->assertFullNotebook($activities)
        );

        $this->assertStringContainsString('Falta el plazo de seguridad', $message);
    }

    public function test_notebook_requested_from_the_screen_covers_the_whole_campaign(): void
    {
        $this->prepare();
        // Dated in April; the screen defaults its hidden date fields to May.
        $this->completeTreatment($this->product('own'));
        Queue::fake();

        $this->reportForm(defaultDates: true)
            ->set('reportType', self::NOTEBOOK)
            ->set('campaignId', $this->campaign->id)
            ->set('password', self::SIGNATURE_PASSWORD)
            ->call('confirmAndGenerateReport');

        $report = OfficialReport::firstOrFail();
        $this->assertFalse($report->is_valid);
        Queue::pushed(GenerateOfficialReportJob::class)->first()->handle(app(OfficialReportService::class));

        $this->assertIssued($report->fresh());
        $this->assertSame(1, $report->fresh()->report_metadata['total_activities']);
    }

    public function test_a_request_that_cannot_be_queued_does_not_stay_pending_or_valid(): void
    {
        $this->prepare();
        $this->completeTreatment($this->product('own'));
        $this->mock(\Illuminate\Contracts\Bus\Dispatcher::class)
            ->shouldReceive('dispatch')->andThrow(new \RuntimeException(self::INTERNAL_PATH));

        $component = $this->reportForm()
            ->set('password', self::SIGNATURE_PASSWORD)
            ->call('confirmAndGenerateReport');

        $report = OfficialReport::firstOrFail();
        $this->assertNotIssued($report);
        $this->assertStringNotContainsString(self::INTERNAL_PATH, $report->processing_error.$component->html());
    }

    public function test_batch_requests_are_not_valid_before_being_issued(): void
    {
        $this->prepare();
        Queue::fake();

        $this->reportForm()
            ->set('campaignId', $this->campaign->id)
            ->set('batchPeriods', [['label' => 'Abril', 'start' => '2026-04-01', 'end' => '2026-04-30']])
            ->set('password', self::SIGNATURE_PASSWORD)
            ->call('generateBatchReports');

        $this->assertFalse(OfficialReport::firstOrFail()->is_valid);
    }

    public function test_a_block_never_overwrites_a_report_signed_in_the_meantime(): void
    {
        $this->prepare();
        $this->completeTreatment($this->product('own'));
        $report = $this->pendingReport(self::PHYTO);
        $this->app->bind(ReportIssuanceGuard::class, fn () => new class($report->id) extends ReportIssuanceGuard
        {
            public function __construct(private int $reportId) {}

            public function assertPhytosanitaryReport(\Illuminate\Support\Collection $activities): void
            {
                OfficialReport::findOrFail($this->reportId)->update([
                    'processing_status' => 'completed', 'is_valid' => true, 'signature_metadata' => ['signed' => true],
                ]);

                throw new \App\Exceptions\ReportIssuanceBlockedException('blocked');
            }
        });

        $this->job($report, self::PHYTO)->handle(app(OfficialReportService::class));

        $this->assertSame('completed', $report->fresh()->processing_status);
        $this->assertTrue($report->fresh()->is_valid);
        Notification::assertNotSentTo($this->owner, ReportFailedNotification::class);
    }

    private function prepare(string $role = 'viticulturist'): void
    {
        $this->scenario($role);
        DigitalSignature::createOrUpdateForUser($this->owner->id, self::SIGNATURE_PASSWORD);
        $this->plot->update(['area' => 5]);
        $this->plot->sigpacCodes()->attach(SigpacCode::create(['code' => '2807900000100001001'])->id);
    }

    private function completeTreatment(PhytosanitaryProduct $product, array $overrides = [])
    {
        $product->update(['registration_status' => 'active']);
        $activity = $this->treatment($product);
        $activity->update(['temperature' => 12.5]);
        $activity->phytosanitaryTreatment->update($overrides + [
            'dose_per_hectare' => 2.5, 'treatment_justification' => 'Mildiu detectado',
            'applicator_ropo_number' => 'ROPO-9', 'reentry_period_days' => 2, 'spray_volume' => 300,
        ]);

        return $activity;
    }

    /** @return array<string, AgriculturalActivity> */
    private function seedCrewCases(): array
    {
        $product = $this->product('own');
        $crews = [
            'own' => Crew::create(['name' => self::OWN_CREW, 'viticulturist_id' => $this->owner->id])->id,
            'foreign' => Crew::create(['name' => self::FOREIGN_CREW, 'viticulturist_id' => $this->stranger->id])->id,
            'orphan' => 999999,
            'none' => null,
        ];
        $activities = [];
        $day = 15;

        Schema::disableForeignKeyConstraints();
        foreach ($crews as $case => $crewId) {
            $activities[$case] = $this->completeTreatment($product);
            $activities[$case]->update(['activity_date' => '2026-04-'.$day++, 'crew_id' => $crewId]);
        }
        Schema::enableForeignKeyConstraints();

        return $activities;
    }

    private function storedActivityData(): array
    {
        return [
            AgriculturalActivity::orderBy('id')->get(['id', 'crew_id', 'activity_date', 'updated_at'])->toArray(),
            PhytosanitaryTreatment::orderBy('id')->get()->toArray(),
        ];
    }

    private function assertNoForeignCrew(OfficialReport $report): void
    {
        $outputs = [
            $this->pdf($report),
            json_encode([$report->report_metadata, $report->signature_metadata]),
        ];

        foreach (array_filter([$report->csv_path, $report->xml_path]) as $path) {
            $outputs[] = Storage::disk('local')->get($path);
        }

        foreach ($outputs as $output) {
            $this->assertStringNotContainsString(self::FOREIGN_CREW, $output);
        }
    }

    private function seedBlockedCase(string $case): void
    {
        if ($case === 'no_treatment') {
            $this->activity('phytosanitary');

            return;
        }

        $product = match ($case) {
            'foreign' => $this->product('foreign'),
            'no_registration' => $this->product('own', ['registration_number' => '']),
            default => $this->product('own'),
        };

        $activity = $this->completeTreatment($product, match ($case) {
            'no_dose' => ['dose_per_hectare' => null],
            'no_area' => ['area_treated' => null],
            default => [],
        });

        if ($case === 'orphan') {
            Schema::disableForeignKeyConstraints();
            $activity->phytosanitaryTreatment()->update(['product_id' => 999999]);
            Schema::enableForeignKeyConstraints();
        }
    }

    private function fakePdfEngine(bool $fails = false): void
    {
        $this->app->bind('dompdf.wrapper', fn () => new class($fails, self::INTERNAL_PATH)
        {
            private string $view = '';

            private array $data = [];

            public function __construct(private bool $fails, private string $path) {}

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
                if ($this->fails) {
                    throw new \RuntimeException("Unable to write {$this->path}");
                }

                return view($this->view, $this->data)->render();
            }
        });
        \Barryvdh\DomPDF\Facade\Pdf::clearResolvedInstances();
    }

    private function reportForm(bool $defaultDates = false)
    {
        $form = Livewire::test(Create::class);

        return $defaultDates ? $form : $form->set('startDate', '2026-04-01')->set('endDate', '2026-05-20');
    }

    private function syncPhyto(): OfficialReport
    {
        $this->travel(1)->seconds();

        return app(OfficialReportService::class)->generatePhytosanitaryReport(
            $this->owner->id, Carbon::parse('2026-04-01'), Carbon::parse('2026-05-20'), self::SIGNATURE_PASSWORD
        )->fresh();
    }

    private function syncNotebook(): OfficialReport
    {
        $this->travel(1)->seconds();

        return app(OfficialReportService::class)
            ->generateFullNotebookReport($this->owner->id, $this->campaign->id, self::SIGNATURE_PASSWORD)
            ->fresh();
    }

    private function pendingReport(string $type): OfficialReport
    {
        $this->travel(1)->seconds();

        return OfficialReport::factory()->create([
            'user_id' => $this->owner->id, 'report_type' => $type, 'processing_status' => 'pending',
            'period_start' => '2026-04-01', 'period_end' => '2026-05-20', 'report_metadata' => [],
            'pdf_path' => null, 'signature_metadata' => null,
        ]);
    }

    private function job(OfficialReport $report, string $type): GenerateOfficialReportJob
    {
        $parameters = $type === self::PHYTO
            ? ['start_date' => '2026-04-01', 'end_date' => '2026-05-20']
            : ['campaign_id' => $this->campaign->id];

        return new GenerateOfficialReportJob($report->id, $this->owner->id, $type, $parameters);
    }

    private function runJob(string $type): OfficialReport
    {
        $report = $this->pendingReport($type);
        $this->job($report, $type)->handle(app(OfficialReportService::class));

        return $report->fresh();
    }

    private function failureMessage(callable $action): string
    {
        try {
            $action();
        } catch (\Throwable $e) {
            return $e->getMessage();
        }

        $this->fail('The action was expected to fail.');
    }

    private function assertIssued(OfficialReport $report): void
    {
        $this->assertSame('completed', $report->processing_status, (string) $report->processing_error);
        $this->assertTrue($report->is_valid);
        $this->assertNotNull($report->signature_metadata);
        Storage::disk('local')->assertExists($report->pdf_path);
        $this->assertStringNotContainsString('<div class="watermark">', $this->pdf($report));
    }

    private function assertNotIssued(OfficialReport $report): void
    {
        $this->assertSame('failed', $report->processing_status);
        $this->assertFalse($report->is_valid);
        $this->assertNull($report->signature_metadata);
        $this->assertNull($report->pdf_path);
        $this->assertNull($report->csv_path);
        $this->assertNull($report->xml_path);
    }

    private function assertNoForeignData(string $text): void
    {
        $this->assertStringNotContainsString(self::FOREIGN_NAME, $text);
        $this->assertStringNotContainsString(self::FOREIGN_NUMBER, $text);
    }

    private function pdf(OfficialReport $report): string
    {
        return Storage::disk('local')->get($report->pdf_path);
    }

    private function pdfRow(OfficialReport $report, string $date = '15/04/2026'): array
    {
        preg_match_all('/<tr[^>]*>(.*?)<\/tr>/s', $this->pdf($report), $rows);

        foreach ($rows[1] as $row) {
            if (str_contains($row, $date)) {
                preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $row, $cells);

                return array_map(
                    fn ($cell) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($cell)))),
                    $cells[1]
                );
            }
        }

        return [];
    }

    private function verifies(OfficialReport $report): bool
    {
        return (bool) $this->get(route('reports.verify', $report->verification_code))->viewData('is_valid');
    }
}
