<?php

namespace Tests\Feature\Viticulturist\PhytosanitaryProducts;

use App\Livewire\Viticulturist\Calendar;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

class CalendarProductOwnershipTest extends TestCase
{
    use HistoricalForeignProductScenario, RefreshDatabase;

    private bool $preventedLazyLoading;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 5, 20)->setTime(10, 0));
        // The day modal already lazy loads the pest relation; production does not guard against it.
        $this->preventedLazyLoading = Model::preventsLazyLoading();
        Model::preventLazyLoading(false);
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading($this->preventedLazyLoading);

        parent::tearDown();
    }

    #[DataProvider('roles')]
    public function test_own_and_global_product_names_stay_visible(string $role): void
    {
        $this->scenario($role);
        $this->treatment($this->product('own'));
        $this->treatment($this->product('global'));

        $this->openDay()
            ->assertSee('Producto propio')
            ->assertSee('Producto de catalogo')
            ->assertDontSee(self::HIDDEN_LABEL);
    }

    #[DataProvider('roles')]
    public function test_historical_foreign_product_keeps_the_activity_and_hides_its_identity(string $role): void
    {
        $this->scenario($role);
        $activity = $this->treatment($this->product('foreign'));

        $calendar = $this->openDay()
            ->assertSee(self::HIDDEN_LABEL)
            ->assertDontSee(self::FOREIGN_NAME)
            ->assertDontSee(self::FOREIGN_NUMBER);

        $this->assertSame([$activity->id], $calendar->get('selectedActivity')->modelKeys());

        $calendar->set('activityType', 'phytosanitary')
            ->assertSee(self::HIDDEN_LABEL)
            ->assertDontSee(self::FOREIGN_NAME)
            ->assertDontSee(self::FOREIGN_NUMBER);
    }

    public function test_missing_product_renders_the_neutral_label(): void
    {
        $this->scenario();
        $activity = $this->treatment($this->product('own'));
        Schema::disableForeignKeyConstraints();
        $activity->phytosanitaryTreatment()->update(['product_id' => 999999]);
        Schema::enableForeignKeyConstraints();

        $this->openDay()->assertSee(self::HIDDEN_LABEL)->assertDontSee('Producto propio');
    }

    public function test_activity_without_treatment_renders(): void
    {
        $this->scenario();
        $this->activity('phytosanitary');

        $this->openDay()->assertOk()->assertDontSee(self::HIDDEN_LABEL);
    }

    private function openDay(): Testable
    {
        return Livewire::test(Calendar::class)
            ->call('loadActivitiesForDate', now()->subDays(35)->toDateString());
    }
}
