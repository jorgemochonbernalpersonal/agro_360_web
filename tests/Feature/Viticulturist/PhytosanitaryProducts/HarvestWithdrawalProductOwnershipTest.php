<?php

namespace Tests\Feature\Viticulturist\PhytosanitaryProducts;

use App\Console\Commands\SendWithdrawalPeriodAlertsCommand;
use App\Livewire\Viticulturist\DigitalNotebook\CreateHarvest;
use App\Livewire\Viticulturist\DigitalNotebook\EditHarvest;
use App\Models\AgriculturalActivity;
use App\Models\Harvest;
use App\Models\PhytosanitaryProduct;
use App\Models\PlotPlanting;
use App\Notifications\WithdrawalPeriodEnding;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

class HarvestWithdrawalProductOwnershipTest extends TestCase
{
    use HistoricalForeignProductScenario, RefreshDatabase;

    private const REASON = 'Cosecha de emergencia por condiciones meteorológicas adversas';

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

    public static function rolesAndProducts(): array
    {
        $cases = [];
        foreach (['viticulturist', 'producer'] as $role) {
            $cases["$role own"] = [$role, 'own', 'Producto propio'];
            $cases["$role global"] = [$role, 'global', 'Producto de catalogo'];
            $cases["$role foreign"] = [$role, 'foreign', self::HIDDEN_LABEL];
        }

        return $cases;
    }

    #[DataProvider('rolesAndProducts')]
    public function test_create_panel_keeps_the_warning_and_labels_the_product(string $role, string $case, string $label): void
    {
        $this->scenario($role);
        $this->treatment($this->product($case));

        $form = Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $this->plot->id)
            ->assertSet('hasActiveWithdrawal', true)
            ->assertSee($label);

        $this->assertSame([[
            'product_name' => $label,
            'application_date' => '15/04/2026',
            'withdrawal_days' => 37,
            'safe_date' => '22/05/2026',
            'days_remaining' => now()->diffInDays(now()->setDate(2026, 5, 22)->startOfDay(), false),
        ]], array_values($form->get('activeWithdrawalTreatments')));

        $this->assertForeignIdentityAbsent($case, $form->html());
    }

    #[DataProvider('rolesAndProducts')]
    public function test_saved_harvest_notes_copy_only_the_authorized_label(string $role, string $case, string $label): void
    {
        $this->scenario($role);
        $this->treatment($this->product($case));
        $planting = PlotPlanting::where('plot_id', $this->plot->id)->firstOrFail();
        PlotPlanting::create(['plot_id' => $this->plot->id, 'area_planted' => 1.0, 'status' => 'active']);

        Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $this->plot->id)
            ->set('plot_planting_id', $planting->id)
            ->set('harvest_start_date', now()->toDateString())
            ->set('total_weight', 1000)
            ->set('destination_type', 'self_consumption')
            ->set('workType', 'individual')
            ->set('crew_member_id', $this->owner->id)
            ->set('withdrawalAcknowledged', true)
            ->set('withdrawalReason', self::REASON)
            ->call('save')
            ->assertHasNoErrors();

        $notes = AgriculturalActivity::where('activity_type', 'harvest')->sole()->notes;
        $this->assertStringContainsString('COSECHA CON PLAZO DE SEGURIDAD ACTIVO', $notes);
        $this->assertStringContainsString("- $label (aplicado el 15/04/2026, seguro desde 22/05/2026)", $notes);
        $this->assertForeignIdentityAbsent($case, $notes);
    }

    #[DataProvider('rolesAndProducts')]
    public function test_edit_panel_labels_the_product(string $role, string $case, string $label): void
    {
        $this->scenario($role);
        $this->treatment($this->product($case));
        $activity = $this->activity('harvest', 0);
        $harvest = Harvest::factory()->create([
            'activity_id' => $activity->id,
            'plot_planting_id' => PlotPlanting::where('plot_id', $this->plot->id)->value('id'),
        ]);

        $form = Livewire::test(EditHarvest::class, ['harvest' => $harvest->id])
            ->set('plot_id', (string) $this->plot->id)
            ->assertSet('hasActiveWithdrawal', true)
            ->assertSee($label);

        $this->assertForeignIdentityAbsent($case, $form->html());
    }

    public function test_historical_notes_are_not_rewritten(): void
    {
        $this->scenario();
        $this->treatment($this->product('foreign'));
        $historical = $this->activity('harvest', 1);
        $historical->forceFill(['notes' => 'Texto previo '.self::FOREIGN_NAME])->saveQuietly();

        Livewire::test(CreateHarvest::class)->set('plot_id', (string) $this->plot->id);

        $this->assertSame('Texto previo '.self::FOREIGN_NAME, $historical->fresh()->notes);
    }

    #[DataProvider('rolesAndProducts')]
    public function test_alert_command_notifies_without_session(string $role, string $case, string $label): void
    {
        $this->scenario($role);
        $this->treatment($this->product($case));
        auth()->logout();
        Cache::flush();
        Notification::fake();

        $this->artisan(SendWithdrawalPeriodAlertsCommand::class)->assertSuccessful();

        $sent = Notification::sent($this->owner, WithdrawalPeriodEnding::class);
        $this->assertCount(1, $sent);
        $notification = $sent->first();

        $payload = $notification->toArray($this->owner);
        $this->assertSame(['treatment_id', 'activity_id', 'product_name', 'safe_date', 'days_remaining'], array_keys($payload));
        $this->assertSame($label, $payload['product_name']);
        $this->assertSame('2026-05-22', $payload['safe_date']);
        $this->assertEquals(2, $payload['days_remaining']);

        $mail = $notification->toMail($this->owner);
        $body = implode("\n", $mail->introLines);
        $this->assertStringContainsString("**Producto:** $label", $body);
        $this->assertStringContainsString('22/05/2026', $body);
        $this->assertForeignIdentityAbsent($case, $body.json_encode($payload));
    }

    public function test_product_without_owner_column_is_not_authorized(): void
    {
        $this->scenario();
        $id = $this->product('foreign')->id;

        $partial = PhytosanitaryProduct::query()->select('id', 'name')->findOrFail($id);

        $this->assertFalse($partial->isAvailableTo($this->owner->id));
    }

    private function assertForeignIdentityAbsent(string $case, string $content): void
    {
        $this->assertStringNotContainsString(self::FOREIGN_NAME, $content, $case);
        $this->assertStringNotContainsString(self::FOREIGN_NUMBER, $content, $case);
    }
}
