<?php

namespace Tests\Feature\Api\Viticulturist;

use App\Http\Resources\Api\ContainerReturnResource;
use App\Models\Campaign;
use App\Models\PhytosanitaryContainerReturn;
use App\Models\PhytosanitaryProduct;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ProducerTestCase;

class ContainerReturnProductOwnershipApiTest extends ProducerTestCase
{
    private const URL = '/api/v1/viticulturist/container-returns';

    private const SECRET = 'Producto reservado';

    public static function roles(): array
    {
        return ['viticultor' => ['viticulturist'], 'productor' => ['producer']];
    }

    #[DataProvider('roles')]
    public function test_own_global_inactive_null_and_omitted_products_are_accepted(string $role): void
    {
        $actor = $this->actor($role);
        $own = $this->product($actor, 'Propio');
        $global = $this->product(null, 'Catálogo global');
        $inactive = $this->product($actor, 'Propio inactivo', active: false);
        $this->actingAs($actor, 'sanctum');

        foreach ([$own, $global, $inactive] as $product) {
            $this->postJson(self::URL, $this->payload(['phytosanitary_product_id' => $product->id]))
                ->assertStatus(201)
                ->assertJsonPath('data.phytosanitary_product', ['id' => $product->id, 'name' => $product->name]);
        }
        $this->postJson(self::URL, $this->payload(['phytosanitary_product_id' => null]))->assertStatus(201);
        $this->postJson(self::URL, $this->payload())->assertStatus(201);

        $this->assertSame(
            [$own->id, $global->id, $inactive->id, null, null],
            PhytosanitaryContainerReturn::orderBy('id')->pluck('phytosanitary_product_id')->all(),
        );
    }

    #[DataProvider('roles')]
    public function test_foreign_product_is_rejected_like_missing_and_writes_nothing(string $role): void
    {
        $foreign = $this->product($this->actor('viticulturist'), self::SECRET);
        $this->actingAs($this->actor($role), 'sanctum');

        $missing = $this->postJson(self::URL, $this->payload(['phytosanitary_product_id' => 999999]))->assertStatus(422);
        $rejected = $this->postJson(self::URL, $this->payload(['phytosanitary_product_id' => $foreign->id]));

        $rejected->assertStatus(422)->assertJsonValidationErrors('phytosanitary_product_id');
        $this->assertSame($missing->json(), $rejected->json());
        $this->assertSame(0, PhytosanitaryContainerReturn::count());
    }

    #[DataProvider('roles')]
    public function test_historical_foreign_reference_hides_the_product_and_changes_nothing(string $role): void
    {
        $actor = $this->actor($role);
        $foreign = $this->product($this->actor('viticulturist'), self::SECRET);
        $global = $this->product(null, 'Catálogo global');
        $historical = $this->containerReturn($actor, $foreign);
        $catalogued = $this->containerReturn($actor, $global);
        $without = $this->containerReturn($actor, null);
        $before = DB::table('phytosanitary_container_returns')->orderBy('id')->get()->toArray();
        $foreignBefore = DB::table('phytosanitary_products')->find($foreign->id);

        $response = $this->actingAs($actor, 'sanctum')->getJson(self::URL)
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertDontSee(self::SECRET)
            ->assertDontSee($foreign->registration_number);
        $rows = collect($response->json('data'))->keyBy('id');

        $this->assertArrayHasKey('phytosanitary_product', $rows[$historical->id]);
        $this->assertNull($rows[$historical->id]['phytosanitary_product']);
        $this->assertSame(['id' => $global->id, 'name' => 'Catálogo global'], $rows[$catalogued->id]['phytosanitary_product']);
        $this->assertNull($rows[$without->id]['phytosanitary_product']);
        $this->assertSame(array_keys($rows[$without->id]), array_keys($rows[$historical->id]));
        $this->assertEquals($before, DB::table('phytosanitary_container_returns')->orderBy('id')->get()->toArray());
        $this->assertEquals($foreignBefore, DB::table('phytosanitary_products')->find($foreign->id));
    }

    public function test_the_product_depends_on_the_record_owner_not_on_the_requester(): void
    {
        $owner = $this->actor('viticulturist');
        $other = $this->actor('viticulturist');
        $legitimate = $this->containerReturn($owner, $this->product($owner, 'Del propietario'));
        $crossed = $this->containerReturn($owner, $this->product($other, self::SECRET));
        $request = Request::create(self::URL);
        $request->setUserResolver(fn () => $other);
        $resolve = fn (PhytosanitaryContainerReturn $record) => (new ContainerReturnResource($record->load('phytosanitaryProduct')))->resolve($request)['phytosanitary_product'];

        $this->assertSame('Del propietario', $resolve($legitimate)['name']);
        $this->assertNull($resolve($crossed));
    }

    public function test_guest_and_winery_cannot_write(): void
    {
        $foreign = $this->product($this->actor('viticulturist'), self::SECRET);
        $payload = $this->payload(['phytosanitary_product_id' => $foreign->id]);

        $this->postJson(self::URL, $payload)->assertStatus(401);
        $winery = $this->makeWinery();
        $winery->forceFill(['can_login' => true])->save();
        $this->actingAs($winery, 'sanctum')->postJson(self::URL, $payload)->assertStatus(403);

        $this->assertSame(0, PhytosanitaryContainerReturn::count());
    }

    private function actor(string $role): User
    {
        $user = $role === 'producer' ? $this->makeProducer() : $this->makeViticulturist();
        $user->forceFill(['can_login' => true])->save();
        Campaign::factory()->forViticulturist($user)->create(['active' => true]);

        return $user;
    }

    /** Un owner nulo representa una fila del catálogo global. */
    private function product(?User $owner, string $name, bool $active = true): PhytosanitaryProduct
    {
        return PhytosanitaryProduct::create([
            'name' => $name,
            'registration_number' => 'ES-'.str_pad((string) random_int(1, 99999999), 8, '0', STR_PAD_LEFT),
            'withdrawal_period_days' => 1,
            'user_id' => $owner?->id,
            'active' => $active,
        ]);
    }

    private function containerReturn(User $owner, ?PhytosanitaryProduct $product): PhytosanitaryContainerReturn
    {
        return PhytosanitaryContainerReturn::create([
            ...$this->payload(['phytosanitary_product_id' => $product?->id]),
            'viticulturist_id' => $owner->id,
            'campaign_id' => Campaign::where('viticulturist_id', $owner->id)->value('id'),
            'active' => true,
        ]);
    }

    private function payload(array $extra = []): array
    {
        return ['date' => '2026-05-01', 'product_name' => 'Texto libre', 'container_type' => 'plastic', 'containers_quantity' => 2, 'collection_point' => 'Punto 1', ...$extra];
    }
}
