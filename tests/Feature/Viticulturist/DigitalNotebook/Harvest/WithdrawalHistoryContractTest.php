<?php

namespace Tests\Feature\Viticulturist\DigitalNotebook\Harvest;

use App\Jobs\GenerateOfficialReportJob;
use App\Livewire\Plots\Edit as EditPlot;
use App\Livewire\Viticulturist\DigitalNotebook\CreateHarvest;
use App\Livewire\Viticulturist\PacComplianceDashboard;
use App\Models\AgriculturalActivity;
use App\Models\Campaign;
use App\Models\DigitalSignature;
use App\Models\Harvest;
use App\Models\OfficialReport;
use App\Models\PhytosanitaryProduct;
use App\Models\PhytosanitaryTreatment;
use App\Models\PlotPlanting;
use App\Models\SigpacCode;
use App\Models\WineryViticulturist;
use App\Notifications\WithdrawalPeriodEnding;
use App\Services\OfficialReportService;
use App\Services\Validators\WithdrawalPeriodValidator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

/**
 * Withdrawal periods follow the plot; the identity of another owner's treatment does not.
 */
class WithdrawalHistoryContractTest extends TestCase
{
    use HistoricalForeignProductScenario, RefreshDatabase;

    private const TODAY = '2026-05-20';

    private const NOTICE = 'Existe una restricción de seguridad pendiente por un tratamiento anterior de esta parcela.';

    private const UNVERIFIABLE = 'No se puede verificar el plazo de seguridad';

    private const THIRD_NAME = 'TERCERO-PRIVADO';

    private bool $preventedLazyLoading;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 5, 20)->setTime(10, 0));
        // The harvest forms already lazy load the grape variety; production does not guard against it.
        $this->preventedLazyLoading = Model::preventsLazyLoading();
        Model::preventLazyLoading(false);
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading($this->preventedLazyLoading);

        parent::tearDown();
    }

    public static function history(): array
    {
        // treatments: [author, product, application date, period]; then expected restriction date and who sets it.
        $cases = [
            'A own, inside' => [[['owner', 'own', '2026-05-15', 10]], '25/05/2026', 'own'],
            'B previous, inside' => [[['previous', 'private', '2026-05-15', 10]], '25/05/2026', 'previous'],
            'C previous, on safe date' => [[['previous', 'private', '2026-05-10', 10]], null, null],
            'D previous, expired' => [[['previous', 'private', '2026-05-01', 10]], null, null],
            'E no treatments' => [[], null, null],
            'F old long previous, newer short own' => [
                [['previous', 'private', '2026-05-10', 37], ['owner', 'own', '2026-05-14', 1]], '16/06/2026', 'previous',
            ],
            'G both own, same pattern' => [
                [['owner', 'own', '2026-05-10', 37], ['owner', 'global', '2026-05-14', 1]], '16/06/2026', 'own',
            ],
            'H both active' => [
                [['previous', 'private', '2026-05-01', 37], ['owner', 'own', '2026-05-15', 10]], '07/06/2026', 'previous',
            ],
            'H2 both active, own is later' => [
                [['previous', 'private', '2026-05-15', 10], ['owner', 'own', '2026-05-14', 37]], '20/06/2026', 'own',
            ],
            'I previous with global product' => [[['previous', 'global', '2026-05-15', 10]], '25/05/2026', 'previous'],
            'J own with third party product' => [[['owner', 'third', '2026-05-15', 10]], '25/05/2026', 'own'],
            'J2 previous with third party product' => [[['previous', 'third', '2026-05-15', 10]], '25/05/2026', 'previous'],
            'L same date, previous longer' => [
                [['owner', 'own', '2026-05-15', 6], ['previous', 'private', '2026-05-15', 30]], '14/06/2026', 'previous',
            ],
            'L2 same date, own longer' => [
                [['owner', 'own', '2026-05-15', 30], ['previous', 'private', '2026-05-15', 6]], '14/06/2026', 'own',
            ],
        ];

        $matrix = [];
        foreach (['viticulturist', 'producer'] as $role) {
            foreach ($cases as $name => $case) {
                $matrix["{$role} {$name}"] = [$role, ...$case];
            }
        }

        return $matrix;
    }

    /** @param list<array{string, string, string, int}> $treatments */
    #[DataProvider('history')]
    public function test_the_validator_uses_the_latest_safe_date(
        string $role,
        array $treatments,
        ?string $until,
        ?string $governs
    ): void {
        $this->scenario($role);
        $this->applyAll($treatments);

        $result = (new WithdrawalPeriodValidator)->validateHarvest($this->harvest()->harvest);
        $errors = implode(' ', $result['errors']);

        $this->assertSame($until === null, $result['is_valid'], $errors);
        $this->assertCount($until === null ? 0 : 1, $result['errors']);

        if ($governs === 'previous') {
            $this->assertSame([self::NOTICE." No cosechar antes del {$until}."], $result['errors']);
        }
        if ($governs === 'own') {
            $this->assertStringContainsString('No se puede cosechar', $errors);
            $days = (int) now()->startOfDay()->diffInDays(\Carbon\Carbon::createFromFormat('!d/m/Y', $until));
            $this->assertStringContainsString("faltan {$days} día(s)", $errors);
        }

        $this->assertNoForeignDetail($treatments, $this->encode($result));
    }

    /** @param list<array{string, string, string, int}> $treatments */
    #[DataProvider('history')]
    public function test_the_harvest_panel_shows_the_restriction_without_foreign_details(
        string $role,
        array $treatments,
        ?string $until,
        ?string $governs
    ): void {
        $this->scenario($role);
        $this->applyAll($treatments);

        $form = Livewire::test(CreateHarvest::class)->set('plot_id', (string) $this->plot->id);
        $entries = $form->get('activeWithdrawalTreatments');

        $form->assertSet('hasActiveWithdrawal', $until !== null);
        if ($until !== null) {
            $latest = collect($entries)->pluck('safe_date')
                ->map(fn (string $date) => \Carbon\Carbon::createFromFormat('!d/m/Y', $date))
                ->max();
            $this->assertSame($until, $latest->format('d/m/Y'));
        }
        if ($governs === 'previous') {
            $this->assertContains(
                self::NOTICE." No cosechar antes del {$until}.",
                array_column($entries, 'product_name')
            );
        }

        $this->assertNoForeignDetail($treatments, $this->encode($entries));
        $this->assertStringNotContainsString(self::FOREIGN_NAME, $form->html());
        $this->assertStringNotContainsString(self::THIRD_NAME, $form->html());
    }

    public static function unverifiable(): array
    {
        $cases = [];
        foreach (['viticulturist', 'producer'] as $role) {
            foreach (['owner', 'previous'] as $author) {
                $cases["{$role} K {$author}"] = [$role, $author];
            }
        }

        return $cases;
    }

    #[DataProvider('unverifiable')]
    public function test_an_unverifiable_period_is_never_a_safe_result(string $role, string $author): void
    {
        $this->scenario($role);
        $this->activityBy($author, 'phytosanitary', '2026-04-01');
        $this->applyAll([['owner', 'own', '2026-05-01', 1]]);

        $result = (new WithdrawalPeriodValidator)->validateHarvest($this->harvest()->harvest);

        $this->assertFalse($result['is_valid']);
        $this->assertStringContainsString(self::UNVERIFIABLE, implode(' ', $result['errors']));
        $this->assertNull((new WithdrawalPeriodValidator)->getMinimumHarvestDate($this->plot->id)['min_harvest_date']);

        $form = Livewire::test(CreateHarvest::class)->set('plot_id', (string) $this->plot->id)
            ->assertSet('hasActiveWithdrawal', true);
        $entries = $this->encode($form->get('activeWithdrawalTreatments'));
        $this->assertStringContainsString(self::UNVERIFIABLE, $entries);
        $this->assertSame($author === 'owner', str_contains($entries, '01/04/2026'));
    }

    #[DataProvider('roles')]
    public function test_saved_records_and_pac_metadata_never_copy_foreign_details(string $role): void
    {
        $this->scenario($role);
        $treatments = [['previous', 'private', '2026-05-10', 37], ['owner', 'own', '2026-05-14', 1]];
        $this->applyAll($treatments);
        $before = PhytosanitaryTreatment::with('activity')->orderBy('id')->get()->toArray();

        $this->saveHarvestForm();
        $harvest = AgriculturalActivity::forUser($this->owner->id)->ofType('harvest')->sole();

        $this->assertStringContainsString('seguro desde 16/06/2026', $harvest->notes);
        $this->assertStringContainsString(self::NOTICE, $harvest->notes);
        $this->assertNoForeignDetail($treatments, $harvest->notes);
        $this->assertSame($before, PhytosanitaryTreatment::with('activity')->orderBy('id')->get()->toArray());

        $report = $this->queuedNotebook();
        $errors = collect($report->report_metadata['pac_compliance']['errors'])
            ->firstWhere('activity_id', $harvest->id)['errors'];

        $this->assertSame('completed', $report->processing_status, (string) $report->processing_error);
        $this->assertSame([self::NOTICE.' No cosechar antes del 16/06/2026.'], $errors);
        $this->assertLessThan(100, $report->report_metadata['compliance_percentage']);
        $this->assertNoForeignDetail($treatments, $this->encode($errors));
        $this->assertStringNotContainsString(self::FOREIGN_NAME, $this->encode($report->report_metadata));
        $this->assertStringNotContainsString(self::FOREIGN_NUMBER, $this->encode($report->report_metadata));

        $dashboard = Livewire::test(PacComplianceDashboard::class)->set('timeRange', 'all');
        $this->assertStringContainsString(self::NOTICE, $this->encode($dashboard->get('criticalErrors')));
        $dashboard->assertDontSee(self::FOREIGN_NAME)->assertDontSee(self::FOREIGN_NUMBER);
    }

    #[DataProvider('roles')]
    public function test_the_daily_alert_of_a_previous_treatment_is_neutral(string $role): void
    {
        $this->scenario($role);
        $treatments = [['previous', 'private', '2026-05-12', 10], ['previous', 'global', '2026-05-01', 37]];
        $this->applyAll($treatments);

        [$payload, $mail] = $this->sendAlert();

        $this->assertNull($payload['treatment_id']);
        $this->assertNull($payload['activity_id']);
        $this->assertSame(self::NOTICE.' No cosechar antes del 07/06/2026.', $payload['product_name']);
        $this->assertSame('2026-06-07', $payload['safe_date']);
        $this->assertEquals(18, $payload['days_remaining']);
        $this->assertStringContainsString('No cosechar antes del 07/06/2026.', implode("\n", $mail->introLines));
        $this->assertNull($mail->actionUrl);
        $this->assertNoForeignDetail($treatments, implode("\n", $mail->introLines));
        $this->assertNoForeignDetail($treatments, $this->encode($payload));
    }

    #[DataProvider('roles')]
    public function test_an_own_alert_reports_the_restriction_that_really_applies(string $role): void
    {
        $this->scenario($role);
        $treatments = [['owner', 'own', '2026-05-12', 10], ['previous', 'private', '2026-05-01', 37]];
        $this->applyAll($treatments);

        [$payload, $mail] = $this->sendAlert();
        $body = implode("\n", $mail->introLines);

        $this->assertSame('Producto propio', $payload['product_name']);
        $this->assertSame('2026-06-07', $payload['safe_date']);
        $this->assertEquals(18, $payload['days_remaining']);
        $this->assertStringContainsString('**Producto:** Producto propio', $body);
        $this->assertStringContainsString('12/05/2026', $body);
        $this->assertStringContainsString('**Fecha segura para cosecha:** 07/06/2026', $body);
        $this->assertNotNull($mail->actionUrl);
        $this->assertStringNotContainsString(self::FOREIGN_NAME, $body.$this->encode($payload));
        $this->assertStringNotContainsString('01/05/2026', $body.$this->encode($payload));
    }

    public function test_the_minimum_harvest_date_is_the_latest_and_stays_neutral(): void
    {
        $this->scenario();
        $this->applyAll([['previous', 'private', '2026-05-10', 37], ['owner', 'own', '2026-05-14', 1]]);

        $minimum = (new WithdrawalPeriodValidator)->getMinimumHarvestDate($this->plot->id);

        $this->assertSame('2026-06-16', $minimum['min_harvest_date']->toDateString());
        $this->assertSame(
            ['date' => null, 'product' => 'Producto no disponible', 'withdrawal_period' => null],
            $minimum['last_treatment']
        );
    }

    public function test_someone_who_no_longer_owns_the_plot_gets_no_date_from_others(): void
    {
        $this->scenario();
        $this->applyAll([['previous', 'private', '2026-05-15', 10]]);
        $harvest = $this->harvest();
        $this->plot->forceFill(['viticulturist_id' => $this->stranger->id])->saveQuietly();

        $result = (new WithdrawalPeriodValidator)->validateHarvest($harvest->harvest->fresh());
        $this->assertSame([self::NOTICE], $result['errors']);

        $form = Livewire::test(CreateHarvest::class)->set('plot_id', (string) $this->plot->id);
        $this->assertSame([], $form->get('activeWithdrawalTreatments'));
    }

    public function test_the_margin_warning_gives_no_date_to_a_former_plot_owner(): void
    {
        $this->scenario();
        $this->applyAll([['previous', 'private', '2026-05-09', 10]]);
        $harvest = $this->harvest();
        $validator = new WithdrawalPeriodValidator;

        $this->assertSame(
            ['Cosecha muy cercana al plazo de seguridad. Solo 1 día(s) de margen.'],
            $validator->validateHarvest($harvest->harvest->fresh())['warnings']
        );

        $this->plot->forceFill(['viticulturist_id' => $this->stranger->id])->saveQuietly();

        $this->assertSame(
            ['Cosecha muy cercana al plazo de seguridad.'],
            $validator->validateHarvest($harvest->harvest->fresh())['warnings']
        );
    }

    public function test_the_own_error_wording_does_not_hint_at_later_applications_of_others(): void
    {
        $this->scenario();
        $this->applyAll([['owner', 'own', '2026-05-10', 37], ['previous', 'private', '2026-05-14', 1]]);

        $errors = (new WithdrawalPeriodValidator)->validateHarvest($this->harvest()->harvest)['errors'];

        $this->assertStringContainsString('Último tratamiento: Producto propio', $errors[0]);
    }

    public function test_a_queued_alert_reads_the_current_plot_owner(): void
    {
        $this->scenario();
        $this->applyAll([['owner', 'own', '2026-05-12', 10]]);
        $treatment = PhytosanitaryTreatment::with(['activity.plot', 'product'])->sole();
        $notification = new WithdrawalPeriodEnding($treatment, now()->startOfDay()->addDays(2), 2);
        $this->plot->forceFill(['viticulturist_id' => $this->stranger->id])->saveQuietly();
        $this->applyAll([['previous', 'private', '2026-05-15', 30]]);

        $payload = $notification->toArray($this->owner);

        $this->assertSame('2026-05-22', $payload['safe_date']);
        $this->assertEquals(2, $payload['days_remaining']);
    }

    public function test_an_own_alert_says_when_another_restriction_runs_longer(): void
    {
        $this->scenario();
        $this->applyAll([['owner', 'own', '2026-05-12', 10], ['previous', 'private', '2026-05-01', 37]]);

        $body = implode("\n", $this->sendAlert()[1]->introLines);

        $this->assertStringContainsString('Otra restricción de la parcela prolonga la fecha segura.', $body);
        $this->assertStringNotContainsString('finalizará pronto', $body);
    }

    public function test_a_real_reassignment_keeps_the_restriction_without_the_identity(): void
    {
        $this->scenario('producer');
        $this->applyAll([['owner', 'own', '2026-05-15', 10]]);
        $managed = $this->user('viticulturist');
        WineryViticulturist::create([
            'viticulturist_id' => $managed->id, 'parent_viticulturist_id' => $this->owner->id,
            'source' => WineryViticulturist::SOURCE_VITICULTURIST, 'assigned_by' => $this->owner->id,
        ]);

        Livewire::test(EditPlot::class, ['plot' => $this->plot->fresh()])
            ->set('viticulturist_id', $managed->id)
            ->call('update')
            ->assertHasNoErrors();

        $this->owner = $managed;
        $this->actingAs($managed);
        $this->campaign = Campaign::getOrCreateActiveForYear($managed->id);
        $result = (new WithdrawalPeriodValidator)->validateHarvest($this->harvest()->harvest);

        $this->assertSame([self::NOTICE.' No cosechar antes del 25/05/2026.'], $result['errors']);
    }

    public function test_the_number_of_queries_does_not_grow_with_the_history(): void
    {
        $this->scenario();
        $this->applyAll([['owner', 'own', '2026-05-01', 5]]);
        $harvest = $this->harvest()->harvest->load('activity.plot');
        $count = function () use ($harvest): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            (new WithdrawalPeriodValidator)->validateHarvest($harvest);

            return count(DB::getQueryLog());
        };
        $one = $count();
        $this->applyAll([['previous', 'private', '2026-05-02', 5], ['owner', 'global', '2026-05-03', 5]]);

        $this->assertSame($one, $count());
    }

    /** @param list<array{string, string, string, int}> $treatments */
    private function applyAll(array $treatments): void
    {
        foreach ($treatments as [$author, $case, $date, $days]) {
            $activity = $this->activityBy($author, 'phytosanitary', $date);
            PhytosanitaryTreatment::create([
                'activity_id' => $activity->id, 'product_id' => $this->productFor($case, $days)->id,
                'area_treated' => 1, 'dose_per_hectare' => 2.5, 'treatment_justification' => 'Mildiu',
                'applicator_ropo_number' => 'ROPO-9', 'reentry_period_days' => 2, 'spray_volume' => 300,
            ]);
        }
    }

    private function productFor(string $case, int $days): PhytosanitaryProduct
    {
        $attributes = ['withdrawal_period_days' => $days, 'registration_status' => 'active'];

        return match ($case) {
            'private' => $this->product('foreign', $attributes),
            'third' => PhytosanitaryProduct::create($attributes + [
                'user_id' => $this->user('viticulturist')->id, 'name' => self::THIRD_NAME,
                'registration_number' => 'ES-33333333', 'active' => true,
            ]),
            default => $this->product($case, $attributes),
        };
    }

    private function activityBy(string $author, string $type, string $date): AgriculturalActivity
    {
        $authorId = $author === 'owner' ? $this->owner->id : $this->stranger->id;

        return AgriculturalActivity::create([
            'activity_type' => $type, 'viticulturist_id' => $authorId, 'activity_date' => $date,
            'plot_id' => $this->plot->id, 'phenological_stage' => 'brotacion',
            'campaign_id' => $author === 'owner'
                ? $this->campaign->id
                : Campaign::getOrCreateActiveForYear($authorId)->id,
        ]);
    }

    private function harvest(): AgriculturalActivity
    {
        $activity = $this->activityBy('owner', 'harvest', self::TODAY);
        Harvest::factory()->create([
            'activity_id' => $activity->id,
            'plot_planting_id' => PlotPlanting::where('plot_id', $this->plot->id)->value('id'),
        ]);

        return $activity->fresh();
    }

    /**
     * Nothing about another owner's treatment may appear: product, number, application date or period.
     *
     * @param list<array{string, string, string, int}> $treatments
     */
    private function assertNoForeignDetail(array $treatments, string $content): void
    {
        $ownDates = collect($treatments)->where(0, 'owner')->pluck(2)->all();
        foreach ([self::FOREIGN_NAME, self::FOREIGN_NUMBER, 'ES-33333333', self::THIRD_NAME] as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }
        foreach ($treatments as [$author, $case, $date, $days]) {
            if ($author !== 'previous') {
                continue;
            }
            $this->assertStringNotContainsString("Plazo de seguridad: {$days} días", $content);
            if (! in_array($date, $ownDates, true)) {
                $this->assertStringNotContainsString(date('d/m/Y', strtotime($date)), str_replace('\/', '/', $content));
            }
            if ($case === 'global' && ! collect($treatments)->where(0, 'owner')->contains(1, 'global')) {
                $this->assertStringNotContainsString('Producto de catalogo', $content);
            }
        }
    }

    private function saveHarvestForm(): void
    {
        $planting = PlotPlanting::where('plot_id', $this->plot->id)->firstOrFail();

        Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $this->plot->id)
            ->set('plot_planting_id', $planting->id)
            ->set('harvest_start_date', self::TODAY)
            ->set('total_weight', 1000)
            ->set('destination_type', 'self_consumption')
            ->set('workType', 'individual')
            ->set('crew_member_id', $this->owner->id)
            ->set('withdrawalAcknowledged', true)
            ->set('withdrawalReason', 'Motivo suficientemente largo para la prueba')
            ->call('save')
            ->assertHasNoErrors();
    }

    private function queuedNotebook(): OfficialReport
    {
        Storage::fake('local');
        Mail::fake();
        Notification::fake();
        $this->app->bind('dompdf.wrapper', fn () => new class
        {
            public function loadView(): self
            {
                return $this;
            }

            public function setPaper(): self
            {
                return $this;
            }

            public function output(): string
            {
                return 'pdf';
            }
        });
        \Barryvdh\DomPDF\Facade\Pdf::clearResolvedInstances();
        DigitalSignature::createOrUpdateForUser($this->owner->id, 'firma-secreta');
        $this->plot->update(['area' => 5]);
        $this->plot->sigpacCodes()->attach(SigpacCode::create(['code' => '2807900000100001001'])->id);
        $report = OfficialReport::factory()->create([
            'user_id' => $this->owner->id, 'report_type' => 'full_digital_notebook', 'processing_status' => 'pending',
            'report_metadata' => [], 'pdf_path' => null, 'signature_metadata' => null,
        ]);

        (new GenerateOfficialReportJob($report->id, $this->owner->id, 'full_digital_notebook', ['campaign_id' => $this->campaign->id]))
            ->handle(app(OfficialReportService::class));

        return $report->fresh();
    }

    /** @return array{array<string, mixed>, \Illuminate\Notifications\Messages\MailMessage} */
    private function sendAlert(): array
    {
        auth()->logout();
        Cache::flush();
        Notification::fake();

        $this->artisan('treatments:send-withdrawal-alerts')->assertSuccessful();

        $notification = Notification::sent($this->owner, WithdrawalPeriodEnding::class)->sole();
        Notification::assertNotSentTo($this->stranger, WithdrawalPeriodEnding::class);

        return [$notification->toArray($this->owner), $notification->toMail($this->owner)];
    }

    private function encode(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
