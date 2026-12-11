<?php

namespace Tests\Feature\Viticulturist\OfficialReports;

use App\Models\AgriculturalActivity;
use App\Services\Reports\ReportActivityLoader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

/**
 * The job reads a notebook of more than 1000 activities in blocks of 500 with lazy(), which pages by
 * offset: without a total order, activities sharing a date can repeat or vanish between blocks.
 */
class ReportActivityLoaderOrderTest extends TestCase
{
    use HistoricalForeignProductScenario, RefreshDatabase;

    private const TOTAL = 1300;

    private const BLOCK = 500;

    /** @var list<int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->scenario();
        $this->seedActivities();
    }

    public function test_every_activity_appears_exactly_once_across_successive_blocks_when_many_share_a_date(): void
    {
        $paged = $this->loader()->notebookQuery($this->owner->id, $this->campaign->id)->lazy(self::BLOCK)->collect()->pluck('id');

        $this->assertCount(self::TOTAL, $paged);
        $this->assertCount(self::TOTAL, $paged->unique(), 'an activity was read twice');
        $this->assertSame($this->ids, $paged->sort()->values()->all(), 'an activity was never read');
    }

    public function test_every_activity_of_a_period_appears_exactly_once_across_successive_blocks(): void
    {
        $paged = $this->loader()
            ->notebookQuery($this->owner->id, $this->campaign->id, '2026-05-10', '2026-05-11')
            ->lazy(self::BLOCK)->collect()->pluck('id');

        $expected = AgriculturalActivity::whereIn('activity_date', ['2026-05-10', '2026-05-11'])->where('campaign_id', $this->campaign->id)->orderBy('id')->pluck('id')->all();

        $this->assertCount(count($expected), $paged->unique(), 'an activity was read twice');
        $this->assertSame($expected, $paged->sort()->values()->all(), 'an activity was never read');
    }

    public function test_the_order_is_by_date_and_then_by_id(): void
    {
        $rows = $this->loader()->notebookQuery($this->owner->id, $this->campaign->id)->get();

        $expected = $rows->sortBy([['activity_date', 'asc'], ['id', 'asc']])->pluck('id')->all();

        $this->assertSame($expected, $rows->pluck('id')->all());
    }

    private function loader(): ReportActivityLoader
    {
        return app(ReportActivityLoader::class);
    }

    private function seedActivities(): void
    {
        $dates = ['2026-05-10' => 700, '2026-05-11' => 450, '2026-05-12' => 100, '2026-05-13' => 50];
        $rows = [];

        foreach ($dates as $date => $count) {
            for ($i = 0; $i < $count; $i++) {
                $rows[] = [
                    'activity_type' => 'observation', 'viticulturist_id' => $this->owner->id, 'activity_date' => $date,
                    'plot_id' => $this->plot->id, 'phenological_stage' => 'brotacion', 'campaign_id' => $this->campaign->id,
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
        }

        foreach (array_chunk($rows, 300) as $chunk) {
            DB::table('agricultural_activities')->insert($chunk);
        }

        $this->ids = AgriculturalActivity::where('campaign_id', $this->campaign->id)->orderBy('id')->pluck('id')->all();
        $this->assertCount(self::TOTAL, $this->ids);
    }
}
