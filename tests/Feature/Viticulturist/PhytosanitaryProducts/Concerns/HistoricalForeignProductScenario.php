<?php

namespace Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns;

use App\Models\AgriculturalActivity;
use App\Models\Campaign;
use App\Models\PhytosanitaryProduct;
use App\Models\PhytosanitaryTreatment;
use App\Models\Plot;
use App\Models\PlotPlanting;
use App\Models\User;

trait HistoricalForeignProductScenario
{
    protected const FOREIGN_NAME = 'SECRETO-AJENO-XYZ';

    protected const FOREIGN_NUMBER = 'ES-77777777';

    protected const HIDDEN_LABEL = 'Producto no disponible';

    protected User $stranger;

    protected User $owner;

    protected Campaign $campaign;

    protected Plot $plot;

    public static function roles(): array
    {
        return ['viticulturist' => ['viticulturist'], 'producer' => ['producer']];
    }

    protected function scenario(string $role = 'viticulturist'): void
    {
        $this->stranger = $this->user('viticulturist');
        $this->owner = $this->user($role);
        $this->actingAs($this->owner);
        $this->campaign = Campaign::getOrCreateActiveForYear($this->owner->id);
        $this->plot = Plot::factory()->forViticulturist($this->owner)->create(['active' => true]);
        PlotPlanting::create(['plot_id' => $this->plot->id, 'area_planted' => 1.0, 'status' => 'active']);
    }

    protected function user(string $role): User
    {
        $user = User::factory()->create(['role' => $role, 'email_verified_at' => now(), 'is_beta_user' => true]);
        $user->forceFill(['can_login' => true])->save();

        return $user;
    }

    protected function product(string $case, array $attributes = []): PhytosanitaryProduct
    {
        [$userId, $name, $number] = match ($case) {
            'own' => [$this->owner->id, 'Producto propio', 'ES-11111111'],
            'global' => [null, 'Producto de catalogo', 'ES-22222222'],
            'foreign' => [$this->stranger->id, self::FOREIGN_NAME, self::FOREIGN_NUMBER],
        };

        return PhytosanitaryProduct::create($attributes + [
            'user_id' => $userId, 'name' => $name, 'registration_number' => $number,
            'withdrawal_period_days' => 37, 'active' => true,
        ]);
    }

    protected function activity(string $type, int $daysAgo = 35): AgriculturalActivity
    {
        return AgriculturalActivity::create([
            'activity_type' => $type, 'viticulturist_id' => $this->owner->id,
            'activity_date' => now()->subDays($daysAgo)->toDateString(), 'plot_id' => $this->plot->id,
            'campaign_id' => $this->campaign->id, 'phenological_stage' => 'brotacion',
        ]);
    }

    protected function treatment(PhytosanitaryProduct $product, int $daysAgo = 35): AgriculturalActivity
    {
        $activity = $this->activity('phytosanitary', $daysAgo);
        PhytosanitaryTreatment::create([
            'activity_id' => $activity->id, 'product_id' => $product->id, 'area_treated' => 1,
        ]);

        return $activity;
    }
}
