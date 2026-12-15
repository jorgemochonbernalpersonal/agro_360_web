<?php

namespace Tests\Feature\Viticulturist\DigitalNotebook\Harvest;

use App\Livewire\Viticulturist\DigitalNotebook\CreateHarvest;
use App\Models\AgriculturalActivity;
use App\Models\Harvest;
use App\Models\PhytosanitaryTreatment;
use App\Models\PlotPlanting;
use App\Services\Validators\HarvestWithdrawalEvaluator;
use App\Services\Validators\WithdrawalPeriodValidator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

/**
 * Definitive contract of the safety period for a harvest, shared by the form and PAC.
 *
 * activity_date is the administrative record. The real picking is harvest_start_date..harvest_end_date.
 * A treatment restricts the harvest when it was applied on or before the last picking day and its safe
 * date (application date + withdrawal days) is later than the day picking starts. Picking on the safe
 * date itself is allowed. A treatment after the last picking day never matters.
 */
class HarvestWithdrawalContractTest extends TestCase
{
    use HistoricalForeignProductScenario, RefreshDatabase;

    private bool $preventedLazyLoading;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 5, 20)->setTime(10, 0));
        $this->preventedLazyLoading = Model::preventsLazyLoading();
        Model::preventLazyLoading(false);
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading($this->preventedLazyLoading);

        parent::tearDown();
    }

    /** treatments: [date, days|null, 'own'|'other'] */
    public static function cases(): array
    {
        $c = HarvestWithdrawalEvaluator::COMPLIANT;
        $n = HarvestWithdrawalEvaluator::NON_COMPLIANT;
        $u = HarvestWithdrawalEvaluator::UNVERIFIABLE;
        $t = [['2026-05-10', 10, 'own']];

        return [
            'A picked before the treatment, registered after' => [$t, '2026-05-12', '2026-05-05', null, $c],
            'B1 starts inside the period, registered at start' => [$t, '2026-05-18', '2026-05-18', '2026-05-25', $n],
            'B2 starts inside the period, registered after the end' => [$t, '2026-05-25', '2026-05-18', '2026-05-25', $n],
            'C ends inside the period' => [$t, '2026-05-20', '2026-05-15', '2026-05-18', $n],
            'D1 treatment during the picking, registered at start' => [$t, '2026-05-08', '2026-05-08', '2026-05-14', $n],
            'D2 treatment during the picking, registered at end' => [$t, '2026-05-14', '2026-05-08', '2026-05-14', $n],
            'E entirely after the safe date' => [$t, '2026-05-25', '2026-05-25', '2026-05-27', $c],
            'G1 the longest period governs' => [[['2026-05-01', 30, 'own'], ['2026-05-10', 5, 'own']], '2026-05-20', '2026-05-20', null, $n],
            'G2 several treatments, all elapsed' => [[['2026-05-01', 10, 'own'], ['2026-05-10', 5, 'own']], '2026-05-20', '2026-05-20', null, $c],
            'H treatment of the previous owner' => [[['2026-05-10', 10, 'other']], '2026-05-15', '2026-05-15', null, $n],
            'K application without treatment data' => [[['2026-05-10', null, 'own']], '2026-05-20', '2026-05-20', null, $u],
            'L picking exactly on the safe date' => [$t, '2026-05-20', '2026-05-20', null, $c],
            'L2 one day before the safe date' => [$t, '2026-05-19', '2026-05-19', null, $n],
            'M no treatments' => [[], '2026-05-20', '2026-05-20', null, $c],
            'N treatment after the last picking day' => [[['2026-05-20', 10, 'own']], '2026-05-20', '2026-05-10', '2026-05-15', $c],
        ];
    }

    #[DataProvider('cases')]
    public function test_the_form_pac_and_the_evaluator_agree_for_the_same_harvest(array $treatments, string $registered, string $start, ?string $end, string $status): void
    {
        $this->scenario();
        foreach ($treatments as [$date, $days, $who]) {
            $this->treated($date, $days, $who === 'own' ? $this->owner->id : $this->stranger->id);
        }
        $warns = $status !== HarvestWithdrawalEvaluator::COMPLIANT;

        $form = $this->fill(Livewire::test(CreateHarvest::class), $registered, $start, $end)->assertSet('hasActiveWithdrawal', $warns);
        if ($warns) {
            $form->set('withdrawalAcknowledged', true)->set('withdrawalReason', 'Motivo suficientemente largo para la prueba');
        }
        $form->call('save')->assertHasNoErrors();

        $harvest = Harvest::with('activity.plot')->sole();
        $pac = (new WithdrawalPeriodValidator)->validateHarvest($harvest);
        $evaluated = (new HarvestWithdrawalEvaluator)->evaluate($this->plot->id, $harvest->harvest_start_date, $harvest->harvest_end_date);

        $this->assertSame($status, $evaluated['status'], 'shared evaluator');
        $this->assertSame($status, $pac['status'], 'PAC');
        $this->assertSame($status === HarvestWithdrawalEvaluator::COMPLIANT, $pac['is_valid']);
    }

    public function test_i_a_harvest_without_a_reliable_picking_start_is_unverifiable_never_compliant(): void
    {
        $this->scenario();
        $this->treated('2026-05-01', 10, $this->owner->id);
        $harvest = $this->savedHarvest('2026-05-25', '2026-05-25', null);

        $harvest->harvest_start_date = null;
        $pac = (new WithdrawalPeriodValidator)->validateHarvest($harvest);

        $this->assertSame(HarvestWithdrawalEvaluator::UNVERIFIABLE, $pac['status']);
        $this->assertFalse($pac['is_valid']);
        $this->assertNotEmpty($pac['errors']);
    }

    public function test_f_inconsistent_dates_are_unverifiable_in_the_evaluator(): void
    {
        $this->scenario();
        $evaluator = new HarvestWithdrawalEvaluator;

        $this->assertSame(HarvestWithdrawalEvaluator::UNVERIFIABLE, $evaluator->evaluate($this->plot->id, null, null)['status']);
        $this->assertSame(
            HarvestWithdrawalEvaluator::UNVERIFIABLE,
            $evaluator->evaluate($this->plot->id, now()->setDate(2026, 5, 25), now()->setDate(2026, 5, 20))['status']
        );
    }

    public function test_j_editing_the_real_dates_changes_the_verdict_in_both_directions(): void
    {
        $this->scenario();
        $this->treated('2026-05-10', 10, $this->owner->id);
        $harvest = $this->savedHarvest('2026-05-25', '2026-05-25', null);
        $pac = fn () => (new WithdrawalPeriodValidator)->validateHarvest($harvest->fresh()->load('activity.plot'))['status'];

        $this->assertSame(HarvestWithdrawalEvaluator::COMPLIANT, $pac());

        $harvest->update(['harvest_start_date' => '2026-05-18']);
        $this->assertSame(HarvestWithdrawalEvaluator::NON_COMPLIANT, $pac());

        $harvest->update(['harvest_start_date' => '2026-05-21']);
        $this->assertSame(HarvestWithdrawalEvaluator::COMPLIANT, $pac());
    }

    public function test_the_activity_date_alone_never_certifies_compliance(): void
    {
        $this->scenario();
        $this->treated('2026-05-10', 10, $this->owner->id);
        $harvest = $this->savedHarvest('2026-05-30', '2026-05-18', null);

        $this->assertSame(HarvestWithdrawalEvaluator::NON_COMPLIANT, (new WithdrawalPeriodValidator)->validateHarvest($harvest->load('activity.plot'))['status']);
    }

    public function test_a_null_period_is_never_read_as_zero_days(): void
    {
        $this->scenario();
        $this->treated('2026-05-10', null, $this->owner->id);

        $result = (new HarvestWithdrawalEvaluator)->evaluate($this->plot->id, now()->setDate(2026, 5, 25), null);

        $this->assertSame(HarvestWithdrawalEvaluator::UNVERIFIABLE, $result['status']);
    }

    public function test_the_previous_owner_treatment_is_neutral_in_the_form_and_in_pac(): void
    {
        $this->scenario();
        $this->treatedWithForeignProduct('2026-05-10', 10);

        $form = $this->fill(Livewire::test(CreateHarvest::class), '2026-05-15', '2026-05-15', null)->assertSet('hasActiveWithdrawal', true);
        $serialized = json_encode($form->get('activeWithdrawalTreatments'));
        $form->set('withdrawalAcknowledged', true)->set('withdrawalReason', 'Motivo suficientemente largo para la prueba')
            ->call('save')->assertHasNoErrors();
        $pac = (new WithdrawalPeriodValidator)->validateHarvest(Harvest::with('activity.plot')->sole());

        foreach ([$serialized, json_encode($pac)] as $visible) {
            $this->assertStringNotContainsString(self::FOREIGN_NAME, $visible);
            $this->assertStringNotContainsString(self::FOREIGN_NUMBER, $visible);
            $this->assertStringNotContainsString('10/05/2026', $visible);
            $this->assertStringNotContainsString((string) $this->stranger->email, $visible);
        }
        $this->assertSame(HarvestWithdrawalEvaluator::NON_COMPLIANT, $pac['status']);
    }

    private function savedHarvest(string $registered, string $start, ?string $end): Harvest
    {
        $this->fill(Livewire::test(CreateHarvest::class), $registered, $start, $end)
            ->set('withdrawalAcknowledged', true)->set('withdrawalReason', 'Motivo suficientemente largo para la prueba')
            ->call('save')->assertHasNoErrors();

        return Harvest::with('activity.plot')->latest('id')->firstOrFail();
    }

    private function fill($form, string $registered, string $start, ?string $end)
    {
        return $form
            ->set('plot_id', (string) $this->plot->id)
            ->set('plot_planting_id', PlotPlanting::where('plot_id', $this->plot->id)->value('id'))
            ->set('activity_date', $registered)
            ->set('harvest_start_date', $start)
            ->set('harvest_end_date', $end ?? '')
            ->set('total_weight', 1000)
            ->set('destination_type', 'self_consumption')
            ->set('workType', 'individual')
            ->set('crew_member_id', $this->owner->id);
    }

    private function treated(string $date, ?int $days, int $viticulturistId): void
    {
        $product = $days === null ? null : $this->product('own', ['withdrawal_period_days' => $days, 'registration_status' => 'active']);
        $this->applyTreatment($date, $viticulturistId, $product);
    }

    private function treatedWithForeignProduct(string $date, int $days): void
    {
        $this->applyTreatment($date, $this->stranger->id, $this->product('foreign', ['withdrawal_period_days' => $days, 'registration_status' => 'active']));
    }

    /** A null product leaves an application without treatment data: its period cannot be verified. */
    private function applyTreatment(string $date, int $viticulturistId, $product): void
    {
        $activity = AgriculturalActivity::create([
            'activity_type' => 'phytosanitary', 'viticulturist_id' => $viticulturistId, 'activity_date' => $date,
            'plot_id' => $this->plot->id, 'phenological_stage' => 'brotacion', 'campaign_id' => $this->campaign->id,
        ]);

        if ($product) {
            PhytosanitaryTreatment::create(['activity_id' => $activity->id, 'product_id' => $product->id, 'area_treated' => 1]);
        }
    }
}
