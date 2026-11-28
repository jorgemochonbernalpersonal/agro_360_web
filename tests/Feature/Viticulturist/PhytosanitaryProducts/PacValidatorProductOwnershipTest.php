<?php

namespace Tests\Feature\Viticulturist\PhytosanitaryProducts;

use App\Models\AgriculturalActivity;
use App\Models\Harvest;
use App\Models\PhytosanitaryProduct;
use App\Services\Validators\PacComplianceValidator;
use App\Services\Validators\WithdrawalPeriodValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

class PacValidatorProductOwnershipTest extends TestCase
{
    use HistoricalForeignProductScenario, RefreshDatabase;

    private const EXPIRY = ['registration_expiry_date' => '2020-01-31'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 5, 20)->setTime(10, 0));
    }

    public static function visibleProducts(): array
    {
        return [
            'own' => ['own', 'Producto propio', 'ES-11111111'],
            'global' => ['global', 'Producto de catalogo', 'ES-22222222'],
        ];
    }

    #[DataProvider('visibleProducts')]
    public function test_authorized_products_keep_their_identity(string $case, string $name, string $number): void
    {
        $this->scenario();
        $this->treatment($this->product($case, self::EXPIRY));
        $harvest = $this->harvest();
        auth()->logout();

        $result = (new WithdrawalPeriodValidator)->validateHarvest($harvest);

        $this->assertSame([
            "No se puede cosechar: faltan 2 día(s) para cumplir el plazo de seguridad. Último tratamiento: $name ($number) el 15/04/2026. Plazo de seguridad: 37 días.",
        ], $result['errors']);
        $this->assertSame($name, $result['last_treatment']['product_name']);
        $this->assertStringContainsString(
            'Registro del producto caducado el 31\/01\/2020',
            json_encode($this->compliance())
        );
        $minimum = (new WithdrawalPeriodValidator)->getMinimumHarvestDate($this->plot->id);
        $this->assertSame($name, $minimum['last_treatment']['product']);
    }

    public function test_foreign_product_changes_only_the_identity_in_the_results(): void
    {
        $this->scenario();
        $product = $this->product('foreign', self::EXPIRY);
        $this->treatment($product);
        $harvest = $this->harvest();
        auth()->logout();
        $validator = new WithdrawalPeriodValidator;

        $hidden = [
            'harvest' => $validator->validateHarvest($harvest),
            'minimum' => $validator->getMinimumHarvestDate($this->plot->id),
            'compliance' => $this->compliance(),
        ];

        PhytosanitaryProduct::whereKey($product->id)->update(['user_id' => $this->owner->id]);
        $visible = [
            'harvest' => $validator->validateHarvest($harvest),
            'minimum' => $validator->getMinimumHarvestDate($this->plot->id),
            'compliance' => $this->compliance(),
        ];

        $this->assertFalse($hidden['harvest']['is_valid']);
        $this->assertFalse($hidden['compliance']['is_compliant']);
        $this->assertSame(2, $hidden['compliance']['stats']['total_activities']);
        $this->assertSame(
            str_replace(
                [self::FOREIGN_NAME.' ('.self::FOREIGN_NUMBER.')', self::FOREIGN_NAME, ' el 31\/01\/2020'],
                [self::HIDDEN_LABEL, self::HIDDEN_LABEL, ''],
                json_encode($visible)
            ),
            json_encode($hidden)
        );
    }

    public function test_compliance_does_not_add_queries_for_hidden_products(): void
    {
        $this->scenario();
        $product = $this->product('foreign', self::EXPIRY);
        $this->treatment($product);
        $this->treatment($product, 34);
        $activities = $this->activities();

        DB::enableQueryLog();
        $hidden = (new PacComplianceValidator)->validateActivities($activities);
        $queries = array_filter(
            DB::getQueryLog(),
            fn (array $query) => str_contains($query['query'], 'phytosanitary_products')
        );

        $this->assertSame([], $queries);
        $this->assertCount(2, $hidden['errors']);
    }

    private function activities()
    {
        return AgriculturalActivity::forViticulturist($this->owner->id)
            ->with(['plot.sigpacCodes', 'plot.sigpacUses', 'phytosanitaryTreatment.product', 'harvest.activity.plot'])
            ->orderBy('id')
            ->get();
    }

    private function compliance(): array
    {
        return (new PacComplianceValidator)->validateActivities($this->activities());
    }

    private function harvest(): Harvest
    {
        $activity = $this->activity('harvest', 0);

        return Harvest::factory()->create(['activity_id' => $activity->id])->load('activity.plot');
    }
}
