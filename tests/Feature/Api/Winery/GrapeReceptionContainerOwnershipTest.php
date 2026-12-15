<?php

namespace Tests\Feature\Api\Winery;

use App\Models\Container;
use App\Models\Harvest;
use App\Models\HarvestStock;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\WineryTestCase;
use Tests\Traits\CreatesDeliveryScenario;

class GrapeReceptionContainerOwnershipTest extends WineryTestCase
{
    use CreatesDeliveryScenario;

    private Container $own;

    private Container $foreign;

    private Harvest $reception;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpScenario();
        $this->actingAs($this->winery);
        $this->own = $this->makeContainer();
        $this->foreign = $this->makeContainer([
            'user_id' => User::factory()->create(['role' => User::ROLE_WINERY])->id,
            'used_capacity' => 0,
        ]);
        $this->reception = $this->makeWineryReception(['container_id' => $this->own->id]);
        Sanctum::actingAs($this->winery, ['*']);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function payloads(): array
    {
        return ['container only' => [[]], 'container and weight' => [['total_weight' => 1500]]];
    }

    #[DataProvider('payloads')]
    public function test_another_winery_container_is_not_found_and_nothing_is_written(array $extra): void
    {
        $rows = HarvestStock::count();

        $this->updateReception($extra + ['container_id' => $this->foreign->id])->assertNotFound();

        $this->assertUntouched($rows);
    }

    public function test_an_unknown_container_is_not_found(): void
    {
        $rows = HarvestStock::count();

        $this->updateReception(['container_id' => 999999])->assertNotFound();

        $this->assertUntouched($rows);
    }

    public function test_a_manipulated_identifier_is_invalid(): void
    {
        $this->updateReception(['container_id' => $this->foreign->id.' OR 1=1'])->assertStatus(422);

        $this->assertSame($this->own->id, $this->reception->fresh()->container_id);
    }

    public function test_the_reception_moves_between_own_containers(): void
    {
        $target = $this->makeContainer();

        $this->updateReception(['container_id' => $target->id])->assertOk();

        $this->assertEquals(1000, $target->fresh()->used_capacity);
        $this->assertEquals(0, $this->own->fresh()->used_capacity);
    }

    public function test_the_container_can_be_removed(): void
    {
        $this->updateReception(['container_id' => null])->assertOk();

        $this->assertNull($this->reception->fresh()->container_id);
        $this->assertEquals(0, $this->own->fresh()->used_capacity);
    }

    public function test_another_winery_reception_is_not_found(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_WINERY]), ['*']);
        $rows = HarvestStock::count();

        $this->updateReception(['container_id' => $this->foreign->id])->assertNotFound();

        $this->assertUntouched($rows);
    }

    public function test_a_viticulturist_is_not_allowed(): void
    {
        Sanctum::actingAs($this->viticulturist, ['*']);

        $this->updateReception(['notes' => 'x'])->assertForbidden();
    }

    public function test_a_reception_already_in_a_foreign_container_does_not_write_into_it(): void
    {
        $this->reception->forceFill(['container_id' => $this->foreign->id])->saveQuietly();
        $rows = HarvestStock::count();

        $this->updateReception(['total_weight' => 1500])->assertNotFound();
        $this->updateReception(['notes' => 'still editable'])->assertOk();

        $this->assertEquals(0, $this->foreign->fresh()->used_capacity);
        $this->assertSame($rows, HarvestStock::count());
    }

    private function updateReception(array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->putJson("/api/v1/winery/grape-receptions/{$this->reception->id}", $payload);
    }

    private function assertUntouched(int $ledgerRows): void
    {
        $this->assertSame($this->own->id, $this->reception->fresh()->container_id);
        $this->assertEquals(1000, $this->own->fresh()->used_capacity);
        $this->assertEquals(0, $this->foreign->fresh()->used_capacity);
        $this->assertSame($ledgerRows, HarvestStock::count());
    }
}
