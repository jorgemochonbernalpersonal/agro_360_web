<?php

namespace Tests\Feature\Viticulturist\DigitalNotebook\Harvest;

use App\Livewire\Viticulturist\DigitalNotebook\CreateHarvest;
use App\Livewire\Viticulturist\DigitalNotebook\EditHarvest;
use App\Models\AgriculturalActivity;
use App\Models\Campaign;
use App\Models\Harvest;
use App\Models\PhytosanitaryTreatment;
use App\Models\PlotPlanting;
use App\Services\Validators\WithdrawalPeriodValidator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

class HarvestDateWithdrawalTest extends TestCase
{
    use HistoricalForeignProductScenario, RefreshDatabase;

    private const TODAY = '2026-05-20';

    private const REASON = 'Motivo suficientemente largo para la prueba';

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

    /** Application date, period, activity date, start date, expected safe date (null: no warning). */
    public static function harvestDates(): array
    {
        $cases = [
            'today inside' => ['2026-05-15', 10, self::TODAY, self::TODAY, '25/05/2026'],
            'backdated inside an expired period' => ['2026-05-01', 10, '2026-05-05', '2026-05-05', '11/05/2026'],
            'backdated on the application day' => ['2026-05-01', 10, '2026-05-01', '2026-05-01', '11/05/2026'],
            'backdated on the safe date' => ['2026-05-01', 10, '2026-05-11', '2026-05-11', null],
            'backdated after the safe date' => ['2026-05-01', 5, '2026-05-10', '2026-05-10', null],
            'future after the safe date' => ['2026-05-15', 10, '2026-05-30', '2026-05-30', null],
            'treatment after the harvest' => ['2026-05-15', 10, '2026-05-05', '2026-05-05', null],
            'picked inside, registered later' => ['2026-05-01', 10, self::TODAY, '2026-05-05', '11/05/2026'],
            'treated between picking and registration' => ['2026-05-15', 10, self::TODAY, '2026-05-05', null],
            // SEG-HARVEST-PAC-DATES-CONTRACT: the registration date no longer extends the window; before it warned ('11/05/2026').
            'registration date inside, later start' => ['2026-05-01', 10, '2026-05-05', self::TODAY, null],
        ];

        $matrix = [];
        foreach (['viticulturist', 'producer'] as $role) {
            foreach ($cases as $name => $case) {
                $matrix["{$role} {$name}"] = [$role, ...$case];
            }
        }

        return $matrix;
    }

    #[DataProvider('harvestDates')]
    public function test_the_restriction_is_evaluated_on_the_harvest_date(
        string $role,
        string $applied,
        int $days,
        string $activityDate,
        string $startDate,
        ?string $safeDate
    ): void {
        $this->scenario($role);
        $this->apply($this->owner->id, $applied, $days);

        $form = $this->form($activityDate, $startDate);

        $form->assertSet('hasActiveWithdrawal', $safeDate !== null);
        $this->assertSame(
            $safeDate === null ? [] : [$safeDate],
            array_column($form->get('activeWithdrawalTreatments'), 'safe_date')
        );

        $form->call('save');

        if ($safeDate === null) {
            $form->assertHasNoErrors();
            $this->assertSame((string) $form->get('notes'), (string) $this->savedActivity()->notes);

            return;
        }

        $form->assertHasErrors(['withdrawalAcknowledged', 'withdrawalReason']);
        $this->assertSame(0, Harvest::count());
    }

    public function test_a_treatment_applied_while_the_harvest_was_running_is_reported(): void
    {
        $this->scenario();
        $this->apply($this->owner->id, '2026-05-08', 10);

        $this->form('2026-05-05', '2026-05-05')
            ->assertSet('hasActiveWithdrawal', false)
            ->set('harvest_end_date', '2026-05-09')
            ->assertSet('hasActiveWithdrawal', true)
            ->call('save')
            ->assertHasErrors(['withdrawalAcknowledged']);
    }

    public function test_a_zero_day_treatment_during_the_harvest_does_not_restrict_it(): void
    {
        $this->scenario();
        $this->apply($this->owner->id, '2026-05-08', 0);

        $this->form('2026-05-05', '2026-05-05')
            ->set('harvest_end_date', '2026-05-09')
            ->assertSet('hasActiveWithdrawal', false);
    }

    #[DataProvider('roles')]
    public function test_the_longest_restriction_governs_a_backdated_harvest(string $role): void
    {
        $this->scenario($role);
        $this->apply($this->owner->id, '2026-04-01', 37);
        $this->apply($this->owner->id, '2026-05-01', 1);

        $form = $this->form('2026-05-05');

        $this->assertSame(['08/05/2026'], array_column($form->get('activeWithdrawalTreatments'), 'safe_date'));
        $form->call('save')->assertHasErrors(['withdrawalAcknowledged']);
    }

    #[DataProvider('roles')]
    public function test_after_a_transfer_the_backdated_restriction_stays_neutral(string $role): void
    {
        $this->scenario($role);
        $this->apply($this->stranger->id, '2026-05-01', 10);

        $form = $this->form('2026-05-05');
        $entries = $form->get('activeWithdrawalTreatments');

        $this->assertSame(
            [WithdrawalPeriodValidator::previousRestrictionNotice(now()->setDate(2026, 5, 11))],
            array_column($entries, 'product_name')
        );
        $this->assertSame(['—'], array_column($entries, 'application_date'));
        $form->assertDontSee(self::FOREIGN_NAME)->assertDontSee(self::FOREIGN_NUMBER)->assertDontSee('01/05/2026');
        $form->call('save')->assertHasErrors(['withdrawalAcknowledged']);
        $this->assertSame(0, Harvest::count());
    }

    public function test_own_and_foreign_restrictions_are_both_reported(): void
    {
        $this->scenario();
        $this->apply($this->stranger->id, '2026-04-01', 60);
        $this->apply($this->owner->id, '2026-05-01', 10);

        $entries = $this->form('2026-05-05')->get('activeWithdrawalTreatments');

        $this->assertSame(['11/05/2026', '31/05/2026'], array_column($entries, 'safe_date'));
        $this->assertSame('Producto propio', $entries[0]['product_name']);
        $this->assertStringContainsString('31/05/2026', $entries[1]['product_name']);
    }

    public function test_an_incomplete_record_dated_after_the_harvest_does_not_restrict_it(): void
    {
        $this->scenario();
        AgriculturalActivity::create([
            'activity_type' => 'phytosanitary', 'viticulturist_id' => $this->owner->id,
            'activity_date' => '2026-05-10', 'plot_id' => $this->plot->id, 'campaign_id' => $this->campaign->id,
        ]);

        $this->form('2026-05-05')->assertSet('hasActiveWithdrawal', false)
            ->set('activity_date', '2026-05-12')
            ->set('harvest_start_date', '2026-05-12')
            ->assertSet('hasActiveWithdrawal', true);
    }

    public function test_changing_the_date_refreshes_the_warning_and_drops_the_acknowledgement(): void
    {
        $this->scenario();
        $this->apply($this->owner->id, '2026-05-01', 10);
        $this->apply($this->owner->id, '2026-05-15', 10);

        $this->form('2026-05-05')
            ->set('withdrawalAcknowledged', true)
            ->set('withdrawalReason', self::REASON)
            ->set('activity_date', self::TODAY)
            ->set('harvest_start_date', self::TODAY)
            ->assertSet('hasActiveWithdrawal', true)
            ->assertSet('withdrawalAcknowledged', false)
            ->assertSet('withdrawalReason', '')
            ->call('save')
            ->assertHasErrors(['withdrawalAcknowledged']);

        $this->assertSame(0, Harvest::count());
    }

    #[DataProvider('roles')]
    public function test_the_server_recomputes_a_manipulated_warning(string $role): void
    {
        $this->scenario($role);
        $this->apply($this->owner->id, '2026-05-15', 10);

        $this->form(self::TODAY)
            ->set('hasActiveWithdrawal', false)
            ->set('activeWithdrawalTreatments', [])
            ->call('save')
            ->assertSet('hasActiveWithdrawal', true)
            ->assertHasErrors(['withdrawalAcknowledged', 'withdrawalReason']);

        $this->assertSame(0, Harvest::count());
    }

    public function test_an_acknowledgement_given_without_the_warning_is_not_accepted(): void
    {
        $this->scenario();
        $this->apply($this->owner->id, '2026-05-15', 10);

        $this->form(self::TODAY)
            ->set('activeWithdrawalTreatments', [])
            ->set('hasActiveWithdrawal', false)
            ->set('withdrawalAcknowledged', true)
            ->set('withdrawalReason', self::REASON)
            ->call('save')
            ->assertHasErrors(['withdrawalAcknowledged']);

        $this->assertSame(0, Harvest::count());
    }

    public function test_a_short_reason_is_rejected(): void
    {
        $this->scenario();
        $this->apply($this->owner->id, '2026-05-01', 10);

        $this->form('2026-05-05')
            ->set('withdrawalAcknowledged', true)
            ->set('withdrawalReason', 'corto')
            ->call('save')
            ->assertHasErrors(['withdrawalReason']);

        $this->assertSame(0, Harvest::count());
    }

    #[DataProvider('roles')]
    public function test_an_accepted_risk_is_saved_with_its_reason(string $role): void
    {
        $this->scenario($role);
        $this->apply($this->owner->id, '2026-05-01', 10);

        $this->acknowledged($this->form('2026-05-05'))->call('save')->assertHasNoErrors();

        $activity = $this->savedActivity();
        $this->assertStringContainsString('Motivo: '.self::REASON, $activity->notes);
        $this->assertStringContainsString('seguro desde 11/05/2026', $activity->notes);
        $this->assertFalse((new WithdrawalPeriodValidator)->validateHarvest($activity->harvest)['is_valid']);
    }

    public function test_a_date_in_another_format_is_rejected(): void
    {
        $this->scenario();

        $this->form(self::TODAY)->set('activity_date', 'yesterday')->call('save')->assertHasErrors(['activity_date']);

        $this->assertSame(0, Harvest::count());
    }

    #[DataProvider('roles')]
    public function test_editing_into_a_restriction_requires_and_keeps_the_reason(string $role): void
    {
        $this->scenario($role);
        $this->apply($this->owner->id, '2026-05-01', 10);
        $this->form(self::TODAY)->set('notes', 'Nota original')->call('save')->assertHasNoErrors();
        $harvest = $this->savedActivity()->harvest;

        $this->editForm($harvest)
            ->set('activity_date', '2026-05-05')
            ->set('harvest_start_date', '2026-05-05')
            ->assertSet('hasActiveWithdrawal', true)
            ->call('update')
            ->assertHasErrors(['withdrawalAcknowledged', 'withdrawalReason']);
        $this->assertSame(self::TODAY, $this->savedActivity()->activity_date->toDateString());

        $this->editForm($harvest)
            ->set('activity_date', '2026-05-05')
            ->set('harvest_start_date', '2026-05-05')
            ->set('hasActiveWithdrawal', false)
            ->call('update')
            ->assertHasErrors(['withdrawalAcknowledged']);

        $this->acknowledged($this->editForm($harvest)
            ->set('activity_date', '2026-05-05')
            ->set('harvest_start_date', '2026-05-05'))
            ->call('update')
            ->assertHasNoErrors();

        $notes = $this->savedActivity()->notes;
        $this->assertSame('2026-05-05', $this->savedActivity()->activity_date->toDateString());
        $this->assertStringContainsString('Motivo: '.self::REASON, $notes);
        $this->assertStringContainsString('Nota original', $notes);

        $this->acknowledged($this->editForm($harvest->fresh()))->call('update')->assertHasNoErrors();

        $this->assertSame(1, substr_count($this->savedActivity()->notes, 'Motivo: '.self::REASON));
    }

    public function test_editing_a_harvest_outside_any_restriction_keeps_the_notes(): void
    {
        $this->scenario();
        $this->apply($this->owner->id, '2026-05-15', 10);
        $this->form('2026-05-05')->set('notes', 'Nota original')->call('save')->assertHasNoErrors();

        $this->editForm($this->savedActivity()->harvest)
            ->assertSet('hasActiveWithdrawal', false)
            ->call('update')
            ->assertHasNoErrors();

        $this->assertSame('Nota original', $this->savedActivity()->notes);
    }

    private function apply(int $authorId, string $date, int $days): void
    {
        $own = $authorId === $this->owner->id;
        $activity = AgriculturalActivity::create([
            'activity_type' => 'phytosanitary', 'viticulturist_id' => $authorId, 'activity_date' => $date,
            'plot_id' => $this->plot->id, 'phenological_stage' => 'brotacion',
            'campaign_id' => $own ? $this->campaign->id : Campaign::getOrCreateActiveForYear($authorId)->id,
        ]);
        PhytosanitaryTreatment::create([
            'activity_id' => $activity->id,
            'product_id' => $this->product($own ? 'own' : 'foreign', [
                'withdrawal_period_days' => $days, 'registration_status' => 'active',
            ])->id,
            'area_treated' => 1,
        ]);
    }

    private function form(string $activityDate, ?string $startDate = null): Testable
    {
        return Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $this->plot->id)
            ->set('plot_planting_id', PlotPlanting::where('plot_id', $this->plot->id)->value('id'))
            ->set('activity_date', $activityDate)
            ->set('harvest_start_date', $startDate ?? $activityDate)
            ->set('total_weight', 1000)
            ->set('destination_type', 'self_consumption')
            ->set('workType', 'individual')
            ->set('crew_member_id', $this->owner->id);
    }

    private function editForm(Harvest $harvest): Testable
    {
        return Livewire::test(EditHarvest::class, ['harvest' => $harvest->id])
            ->set('workType', 'individual')
            ->set('crew_member_id', $this->owner->id);
    }

    private function acknowledged(Testable $form): Testable
    {
        return $form->set('withdrawalAcknowledged', true)->set('withdrawalReason', self::REASON);
    }

    private function savedActivity(): AgriculturalActivity
    {
        return AgriculturalActivity::with(['harvest', 'plot'])->where('activity_type', 'harvest')->sole();
    }
}
