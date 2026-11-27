<?php

namespace Tests\Feature\Api\Viticulturist;

use App\Http\Resources\Api\EnergyUsageResource;
use App\Models\Campaign;
use App\Models\EnergyUsage;
use App\Models\Machinery;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ProducerTestCase;

class EnergyUsageMachineryOwnershipApiTest extends ProducerTestCase
{
    private const URL = '/api/v1/viticulturist/energy-usages';

    private const SECRET = 'Maquinaria reservada';

    public static function roles(): array
    {
        return ['viticultor' => ['viticulturist'], 'productor' => ['producer']];
    }

    #[DataProvider('roles')]
    public function test_own_inactive_null_and_omitted_machinery_are_accepted(string $role): void
    {
        $actor = $this->actor($role);
        $own = $this->machinery($actor);
        $inactive = $this->machinery($actor, active: false);
        $this->actingAs($actor, 'sanctum');

        $this->postJson(self::URL, $this->payload(['machinery_id' => $own->id]))
            ->assertStatus(201)
            ->assertJsonPath('data.machinery_id', $own->id)
            ->assertJsonMissingPath('data.machinery_name');
        $this->postJson(self::URL, $this->payload(['machinery_id' => $inactive->id]))->assertStatus(201);
        $this->postJson(self::URL, $this->payload(['machinery_id' => null]))->assertStatus(201);
        $this->postJson(self::URL, $this->payload())->assertStatus(201);

        $this->assertSame(
            [$own->id, $inactive->id, null, null],
            EnergyUsage::orderBy('id')->pluck('machinery_id')->all(),
        );
    }

    #[DataProvider('roles')]
    public function test_foreign_machinery_is_rejected_like_missing_and_writes_nothing(string $role): void
    {
        $foreign = $this->machinery($this->actor('viticulturist'), self::SECRET);
        $this->actingAs($this->actor($role), 'sanctum');

        $missing = $this->postJson(self::URL, $this->payload(['machinery_id' => 999999]))->assertStatus(422);
        $rejected = $this->postJson(self::URL, $this->payload(['machinery_id' => $foreign->id]));

        $rejected->assertStatus(422)->assertJsonValidationErrors('machinery_id');
        $this->assertSame($missing->json(), $rejected->json());
        $this->assertSame(0, EnergyUsage::count());
    }

    #[DataProvider('roles')]
    public function test_historical_foreign_reference_hides_the_name_and_changes_nothing(string $role): void
    {
        $actor = $this->actor($role);
        $own = $this->machinery($actor, 'Tractor propio');
        $foreign = $this->machinery($this->actor('viticulturist'), self::SECRET);
        $historical = $this->usage($actor, $foreign);
        $legitimate = $this->usage($actor, $own);
        $without = $this->usage($actor, null);
        $before = DB::table('energy_usages')->orderBy('id')->get()->toArray();
        $foreignBefore = DB::table('machinery')->find($foreign->id);

        $response = $this->actingAs($actor, 'sanctum')->getJson(self::URL)
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertDontSee(self::SECRET);
        $rows = collect($response->json('data'))->keyBy('id');

        $this->assertArrayHasKey('machinery_name', $rows[$historical->id]);
        $this->assertNull($rows[$historical->id]['machinery_name']);
        $this->assertSame($foreign->id, $rows[$historical->id]['machinery_id']);
        $this->assertSame('Tractor propio', $rows[$legitimate->id]['machinery_name']);
        $this->assertNull($rows[$without->id]['machinery_name']);
        $this->assertSame(array_keys($rows[$legitimate->id]), array_keys($rows[$historical->id]));
        $this->assertEquals($before, DB::table('energy_usages')->orderBy('id')->get()->toArray());
        $this->assertEquals($foreignBefore, DB::table('machinery')->find($foreign->id));
    }

    public function test_the_name_depends_on_the_record_owner_not_on_the_requester(): void
    {
        $owner = $this->actor('viticulturist');
        $other = $this->actor('viticulturist');
        $legitimate = $this->usage($owner, $this->machinery($owner, 'Del propietario'));
        $crossed = $this->usage($owner, $this->machinery($other, self::SECRET));
        $request = Request::create(self::URL);
        $request->setUserResolver(fn () => $other);

        $this->assertSame('Del propietario', (new EnergyUsageResource($legitimate->load('machinery')))->resolve($request)['machinery_name']);
        $this->assertNull((new EnergyUsageResource($crossed->load('machinery')))->resolve($request)['machinery_name']);
    }

    public function test_guest_and_winery_cannot_write(): void
    {
        $foreign = $this->machinery($this->actor('viticulturist'));
        $payload = $this->payload(['machinery_id' => $foreign->id]);

        $this->postJson(self::URL, $payload)->assertStatus(401);
        $winery = $this->makeWinery();
        $winery->forceFill(['can_login' => true])->save();
        $this->actingAs($winery, 'sanctum')->postJson(self::URL, $payload)->assertStatus(403);

        $this->assertSame(0, EnergyUsage::count());
    }

    private function actor(string $role): User
    {
        $user = $role === 'producer' ? $this->makeProducer() : $this->makeViticulturist();
        $user->forceFill(['can_login' => true])->save();
        Campaign::factory()->forViticulturist($user)->create(['active' => true]);

        return $user;
    }

    private function machinery(User $owner, string $name = 'Tractor', bool $active = true): Machinery
    {
        return Machinery::create(['name' => $name, 'type' => 'tractor', 'viticulturist_id' => $owner->id, 'active' => $active]);
    }

    private function usage(User $owner, ?Machinery $machinery): EnergyUsage
    {
        return EnergyUsage::create([
            ...$this->payload(['machinery_id' => $machinery?->id]),
            'viticulturist_id' => $owner->id,
            'campaign_id' => Campaign::where('viticulturist_id', $owner->id)->value('id'),
            'active' => true,
        ]);
    }

    private function payload(array $extra = []): array
    {
        return ['date' => '2026-05-01', 'energy_type' => 'diesel', 'unit' => 'liters', 'quantity' => 10, ...$extra];
    }
}
