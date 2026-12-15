<?php

namespace Tests\Feature\Viticulturist;

use App\Livewire\Viticulturist\QuickEntry;
use App\Models\AgriculturalActivity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

class QuickEntryPhytosanitaryTest extends TestCase
{
    use HistoricalForeignProductScenario, RefreshDatabase;

    #[DataProvider('roles')]
    public function test_choosing_phytosanitary_opens_the_full_form(string $role): void
    {
        $this->scenario($role);

        Livewire::test(QuickEntry::class)
            ->assertViewHas('activityTypes', fn (array $types) => array_key_exists('phytosanitary', $types))
            ->call('selectType', 'phytosanitary')
            ->assertRedirect(route("{$role}.digital-notebook.treatment.create"))
            ->assertSet('step', 1);

        $this->assertSame(0, AgriculturalActivity::count());
    }

    #[DataProvider('roles')]
    public function test_a_forced_phytosanitary_save_creates_nothing(string $role): void
    {
        $this->scenario($role);

        $this->quickForm('phytosanitary')
            ->call('save')
            ->assertRedirect(route("{$role}.digital-notebook.treatment.create"));

        $this->assertSame(0, AgriculturalActivity::count());
    }

    public static function forgedTypes(): array
    {
        return [
            'capitalised' => ['Phytosanitary'],
            'upper case' => ['PHYTOSANITARY'],
            'trailing space' => ['phytosanitary '],
            'unknown' => ['anything'],
        ];
    }

    #[DataProvider('forgedTypes')]
    public function test_a_forged_activity_type_creates_nothing(string $type): void
    {
        $this->scenario();

        $this->quickForm($type)->call('save')->assertHasErrors(['activityType']);

        $this->assertSame(0, AgriculturalActivity::count());
    }

    public static function quickTypes(): array
    {
        $matrix = [];
        foreach (['viticulturist', 'producer'] as $role) {
            foreach (['observation', 'irrigation', 'fertilization', 'pruning', 'cultural', 'harvest', 'post_harvest'] as $type) {
                $matrix["{$role} {$type}"] = [$role, $type];
            }
        }

        return $matrix;
    }

    #[DataProvider('quickTypes')]
    public function test_the_other_categories_are_still_saved(string $role, string $type): void
    {
        $this->scenario($role);

        $this->quickForm($type)->call('save')->assertHasNoErrors()->assertNoRedirect();

        $this->assertSame($type, AgriculturalActivity::sole()->activity_type);
    }

    public static function plans(): array
    {
        return [
            'viticulturist with plan' => ['viticulturist', true],
            'viticulturist without plan' => ['viticulturist', false],
            'producer with plan' => ['producer', true],
        ];
    }

    #[DataProvider('plans')]
    public function test_the_destination_form_is_available(string $role, bool $beta): void
    {
        $this->scenario($role);
        $this->owner->forceFill(['is_beta_user' => $beta])->save();

        $this->actingAs($this->owner->fresh())
            ->get(route("{$role}.digital-notebook.treatment.create"))
            ->assertOk();
    }

    private function quickForm(string $type): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::test(QuickEntry::class)
            ->set('activityType', $type)
            ->set('plotId', $this->plot->id)
            ->set('activityDate', now()->toDateString());
    }
}
