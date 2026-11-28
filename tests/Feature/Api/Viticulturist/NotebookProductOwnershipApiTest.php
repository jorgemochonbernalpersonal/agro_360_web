<?php

namespace Tests\Feature\Api\Viticulturist;

use App\Models\AgriculturalActivity;
use App\Models\Campaign;
use App\Models\PhytosanitaryProduct;
use App\Models\PhytosanitaryTreatment;
use App\Models\Plot;
use App\Models\PostHarvestTreatment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotebookProductOwnershipApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/viticulturist/notebook';

    private const FOREIGN_NAME = 'Formula privada XYZ';

    private const MISSING_ID = 999999;

    public static function createEndpoints(): array
    {
        $cases = [];
        foreach (['viticulturist', 'producer'] as $role) {
            $cases["$role, post harvest"] = [$role, self::URL, 'post_harvest'];
            $cases["$role, typed post harvest"] = [$role, self::URL.'/post-harvest-treatments', 'post_harvest'];
            $cases["$role, phytosanitary"] = [$role, self::URL, 'phytosanitary'];
        }

        return $cases;
    }

    public static function updateCases(): array
    {
        return [
            'viticulturist, post harvest' => ['viticulturist', 'post_harvest'],
            'viticulturist, phytosanitary' => ['viticulturist', 'phytosanitary'],
            'producer, post harvest' => ['producer', 'post_harvest'],
            'producer, phytosanitary' => ['producer', 'phytosanitary'],
        ];
    }

    #[DataProvider('createEndpoints')]
    public function test_create_accepts_own_global_and_own_inactive_products(string $role, string $url, string $type): void
    {
        [$actor, $products] = $this->scenario($role);
        $plot = Plot::factory()->forViticulturist($actor)->create();

        foreach (['own', 'global', 'inactive'] as $case) {
            $this->postJson($url, $this->payload($plot, $type) + ['product_id' => $products[$case]->id])
                ->assertCreated()
                ->assertJsonPath('data.details.product_id', $products[$case]->id);
        }
    }

    #[DataProvider('createEndpoints')]
    public function test_create_rejects_a_foreign_product_like_a_missing_one(string $role, string $url, string $type): void
    {
        [$actor, $products] = $this->scenario($role);
        $plot = Plot::factory()->forViticulturist($actor)->create();
        $before = $this->counts();

        $foreign = $this->postJson($url, $this->payload($plot, $type) + ['product_id' => $products['foreign']->id]);
        $missing = $this->postJson($url, $this->payload($plot, $type) + ['product_id' => self::MISSING_ID]);

        $foreign->assertUnprocessable()->assertJsonValidationErrors('product_id');
        $this->assertSame($missing->json(), $foreign->json());
        $this->assertSame($before, $this->counts());
    }

    public function test_post_harvest_product_stays_optional(): void
    {
        [$actor] = $this->scenario('viticulturist');
        $plot = Plot::factory()->forViticulturist($actor)->create();

        foreach ([[], ['product_id' => null]] as $extra) {
            $this->postJson(self::URL, $this->payload($plot, 'post_harvest') + $extra)
                ->assertCreated()
                ->assertJsonPath('data.details.product_id', null);
        }
    }

    #[DataProvider('updateCases')]
    public function test_update_accepts_own_global_and_own_inactive_products(string $role, string $type): void
    {
        [$actor, $products] = $this->scenario($role);
        [$activity, $detail] = $this->existing($actor, $type);

        foreach (['own', 'global', 'inactive'] as $case) {
            $this->putJson(self::URL.'/'.$activity->id, $this->change($type) + ['product_id' => $products[$case]->id])
                ->assertOk()
                ->assertJsonPath('data.details.product_id', $products[$case]->id);
            $this->assertSame($products[$case]->id, $detail->fresh()->product_id);
        }
    }

    #[DataProvider('updateCases')]
    public function test_update_rejects_a_foreign_product_like_a_missing_one(string $role, string $type): void
    {
        [$actor, $products] = $this->scenario($role);
        [$activity, $detail] = $this->existing($actor, $type, $products['own']->id);
        $url = self::URL.'/'.$activity->id;
        $payload = $this->change($type) + ['notes' => 'must not persist'];

        $foreign = $this->putJson($url, ['product_id' => $products['foreign']->id] + $payload);
        $missing = $this->putJson($url, ['product_id' => self::MISSING_ID] + $payload);

        $foreign->assertUnprocessable()->assertJsonValidationErrors('product_id');
        $this->assertSame($missing->json(), $foreign->json());
        $this->assertSame($products['own']->id, $detail->fresh()->product_id);
        $this->assertNull($activity->fresh()->notes);
    }

    public function test_update_keeps_omitted_product_and_clears_it_with_null(): void
    {
        [$actor, $products] = $this->scenario('viticulturist');
        [$activity, $detail] = $this->existing($actor, 'post_harvest', $products['foreign']->id);
        $url = self::URL.'/'.$activity->id;

        $this->putJson($url, ['application_type' => 'other', 'notes' => 'x'])->assertOk();
        $this->assertSame($products['foreign']->id, $detail->fresh()->product_id);

        $this->putJson($url, ['application_type' => 'other', 'product_id' => null])->assertOk();
        $this->assertNull($detail->fresh()->product_id);
    }

    public function test_denied_requests_write_nothing(): void
    {
        [$actor, $products] = $this->scenario('viticulturist');
        $other = $this->actor('viticulturist');
        [$otherActivity, $otherDetail] = $this->existing($other, 'post_harvest');
        $plot = Plot::factory()->forViticulturist($actor)->create();
        $payload = $this->payload($plot, 'post_harvest') + ['product_id' => $products['own']->id];
        $change = ['application_type' => 'other', 'product_id' => $products['own']->id];
        $intruders = array_map(fn (string $role) => $this->actor($role), ['winery', 'supervisor', 'admin']);
        $before = $this->counts();

        $this->postJson(self::URL, ['plot_id' => $otherActivity->plot_id] + $payload)->assertNotFound();
        $this->putJson(self::URL.'/'.$otherActivity->id, $change)->assertNotFound();

        foreach ($intruders as $intruder) {
            $this->actingAs($intruder, 'sanctum');
            $this->postJson(self::URL, $payload)->assertForbidden();
            $this->putJson(self::URL.'/'.$otherActivity->id, $change)->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        $this->postJson(self::URL, $payload)->assertUnauthorized();
        $this->putJson(self::URL.'/'.$otherActivity->id, $change)->assertUnauthorized();

        $this->assertSame($before, $this->counts());
        $this->assertNull($otherDetail->fresh()->product_id);
    }

    #[DataProvider('updateCases')]
    public function test_reads_hide_historical_foreign_products(string $role, string $type): void
    {
        [$actor, $products] = $this->scenario($role);
        [$activity] = $this->existing($actor, $type, $products['foreign']->id);
        $slug = $type === 'phytosanitary' ? 'treatments' : 'post-harvest-treatments';
        $expected = $type === 'phytosanitary' ? '' : PostHarvestTreatment::APPLICATION_TYPES['other'];

        $show = $this->getJson(self::URL.'/'.$activity->id)->assertOk()->assertJsonPath('data.product', $expected);
        $list = $this->getJson(self::URL.'/'.$slug)->assertOk()->assertJsonPath('data.0.product', $expected);

        $this->assertStringNotContainsString(self::FOREIGN_NAME, $show->getContent().$list->getContent());
    }

    #[DataProvider('updateCases')]
    public function test_reads_keep_own_and_global_product_names(string $role, string $type): void
    {
        [$actor, $products] = $this->scenario($role);

        foreach (['own', 'global', 'inactive'] as $case) {
            [$activity] = $this->existing($actor, $type, $products[$case]->id);

            $this->getJson(self::URL.'/'.$activity->id)->assertOk()
                ->assertJsonPath('data.product', $products[$case]->name);
        }
    }

    /** @return array{0: User, 1: array<string, PhytosanitaryProduct>} */
    private function scenario(string $role): array
    {
        $actor = $this->actor($role);
        $make = fn (?int $userId, string $name, bool $active = true) => PhytosanitaryProduct::create(
            ['user_id' => $userId, 'name' => $name, 'registration_number' => 'ES-11111111', 'active' => $active]
        );
        $products = [
            'own' => $make($actor->id, 'Propio'),
            'global' => $make(null, 'Catalogo'),
            'inactive' => $make($actor->id, 'Inactivo', false),
            'foreign' => $make($this->actor('viticulturist')->id, self::FOREIGN_NAME),
        ];
        $this->actingAs($actor, 'sanctum');

        return [$actor, $products];
    }

    private function actor(string $role): User
    {
        $user = User::factory()->create(['role' => $role, 'email_verified_at' => now()]);
        $user->forceFill(['can_login' => true])->save();
        Campaign::factory()->forViticulturist($user)->create(['active' => true, 'year' => now()->year]);

        return $user;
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
            ? PhytosanitaryTreatment::create(['activity_id' => $activity->id, 'product_id' => $productId])
            : PostHarvestTreatment::create(['activity_id' => $activity->id, 'product_id' => $productId, 'application_type' => 'other']);

        return [$activity, $detail];
    }

    private function placeholderProduct(User $actor): PhytosanitaryProduct
    {
        return PhytosanitaryProduct::create(
            ['user_id' => $actor->id, 'name' => 'Previo', 'registration_number' => 'ES-11111111', 'active' => true]
        );
    }

    private function payload(Plot $plot, string $type): array
    {
        return ['activity_type' => $type, 'plot_id' => $plot->id, 'activity_date' => now()->toDateString()] + $this->change($type);
    }

    private function change(string $type): array
    {
        return $type === 'post_harvest' ? ['application_type' => 'other'] : [];
    }

    private function counts(): array
    {
        return [AgriculturalActivity::count(), PhytosanitaryTreatment::count(), PostHarvestTreatment::count(), Campaign::count()];
    }
}
