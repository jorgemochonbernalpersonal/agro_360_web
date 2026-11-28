<?php

namespace Tests\Feature\Viticulturist\DigitalNotebook;

use App\Livewire\Viticulturist\DigitalNotebook\CreatePhytosanitaryTreatment;
use App\Livewire\Viticulturist\DigitalNotebook\CreatePostHarvest;
use App\Livewire\Viticulturist\DigitalNotebook\EditPhytosanitaryTreatment;
use App\Livewire\Viticulturist\DigitalNotebook\EditPostHarvest;
use App\Livewire\Viticulturist\DigitalNotebook\PostHarvestIndex;
use App\Livewire\Viticulturist\DigitalNotebook\TreatmentIndex;
use App\Models\AgriculturalActivity;
use App\Models\Campaign;
use App\Models\CrewMember;
use App\Models\PhytosanitaryProduct;
use App\Models\PhytosanitaryTreatment;
use App\Models\Plot;
use App\Models\PostHarvestTreatment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PhytoProductOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private const FOREIGN_NAME = 'Formula privada XYZ';

    private const FOREIGN_NUMBER = 'ES-55555555';

    private const MISSING_ID = 999999;

    public static function forms(): array
    {
        $cases = [];
        foreach (['viticulturist', 'producer'] as $role) {
            foreach (['treatment create', 'treatment edit', 'post harvest create', 'post harvest edit'] as $form) {
                $cases["$role, $form"] = [$role, $form];
            }
        }

        return $cases;
    }

    public static function formNames(): array
    {
        return [
            'treatment create' => ['treatment create'],
            'treatment edit' => ['treatment edit'],
            'post harvest create' => ['post harvest create'],
            'post harvest edit' => ['post harvest edit'],
        ];
    }

    #[DataProvider('forms')]
    public function test_own_global_and_own_inactive_products_are_saved(string $role, string $name): void
    {
        $actor = $this->actor($role);
        $this->actingAs($actor);
        $products = $this->products($actor);

        foreach (['own', 'global', 'inactive'] as $case) {
            [$form, $detail] = $this->form($name, $actor);
            $form->set('product_id', (string) $products[$case]->id)
                ->call($this->action($name))->assertHasNoErrors();

            $this->assertSame($products[$case]->id, $this->savedProductId($name, $detail), $case);
        }
    }

    #[DataProvider('forms')]
    public function test_foreign_product_is_rejected_like_a_missing_one(string $role, string $name): void
    {
        $actor = $this->actor($role);
        $this->actingAs($actor);
        $products = $this->products($actor);
        $errors = [];

        foreach (['foreign' => $products['foreign']->id, 'missing' => self::MISSING_ID] as $case => $id) {
            [$form, $detail] = $this->form($name, $actor);
            $before = $this->counts();
            $original = $detail?->product_id;

            $form->set('product_id', (string) $id);
            $this->assertNoForeignData($form);
            $form->call($this->action($name))->assertHasErrors('product_id');
            $this->assertNoForeignData($form);

            $this->assertSame($before, $this->counts(), $case);
            $this->assertSame($original, $detail?->fresh()->product_id, $case);
            $errors[$case] = $form->errors()->get('product_id');
        }

        $this->assertSame($errors['missing'], $errors['foreign']);
    }

    public function test_empty_product_keeps_its_current_contract(): void
    {
        $actor = $this->actor('viticulturist');
        $this->actingAs($actor);

        foreach (['post harvest create', 'post harvest edit'] as $name) {
            [$form, $detail] = $this->form($name, $actor);
            $form->set('product_id', '')->call($this->action($name))->assertHasNoErrors();
            $this->assertNull($this->savedProductId($name, $detail));
        }

        foreach (['treatment create', 'treatment edit'] as $name) {
            [$form] = $this->form($name, $actor);
            $form->set('product_id', '')->call($this->action($name))->assertHasErrors(['product_id' => 'required']);
        }
    }

    #[DataProvider('formNames')]
    public function test_array_product_id_does_not_expose_foreign_data(string $name): void
    {
        $actor = $this->actor('viticulturist');
        $this->actingAs($actor);
        $products = $this->products($actor);
        [$form] = $this->form($name, $actor);
        $before = $this->counts();

        $form->set('product_id', [$products['foreign']->id]);

        $this->assertNoForeignData($form);
        $this->assertSame($before, $this->counts());
    }

    public function test_historical_foreign_product_is_not_displayed_when_editing(): void
    {
        $actor = $this->actor('viticulturist');
        $this->actingAs($actor);
        $products = $this->products($actor);

        foreach (['phytosanitary' => EditPhytosanitaryTreatment::class, 'post_harvest' => EditPostHarvest::class] as $type => $component) {
            [$activity, $detail] = $this->existing($actor, $type, $products['foreign']->id);

            $form = Livewire::test($component, ['activity' => $activity]);

            $this->assertNoForeignData($form);
            $this->assertSame($products['foreign']->id, $detail->fresh()->product_id);
        }
    }

    #[DataProvider('formNames')]
    public function test_reused_snapshot_is_denied_to_other_roles_and_guests(string $name): void
    {
        $actor = $this->actor('viticulturist');
        $products = $this->products($actor);

        foreach (['winery', 'supervisor', 'admin', null] as $role) {
            $this->actingAs($actor);
            [$form, $detail] = $this->form($name, $actor);
            $form->set('product_id', (string) $products['own']->id);
            $before = $this->counts();
            $original = $detail?->product_id;

            $role ? $this->actingAs($this->actor($role)) : $this->app['auth']->logout();

            $form->call($this->action($name))->assertForbidden();
            $this->assertSame($before, $this->counts(), (string) $role);
            $this->assertSame($original, $detail?->fresh()->product_id, (string) $role);
        }
    }

    #[DataProvider('formNames')]
    public function test_other_roles_cannot_open_the_form(string $name): void
    {
        $actor = $this->actor('viticulturist');
        $detail = null;
        if (str_ends_with($name, 'edit')) {
            [$activity] = $this->existing($actor, str_starts_with($name, 'treatment') ? 'phytosanitary' : 'post_harvest');
            $detail = ['activity' => $activity];
        }

        foreach (['winery', 'supervisor', 'admin'] as $role) {
            $this->actingAs($this->actor($role));

            Livewire::test($this->formComponent($name), $detail ?? [])->assertForbidden();
        }
    }

    #[DataProvider('formNames')]
    public function test_foreign_plot_is_denied_without_writing(string $name): void
    {
        $actor = $this->actor('viticulturist');
        $foreignPlot = Plot::factory()->forViticulturist($this->actor('viticulturist'))->create();
        $this->actingAs($actor);
        [$form] = $this->form($name, $actor);
        $before = $this->counts();

        $form->set('plot_id', (string) $foreignPlot->id)->call($this->action($name));

        $this->assertNotEmpty($form->errors()->get('plot_id'));
        $this->assertSame($before, $this->counts());
    }

    public static function editForms(): array
    {
        return ['treatment' => ['treatment edit'], 'post harvest' => ['post harvest edit']];
    }

    #[DataProvider('editForms')]
    public function test_another_viticulturist_cannot_take_over_a_reused_edit_snapshot(string $name): void
    {
        $actor = $this->actor('viticulturist');
        $intruder = $this->actor('viticulturist');
        $this->actingAs($actor);
        [$form, $detail] = $this->form($name, $actor);
        $intruderPlot = Plot::factory()->forViticulturist($intruder)->create();
        $this->actingAs($intruder);

        $form->set('plot_id', (string) $intruderPlot->id)->assertForbidden();

        $this->assertSame($actor->id, $detail->activity->fresh()->viticulturist_id);
    }

    #[DataProvider('editForms')]
    public function test_activity_locked_after_opening_cannot_be_updated(string $name): void
    {
        $actor = $this->actor('viticulturist');
        $this->actingAs($actor);
        [$form, $detail] = $this->form($name, $actor);
        $detail->activity->forceFill(['is_locked' => true])->saveQuietly();

        $form->set('notes', 'late change')->call('update')->assertForbidden();

        $this->assertNotSame('late change', $detail->activity->fresh()->notes);
    }

    public function test_replaying_the_snapshot_over_http_is_denied_to_a_winery(): void
    {
        $actor = $this->actor('viticulturist');
        $products = $this->products($actor);
        $page = $this->actingAs($actor)->get(route('viticulturist.digital-notebook.treatment.create'))->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', $page, $matches);
        $snapshot = collect($matches[1])->map(fn ($raw) => html_entity_decode($raw, ENT_QUOTES))
            ->first(fn ($json) => str_contains($json, 'create-phytosanitary-treatment'));
        $this->assertNotNull($snapshot);

        $this->actingAs($this->actor('winery'));
        $response = $this->withHeaders(['X-Livewire' => 'true'])->postJson(app('livewire')->getUpdateUri(), [
            'components' => [['snapshot' => $snapshot, 'updates' => ['product_id' => (string) $products['own']->id], 'calls' => []]],
        ]);

        $response->assertForbidden();
        $this->assertStringNotContainsString('Propio', $response->getContent());
    }

    public function test_lists_hide_historical_foreign_products(): void
    {
        $actor = $this->actor('viticulturist');
        $this->actingAs($actor);
        $products = $this->products($actor);

        foreach (['phytosanitary' => TreatmentIndex::class, 'post_harvest' => PostHarvestIndex::class] as $type => $component) {
            $this->existing($actor, $type, $products['foreign']->id);
            $this->existing($actor, $type, $products['own']->id);
            $this->existing($actor, $type, $products['global']->id);

            Livewire::test($component)
                ->assertSee('Propio')
                ->assertSee('Catalogo')
                ->assertDontSee(self::FOREIGN_NAME);
        }
    }

    public static function historicalCases(): array
    {
        $cases = [];
        foreach (['viticulturist', 'producer'] as $role) {
            foreach (['phytosanitary', 'post_harvest'] as $type) {
                $cases["$role, $type"] = [$role, $type];
            }
        }

        return $cases;
    }

    #[DataProvider('historicalCases')]
    public function test_historical_foreign_product_blocks_a_notes_only_update(string $role, string $type): void
    {
        $actor = $this->actor($role);
        $this->actingAs($actor);
        $products = $this->products($actor);
        [$activity, $detail] = $this->historical($actor, $type, $products['foreign']->id);

        $form = Livewire::test($this->editComponent($type), ['activity' => $activity])
            ->set('notes', 'updated notes')->call('update');

        $this->assertSame(['product_id'], $form->errors()->keys());
        $this->assertNull($activity->fresh()->notes);
        $this->assertSame($products['foreign']->id, $detail->fresh()->product_id);
        $this->assertNoForeignData($form);
    }

    #[DataProvider('historicalCases')]
    public function test_historical_foreign_product_error_is_shown_in_the_form(string $role, string $type): void
    {
        $actor = $this->actor($role);
        $this->actingAs($actor);
        $products = $this->products($actor);
        [$activity] = $this->historical($actor, $type, $products['foreign']->id);

        $form = Livewire::test($this->editComponent($type), ['activity' => $activity])
            ->set('notes', 'updated notes')->call('update');

        $this->assertStringContainsString(e($form->errors()->first('product_id')), $form->html());

        if ($type === 'post_harvest') {
            $this->assertSame(__('Selecciona un producto'), $form->errors()->first('product_id'));
        }
    }

    #[DataProvider('historicalCases')]
    public function test_historical_record_is_recovered_with_an_allowed_product(string $role, string $type): void
    {
        $actor = $this->actor($role);
        $this->actingAs($actor);
        $products = $this->products($actor);
        [$activity, $detail] = $this->historical($actor, $type, $products['foreign']->id);

        Livewire::test($this->editComponent($type), ['activity' => $activity])
            ->set('notes', 'updated notes')->call('update')->assertHasErrors('product_id')
            ->set('product_id', (string) $products['own']->id)->call('update')->assertHasNoErrors();

        $this->assertSame($products['own']->id, $detail->fresh()->product_id);
        $this->assertSame('updated notes', $activity->fresh()->notes);
        $this->assertSame($actor->id, $activity->fresh()->viticulturist_id);
    }

    public static function notebookRoles(): array
    {
        return ['viticulturist' => ['viticulturist'], 'producer' => ['producer']];
    }

    #[DataProvider('notebookRoles')]
    public function test_historical_post_harvest_record_is_recovered_without_a_product(string $role): void
    {
        $actor = $this->actor($role);
        $this->actingAs($actor);
        $products = $this->products($actor);
        [$activity, $detail] = $this->historical($actor, 'post_harvest', $products['foreign']->id);
        $detail->update(['dose_per_hectare' => 2, 'dose_unit' => 'L/ha', 'water_volume_liters' => 50,
            'reentry_interval_hours' => 24, 'notes' => 'historical notes']);
        $activity->forceFill(['notes' => 'historical notes', 'weather_conditions' => 'Soleado'])->saveQuietly();
        $ignored = ['product_id' => true, 'updated_at' => true];
        $detailBefore = array_diff_key($detail->fresh()->getAttributes(), $ignored);
        $activityBefore = array_diff_key($activity->fresh()->getAttributes(), $ignored);

        Livewire::test(EditPostHarvest::class, ['activity' => $activity->fresh()])
            ->call('update')->assertHasErrors('product_id')
            ->set('product_id', '')->call('update')->assertHasNoErrors();

        $this->assertNull($detail->fresh()->product_id);
        $this->assertEquals($detailBefore, array_diff_key($detail->fresh()->getAttributes(), $ignored));
        $this->assertEquals($activityBefore, array_diff_key($activity->fresh()->getAttributes(), $ignored));
    }

    #[DataProvider('notebookRoles')]
    public function test_unlisted_stored_product_has_a_disabled_neutral_option(string $role): void
    {
        $actor = $this->actor($role);
        $this->actingAs($actor);
        $products = $this->products($actor);
        [$activity, $detail] = $this->historical($actor, 'post_harvest', $products['foreign']->id);
        $option = '/<option value="'.$products['foreign']->id.'" disabled>\s*'.preg_quote(__('Selecciona un producto'), '/').'\s*<\/option>/';

        $form = Livewire::test(EditPostHarvest::class, ['activity' => $activity]);

        $this->assertMatchesRegularExpression($option, $form->html());
        $this->assertNoForeignData($form);
        $this->assertSame($products['foreign']->id, $detail->fresh()->product_id);

        $form->set('product_id', (string) $products['own']->id);

        $this->assertDoesNotMatchRegularExpression('/<option[^>]*disabled/', $form->html());
    }

    public function test_listed_or_empty_product_has_no_disabled_option(): void
    {
        $actor = $this->actor('viticulturist');
        $this->actingAs($actor);
        $products = $this->products($actor);

        foreach ([$products['own']->id, null] as $productId) {
            [$activity] = $this->existing($actor, 'post_harvest', $productId);

            $html = Livewire::test(EditPostHarvest::class, ['activity' => $activity])->html();

            $this->assertDoesNotMatchRegularExpression('/<option[^>]*disabled/', $html, (string) $productId);
        }
    }

    public static function validUnlistedProducts(): array
    {
        return ['own inactive' => ['inactive'], 'global' => ['global']];
    }

    /** The web lists only offer own active products, but these stored values remain valid. */
    #[DataProvider('validUnlistedProducts')]
    public function test_valid_unlisted_stored_product_is_kept_when_only_notes_change(string $case): void
    {
        $actor = $this->actor('viticulturist');
        $this->actingAs($actor);
        $products = $this->products($actor);
        [$activity, $detail] = $this->historical($actor, 'post_harvest', $products[$case]->id);

        $form = Livewire::test(EditPostHarvest::class, ['activity' => $activity]);

        $this->assertStringContainsString('value="'.$products[$case]->id.'" disabled', $form->html());
        $form->set('notes', 'updated notes')->call('update')->assertHasNoErrors();
        $this->assertSame($products[$case]->id, $detail->fresh()->product_id);
    }

    #[DataProvider('historicalCases')]
    public function test_another_users_activity_cannot_be_opened_for_editing(string $role, string $type): void
    {
        $owner = $this->actor('viticulturist');
        [$activity] = $this->existing($owner, $type);
        $this->actingAs($this->actor($role));

        Livewire::test($this->editComponent($type), ['activity' => $activity])->assertForbidden();
    }

    private function editComponent(string $type): string
    {
        return $type === 'phytosanitary' ? EditPhytosanitaryTreatment::class : EditPostHarvest::class;
    }

    /**
     * A stored record complete enough to be saved again without filling any other field.
     *
     * @return array{0: AgriculturalActivity, 1: PhytosanitaryTreatment|PostHarvestTreatment}
     */
    private function historical(User $actor, string $type, int $productId): array
    {
        [$activity, $detail] = $this->existing($actor, $type, $productId);
        $member = CrewMember::firstOrCreate(['viticulturist_id' => $actor->id, 'assigned_by' => $actor->id], ['crew_id' => null]);
        $activity->forceFill(['crew_member_id' => $member->id])->saveQuietly();

        $detail->update($type === 'phytosanitary'
            ? ['dose_per_hectare' => 1, 'treatment_justification' => 'Justificacion de prueba',
                'applicator_ropo_number' => 'ROPO-1', 'reentry_period_days' => 1, 'spray_volume' => 100]
            : ['treated_area_ha' => 1]);

        return [$activity->fresh(), $detail];
    }

    private function actor(string $role): User
    {
        $user = User::factory()->create(['role' => $role, 'email_verified_at' => now()]);
        $user->forceFill(['can_login' => true])->save();
        Campaign::factory()->forViticulturist($user)->create(['active' => true, 'year' => now()->year]);

        return $user;
    }

    /** @return array<string, PhytosanitaryProduct> */
    private function products(User $actor): array
    {
        $make = fn (?int $userId, string $name, array $extra = []) => PhytosanitaryProduct::create(
            $extra + ['user_id' => $userId, 'name' => $name, 'registration_number' => 'ES-11111111', 'active' => true]
        );

        return [
            'own' => $make($actor->id, 'Propio'),
            'global' => $make(null, 'Catalogo'),
            'inactive' => $make($actor->id, 'Inactivo', ['active' => false]),
            'foreign' => $make($this->actor('viticulturist')->id, self::FOREIGN_NAME, [
                'registration_number' => self::FOREIGN_NUMBER, 'withdrawal_period_days' => 37, 'toxicity_class' => 'III',
            ]),
        ];
    }

    private function formComponent(string $name): string
    {
        return [
            'treatment create' => CreatePhytosanitaryTreatment::class,
            'treatment edit' => EditPhytosanitaryTreatment::class,
            'post harvest create' => CreatePostHarvest::class,
            'post harvest edit' => EditPostHarvest::class,
        ][$name];
    }

    private function action(string $name): string
    {
        return str_ends_with($name, 'edit') ? 'update' : 'save';
    }

    /**
     * Opens a form filled with valid data. Edit forms also return the existing detail record.
     *
     * @return array{0: Testable, 1: PhytosanitaryTreatment|PostHarvestTreatment|null}
     */
    private function form(string $name, User $actor): array
    {
        $isTreatment = str_starts_with($name, 'treatment');
        $detail = null;
        $parameters = [];

        if (str_ends_with($name, 'edit')) {
            [$activity, $detail] = $this->existing($actor, $isTreatment ? 'phytosanitary' : 'post_harvest');
            $parameters = ['activity' => $activity];
            $plotId = $activity->plot_id;
        } else {
            $plotId = Plot::factory()->forViticulturist($actor)->create()->id;
        }

        $form = Livewire::test($this->formComponent($name), $parameters)
            ->set('plot_id', (string) $plotId)->set('phenological_stage', 'brotacion')
            ->set('workType', 'individual')->set('crew_member_id', (string) $actor->id);

        $fields = $isTreatment
            ? ['dose_per_hectare' => '1', 'area_treated' => '1', 'treatment_justification' => 'Justificacion de prueba',
                'applicator_ropo_number' => 'ROPO-1', 'reentry_period_days' => '1', 'spray_volume' => '100']
            : ['application_type' => 'other', 'treated_area_ha' => '1'];

        foreach ($fields as $field => $value) {
            $form->set($field, $value);
        }

        return [$form, $detail];
    }

    /** @return array{0: AgriculturalActivity, 1: PhytosanitaryTreatment|PostHarvestTreatment} */
    private function existing(User $actor, string $type, ?int $productId = null): array
    {
        $activity = AgriculturalActivity::create([
            'activity_type' => $type, 'viticulturist_id' => $actor->id, 'activity_date' => now()->toDateString(),
            'plot_id' => Plot::factory()->forViticulturist($actor)->create()->id,
            'campaign_id' => Campaign::where('viticulturist_id', $actor->id)->value('id'),
            'phenological_stage' => 'brotacion',
        ])->fresh();

        $productId ??= $type === 'phytosanitary' ? $this->placeholderProduct($actor)->id : null;

        $detail = $type === 'phytosanitary'
            ? PhytosanitaryTreatment::create(['activity_id' => $activity->id, 'product_id' => $productId, 'area_treated' => 1])
            : PostHarvestTreatment::create(['activity_id' => $activity->id, 'product_id' => $productId, 'application_type' => 'other']);

        return [$activity, $detail];
    }

    private function placeholderProduct(User $actor): PhytosanitaryProduct
    {
        return PhytosanitaryProduct::create(
            ['user_id' => $actor->id, 'name' => 'Previo', 'registration_number' => 'ES-11111111', 'active' => true]
        );
    }

    private function savedProductId(string $name, PhytosanitaryTreatment|PostHarvestTreatment|null $detail): ?int
    {
        $model = str_starts_with($name, 'treatment') ? PhytosanitaryTreatment::class : PostHarvestTreatment::class;

        return ($detail ? $detail->fresh() : $model::latest('id')->firstOrFail())->product_id;
    }

    private function counts(): array
    {
        return [AgriculturalActivity::count(), PhytosanitaryTreatment::count(), PostHarvestTreatment::count()];
    }

    private function assertNoForeignData(Testable $form): void
    {
        $html = $form->html();

        foreach ([self::FOREIGN_NAME, self::FOREIGN_NUMBER, 'Toxicidad clase III', '<strong>37 '] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
    }
}
