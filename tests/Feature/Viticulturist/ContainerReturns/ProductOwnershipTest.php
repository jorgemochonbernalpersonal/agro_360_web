<?php

namespace Tests\Feature\Viticulturist\ContainerReturns;

use App\Livewire\Viticulturist\ContainerReturns\Create;
use App\Livewire\Viticulturist\ContainerReturns\Edit;
use App\Livewire\Viticulturist\ContainerReturns\Index;
use App\Models\Campaign;
use App\Models\PhytosanitaryContainerReturn;
use App\Models\PhytosanitaryProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProductOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'Producto reservado';

    private const SECRET_NUMBER = 'ES-77777777';

    public static function roles(): array
    {
        return ['viticultor' => ['viticulturist'], 'productor' => ['producer']];
    }

    #[DataProvider('roles')]
    public function test_create_fills_and_saves_own_global_and_inactive_products(string $role): void
    {
        $actor = $this->actor($role);
        $products = [
            $this->product($actor, 'Propio', 'ES-00000001'),
            $this->product(null, 'Catálogo global', 'ES-00000002'),
            $this->product($actor, 'Propio inactivo', 'ES-00000003', active: false),
        ];
        $this->actingAs($actor);

        foreach ($products as $product) {
            $this->createForm()
                ->set('phytosanitary_product_id', (string) $product->id)
                ->assertSet('product_name', $product->name)
                ->assertSet('registration_number', $product->registration_number)
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect();
        }

        $this->assertSame(
            array_column($products, 'id'),
            PhytosanitaryContainerReturn::orderBy('id')->pluck('phytosanitary_product_id')->all(),
        );
    }

    public function test_create_accepts_empty_and_untouched_product(): void
    {
        $this->actingAs($this->actor('viticulturist'));

        $this->createForm()->set('product_name', 'Libre')->set('phytosanitary_product_id', '')->call('save')->assertHasNoErrors();
        $this->createForm()->set('product_name', 'Libre')->call('save')->assertHasNoErrors();

        $this->assertSame([null, null], PhytosanitaryContainerReturn::pluck('phytosanitary_product_id')->all());
    }

    #[DataProvider('roles')]
    public function test_create_neither_reveals_nor_saves_a_foreign_or_missing_product(string $role): void
    {
        $foreign = $this->foreignProduct();
        $this->actingAs($this->actor($role));

        foreach ([$foreign->id, 999999] as $id) {
            $this->createForm()
                ->set('phytosanitary_product_id', (string) $id)
                ->assertSet('product_name', '')
                ->assertSet('registration_number', '')
                ->assertDontSee(self::SECRET)
                ->assertDontSee(self::SECRET_NUMBER)
                ->set('product_name', 'Libre')
                ->call('save')
                ->assertHasErrors(['phytosanitary_product_id']);
        }

        $this->assertSame(0, PhytosanitaryContainerReturn::count());
    }

    #[DataProvider('roles')]
    public function test_edit_accepts_own_global_inactive_and_empty(string $role): void
    {
        $actor = $this->actor($role);
        $values = [
            (string) $this->product($actor, 'Propio', 'ES-00000001')->id,
            (string) $this->product(null, 'Catálogo global', 'ES-00000002')->id,
            (string) $this->product($actor, 'Propio inactivo', 'ES-00000003', active: false)->id,
            '',
        ];
        $record = $this->containerReturn($actor, null);
        $this->actingAs($actor);

        foreach ($values as $value) {
            $this->editForm($record)->set('phytosanitary_product_id', $value)->call('save')->assertHasNoErrors();
            $this->assertSame($value === '' ? null : (int) $value, $record->fresh()->phytosanitary_product_id);
        }
    }

    #[DataProvider('roles')]
    public function test_edit_rejects_foreign_and_missing_products_without_writing(string $role): void
    {
        $actor = $this->actor($role);
        $foreign = $this->foreignProduct();
        $record = $this->containerReturn($actor, null);
        $before = $this->row($record);
        $this->actingAs($actor);

        foreach ([$foreign->id, 999999] as $id) {
            $this->editForm($record)
                ->set('phytosanitary_product_id', (string) $id)
                ->assertDontSee(self::SECRET)
                ->assertDontSee(self::SECRET_NUMBER)
                ->call('save')
                ->assertHasErrors(['phytosanitary_product_id']);
        }

        $this->assertEquals($before, $this->row($record));
    }

    public function test_rejection_is_visible_in_both_forms(): void
    {
        $actor = $this->actor('viticulturist');
        $foreign = $this->foreignProduct();
        $record = $this->containerReturn($actor, $foreign);
        $this->actingAs($actor);

        $forms = [
            $this->createForm()->set('product_name', 'Libre')->set('phytosanitary_product_id', (string) $foreign->id),
            $this->editForm($record),
        ];

        foreach ($forms as $form) {
            $form->call('save')->assertHasErrors(['phytosanitary_product_id']);
            $form->assertSee($form->errors()->first('phytosanitary_product_id'));
        }
    }

    public function test_create_snapshot_reused_by_another_user_cannot_use_the_product(): void
    {
        $author = $this->actor('viticulturist');
        $this->actingAs($author);
        $form = $this->createForm()
            ->set('phytosanitary_product_id', (string) $this->product($author, 'Del autor', 'ES-00000001')->id);

        $this->actingAs($this->actor('viticulturist'));

        $form->call('save')->assertHasErrors(['phytosanitary_product_id']);
        $this->assertSame(0, PhytosanitaryContainerReturn::count());
    }

    public function test_lookup_uses_the_user_who_runs_the_action(): void
    {
        $author = $this->actor('viticulturist');
        $product = $this->product($author, self::SECRET, self::SECRET_NUMBER);
        $this->actingAs($author);
        $form = $this->createForm();

        $this->actingAs($this->actor('viticulturist'));

        $form->set('phytosanitary_product_id', (string) $product->id)
            ->assertSet('product_name', '')
            ->assertSet('registration_number', '');
    }

    public function test_create_action_rechecks_the_role(): void
    {
        $this->actingAs($this->actor('viticulturist'));
        $form = $this->createForm()->set('product_name', 'Libre')->set('campaign_id', '');

        $this->actingAs($this->actor('winery'));

        $form->call('save')->assertForbidden();
        $this->assertSame(0, PhytosanitaryContainerReturn::count());
    }

    public function test_edit_snapshot_reused_by_another_user_is_forbidden(): void
    {
        $author = $this->actor('viticulturist');
        $record = $this->containerReturn($author, null);
        $before = $this->row($record);
        $this->actingAs($author);
        $form = $this->editForm($record);
        $intruder = $this->actor('viticulturist');
        $own = $this->product($intruder, 'Del intruso', 'ES-00000009');

        $this->actingAs($intruder);

        $form->set('phytosanitary_product_id', (string) $own->id)->call('save')->assertForbidden();
        $this->assertEquals($before, $this->row($record));
    }

    public function test_edit_action_rechecks_the_current_record_owner(): void
    {
        $actor = $this->actor('viticulturist');
        $record = $this->containerReturn($actor, null);
        $this->actingAs($actor);
        $form = $this->editForm($record)->set('product_name', 'Cambiado');

        $record->update(['viticulturist_id' => $this->actor('viticulturist')->id]);
        $before = $this->row($record);

        $form->call('save')->assertForbidden();
        $this->assertEquals($before, $this->row($record));
    }

    public function test_edit_action_rechecks_the_role(): void
    {
        $actor = $this->actor('viticulturist');
        $record = $this->containerReturn($actor, null);
        $before = $this->row($record);
        $this->actingAs($actor);
        $form = $this->editForm($record)->set('product_name', 'Cambiado');

        $actor->forceFill(['role' => 'winery'])->save();

        $form->call('save')->assertForbidden();
        $this->assertEquals($before, $this->row($record));
    }

    #[DataProvider('roles')]
    public function test_historical_foreign_reference_is_neither_shown_nor_reassigned(string $role): void
    {
        $actor = $this->actor($role);
        $foreign = $this->foreignProduct();
        $record = $this->containerReturn($actor, $foreign);
        $before = $this->row($record);
        $this->actingAs($actor);

        foreach (['index' => [], 'edit' => [$record]] as $page => $parameters) {
            $this->get(route("{$role}.container-returns.{$page}", $parameters))
                ->assertOk()->assertDontSee(self::SECRET)->assertDontSee(self::SECRET_NUMBER);
        }
        Livewire::test(Index::class)->assertDontSee(self::SECRET);
        $this->editForm($record)->assertDontSee(self::SECRET)->call('save')->assertHasErrors(['phytosanitary_product_id']);

        $this->assertEquals($before, $this->row($record));
        $this->assertSame(self::SECRET, $foreign->fresh()->name);
    }

    public function test_foreign_record_and_other_role_are_blocked_on_entry(): void
    {
        $record = $this->containerReturn($this->actor('viticulturist'), null);

        $this->actingAs($this->actor('viticulturist'))
            ->get(route('viticulturist.container-returns.edit', $record))->assertForbidden();
        $this->actingAs($this->actor('winery'))
            ->get(route('viticulturist.container-returns.create'))->assertForbidden();
    }

    private function createForm(): Testable
    {
        return Livewire::test(Create::class)
            ->set('containers_quantity', '1')
            ->set('collection_point', 'Punto');
    }

    private function editForm(PhytosanitaryContainerReturn $record): Testable
    {
        return Livewire::test(Edit::class, ['containerReturn' => $record]);
    }

    private function actor(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'email_verified_at' => now(),
            'can_login' => true,
            'is_beta_user' => true,
            'beta_ends_at' => now()->addYear(),
            'beta_access_granted' => true,
        ]);
    }

    /** Un owner nulo representa una fila del catálogo global. */
    private function product(?User $owner, string $name, string $number, bool $active = true): PhytosanitaryProduct
    {
        return PhytosanitaryProduct::create([
            'name' => $name,
            'registration_number' => $number,
            'withdrawal_period_days' => 1,
            'user_id' => $owner?->id,
            'active' => $active,
        ]);
    }

    private function foreignProduct(): PhytosanitaryProduct
    {
        return $this->product($this->actor('viticulturist'), self::SECRET, self::SECRET_NUMBER);
    }

    private function containerReturn(User $owner, ?PhytosanitaryProduct $product): PhytosanitaryContainerReturn
    {
        return PhytosanitaryContainerReturn::create([
            'campaign_id' => Campaign::getOrCreateActiveForYear($owner->id)->id,
            'viticulturist_id' => $owner->id,
            'phytosanitary_product_id' => $product?->id,
            'date' => '2026-05-01',
            'product_name' => 'Texto libre',
            'container_type' => 'plastic',
            'containers_quantity' => 2,
            'collection_system' => 'sigfito',
            'collection_point' => 'Punto 1',
            'active' => true,
        ]);
    }

    private function row(PhytosanitaryContainerReturn $record): object
    {
        return DB::table('phytosanitary_container_returns')->find($record->id);
    }
}
