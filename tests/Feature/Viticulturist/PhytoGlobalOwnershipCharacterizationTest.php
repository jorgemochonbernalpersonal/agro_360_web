<?php

namespace Tests\Feature\Viticulturist;

use App\Livewire\Admin\Users\Index as AdminUsers;
use App\Livewire\Viticulturist\ContainerReturns\Create as ContainerReturnCreate;
use App\Models\AgriculturalActivity;
use App\Models\Campaign;
use App\Models\PhytosanitaryContainerReturn;
use App\Models\PhytosanitaryProduct;
use App\Models\PhytosanitaryTreatment;
use App\Models\Plot;
use App\Models\PostHarvestTreatment;
use App\Models\ProductStock;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ProducerTestCase;

class PhytoGlobalOwnershipCharacterizationTest extends ProducerTestCase
{
    private const RETURNS = '/api/v1/viticulturist/container-returns';

    private const NOTEBOOK = '/api/v1/viticulturist/notebook';

    public static function applicationDeletionPaths(): array
    {
        return [
            'api DELETE /account' => ['api'],
            'admin livewire delete' => ['admin'],
            'scheduled users:delete-unverified' => ['unverified'],
            'viticulturists:purge-abandoned-ghosts' => ['ghost'],
        ];
    }

    #[DataProvider('applicationDeletionPaths')]
    public function test_application_deletion_paths_refuse_an_owner_with_a_private_product(string $path): void
    {
        $a = $this->actor('viticulturist');
        $b = $this->actor('viticulturist');
        $private = $this->product($a, 'Privado de A', 'ES-11111111');

        $this->deleteThrough($path, $a);

        $this->assertDatabaseHas('users', ['id' => $a->id]);
        $row = $private->fresh();
        $this->assertSame($a->id, $row->user_id);
        $this->assertFalse($this->usableBy($b, $row));
    }

    public function test_a_raw_foreign_key_delete_still_turns_the_private_product_into_a_global_one(): void
    {
        $path = 'sql';
        $a = $this->actor('viticulturist');
        $b = $this->actor('viticulturist');
        $private = $this->product($a, 'Privado de A', 'ES-11111111');
        $global = $this->product(null, 'Catalogo', 'ES-22222222');
        $this->assertFalse($this->usableBy($b, $private));

        $this->deleteThrough($path, $a);

        $this->assertDatabaseMissing('users', ['id' => $a->id]);
        $row = $private->fresh();
        $this->assertNotNull($row);
        $this->assertNull($row->user_id);
        $this->assertTrue($row->active);
        $this->assertTrue($this->usableBy($b, $row));
        $this->assertTrue($this->usableBy($b, $global->fresh()));
        $this->assertSame(
            array_keys(array_filter($global->fresh()->getAttributes(), 'is_null')),
            array_keys(array_filter($row->getAttributes(), 'is_null')),
        );
    }

    public function test_legitimate_global_is_usable_and_a_living_owners_product_is_not(): void
    {
        $a = $this->actor('viticulturist');
        $b = $this->actor('viticulturist');
        $private = $this->product($a, 'Privado de A', 'ES-11111111');
        $global = $this->product(null, 'Catalogo', 'ES-22222222');

        $this->assertTrue($this->usableBy($b, $global));
        $this->assertFalse($this->usableBy($b, $private));

        $this->actingAs($b, 'sanctum');
        $this->postJson(self::RETURNS, $this->returnPayload($global->id))
            ->assertStatus(201)->assertJsonPath('data.phytosanitary_product.name', 'Catalogo');
        $this->postJson(self::RETURNS, $this->returnPayload($private->id))->assertStatus(422);
        $this->postJson(self::NOTEBOOK, $this->notebook($b, 'phytosanitary', ['product_id' => $private->id]))
            ->assertStatus(422)->assertJsonValidationErrors('product_id');
    }

    public function test_after_a_raw_delete_another_user_can_associate_and_read_the_former_private_product(): void
    {
        $a = $this->actor('viticulturist');
        $b = $this->actor('viticulturist');
        $private = $this->product($a, 'Privado de A', 'ES-11111111');
        $this->deleteThrough('sql', $a);
        $this->actingAs($b, 'sanctum');

        $this->postJson(self::RETURNS, $this->returnPayload($private->id))
            ->assertStatus(201)->assertJsonPath('data.phytosanitary_product.name', 'Privado de A');
        $this->postJson(self::NOTEBOOK, $this->notebook($b, 'phytosanitary', ['product_id' => $private->id]))
            ->assertStatus(201);
        $treatment = PhytosanitaryTreatment::where('product_id', $private->id)->firstOrFail();
        $this->putJson(self::NOTEBOOK.'/'.$treatment->activity_id, $this->notebook($b, 'phytosanitary', ['product_id' => $private->id]))
            ->assertOk();
        $this->getJson(self::NOTEBOOK.'/'.$treatment->activity_id)->assertOk()->assertSee('Privado de A');

        $this->getJson('/api/v1/viticulturist/phytosanitary-products')->assertOk()->assertDontSee('Privado de A');

        $this->actingAs($b);
        Livewire::test(ContainerReturnCreate::class)
            ->set('phytosanitary_product_id', (string) $private->id)
            ->assertSet('product_name', 'Privado de A')
            ->assertSet('registration_number', 'ES-11111111');
    }

    public function test_own_records_cascade_on_a_raw_delete_but_the_product_survives(): void
    {
        $a = $this->actor('viticulturist');
        $private = $this->product($a, 'Privado de A', 'ES-11111111');
        $this->actingAs($a, 'sanctum');
        $this->postJson(self::RETURNS, $this->returnPayload($private->id))->assertStatus(201);
        $this->postJson(self::NOTEBOOK, $this->notebook($a, 'phytosanitary', ['product_id' => $private->id]))->assertStatus(201);
        $this->postJson(self::NOTEBOOK, $this->notebook($a, 'post_harvest', ['product_id' => $private->id, 'application_type' => 'other']))->assertStatus(201);
        $this->stock($a, $private);

        $this->deleteThrough('sql', $a);

        $this->assertSame(0, AgriculturalActivity::count());
        $this->assertSame(0, PhytosanitaryTreatment::count());
        $this->assertSame(0, PostHarvestTreatment::count());
        $this->assertSame(0, PhytosanitaryContainerReturn::count());
        $this->assertSame(0, ProductStock::count());
        $this->assertDatabaseHas('phytosanitary_products', ['id' => $private->id, 'user_id' => null]);
    }

    public function test_third_party_references_survive_a_raw_delete_and_a_hidden_name_becomes_visible(): void
    {
        $a = $this->actor('viticulturist');
        $b = $this->actor('viticulturist');
        $private = $this->product($a, 'Privado de A', 'ES-11111111');
        $record = PhytosanitaryContainerReturn::create([
            ...$this->returnPayload($private->id),
            'viticulturist_id' => $b->id,
            'campaign_id' => Campaign::where('viticulturist_id', $b->id)->value('id'),
        ]);
        $stock = $this->stock($b, $private);
        $this->actingAs($b, 'sanctum')->getJson(self::RETURNS)
            ->assertOk()->assertJsonPath('data.0.phytosanitary_product', null);

        $this->deleteThrough('sql', $a);

        $this->assertSame($private->id, $record->fresh()->phytosanitary_product_id);
        $this->assertSame($private->id, $stock->fresh()->product_id);
        $this->actingAs($b, 'sanctum')->getJson(self::RETURNS)
            ->assertOk()->assertJsonPath('data.0.phytosanitary_product.name', 'Privado de A');
    }

    public function test_api_post_harvest_rejects_a_living_owners_product(): void
    {
        $a = $this->actor('viticulturist');
        $b = $this->actor('viticulturist');
        $private = $this->product($a, 'Privado de A', 'ES-11111111');

        $this->actingAs($b, 'sanctum')
            ->postJson(self::NOTEBOOK, $this->notebook($b, 'post_harvest', ['product_id' => $private->id, 'application_type' => 'other']))
            ->assertStatus(422)->assertJsonValidationErrors('product_id');

        $this->assertSame(0, PostHarvestTreatment::count());
    }

    private function actor(string $role): User
    {
        $user = $role === 'producer' ? $this->makeProducer() : $this->makeViticulturist();
        $user->forceFill(['can_login' => true])->save();
        Campaign::factory()->forViticulturist($user)->create(['active' => true]);

        return $user;
    }

    private function product(?User $owner, string $name, string $registration): PhytosanitaryProduct
    {
        return PhytosanitaryProduct::create([
            'user_id' => $owner?->id, 'name' => $name, 'registration_number' => $registration,
            'withdrawal_period_days' => 1, 'active' => true,
        ])->refresh();
    }

    private function usableBy(User $user, PhytosanitaryProduct $product): bool
    {
        $scope = PhytosanitaryProduct::availableTo($user->id)->whereKey($product->id)->exists();
        $rule = Validator::make(['id' => $product->id], ['id' => [PhytosanitaryProduct::availableExistsRule($user->id)]])->passes();
        $this->assertSame($scope, $rule);
        $this->assertSame($scope, $product->isAvailableTo($user->id));

        return $scope;
    }

    private function stock(User $owner, PhytosanitaryProduct $product): ProductStock
    {
        return ProductStock::create(['product_id' => $product->id, 'user_id' => $owner->id, 'quantity' => 5, 'unit' => 'L', 'active' => true]);
    }

    private function returnPayload(int $productId): array
    {
        return [
            'phytosanitary_product_id' => $productId, 'date' => '2026-05-01', 'product_name' => 'Texto libre',
            'container_type' => 'plastic', 'containers_quantity' => 2, 'collection_point' => 'Punto 1',
        ];
    }

    private function notebook(User $actor, string $type, array $detail): array
    {
        $plot = Plot::where('viticulturist_id', $actor->id)->first() ?? Plot::factory()->forViticulturist($actor)->create();

        return ['activity_type' => $type, 'plot_id' => $plot->id, 'activity_date' => '2026-05-01', ...$detail];
    }

    private function deleteThrough(string $path, User $user): void
    {
        match ($path) {
            'api' => $this->actingAs($user, 'sanctum')->deleteJson('/api/v1/account', ['password' => 'password'])->assertStatus(409),
            'admin' => $this->deleteAsAdmin($user),
            'unverified' => $this->deleteAsUnverified($user),
            'ghost' => $this->deleteAsGhost($user),
            'sql' => DB::table('users')->where('id', $user->id)->delete(),
        };
    }

    private function deleteAsAdmin(User $user): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]));
        Livewire::test(AdminUsers::class)->call('confirmDeleteUser', $user->id)->call('deleteUser');
    }

    private function deleteAsUnverified(User $user): void
    {
        DB::table('users')->where('id', $user->id)->update(['email_verified_at' => null, 'created_at' => now()->subDays(3)]);
        $this->artisan('users:delete-unverified', ['--hours' => 24])
            ->expectsConfirmation('Do you want to proceed with deletion?', 'yes')
            ->assertSuccessful();
    }

    private function deleteAsGhost(User $user): void
    {
        Campaign::where('viticulturist_id', $user->id)->delete();
        DB::table('users')->where('id', $user->id)->update([
            'can_login' => false, 'invitation_token' => null, 'invitation_sent_at' => null, 'created_at' => now()->subDays(120),
        ]);
        $this->artisan('viticulturists:purge-abandoned-ghosts')->assertSuccessful();
    }
}
