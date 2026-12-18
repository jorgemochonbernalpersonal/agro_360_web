<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\Leads\Index as LeadsIndex;
use App\Livewire\Admin\Plots\Index as PlotsIndex;
use App\Livewire\Admin\Subscriptions\Index as SubscriptionsIndex;
use App\Livewire\Admin\Support\Index as SupportIndex;
use App\Livewire\Admin\Users\Index as UsersIndex;
use App\Models\Plot;
use App\Models\Subscription;
use App\Models\SupportTicket;
use App\Models\ToolLead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CsvExportSafetyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);
    }

    public function test_users_export_neutralizes_formulas_and_keeps_legit_values(): void
    {
        User::factory()->create(['name' => '=1+1', 'email' => 'plain@example.com', 'role' => 'winery', 'is_beta_user' => false]);
        User::factory()->create(['name' => 'María Núñez', 'email' => 'maria@example.com', 'role' => 'winery', 'is_beta_user' => false]);

        $csv = $this->csvOf(Livewire::actingAs($this->admin)->test(UsersIndex::class)->call('exportCsv'));

        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringNotContainsString(',=1+1', $csv);
        $this->assertStringContainsString('María Núñez', $csv);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
    }

    public function test_dashboard_export_neutralizes_formulas(): void
    {
        User::factory()->create(['name' => '@SUM(1)', 'role' => 'winery']);

        $csv = $this->csvOf(Livewire::actingAs($this->admin)->test(Dashboard::class)->call('exportCsv'));

        $this->assertStringContainsString("'@SUM(1)", $csv);
        $this->assertStringNotContainsString(',@SUM(1)', $csv);
    }

    public function test_plots_export_neutralizes_formulas_and_keeps_area(): void
    {
        $owner = User::factory()->create(['role' => 'viticulturist', 'name' => '+cmd']);
        Plot::factory()->create(['name' => '-2+3', 'viticulturist_id' => $owner->id, 'area' => 1.5]);

        $csv = $this->csvOf(Livewire::actingAs($this->admin)->test(PlotsIndex::class)->call('exportCsv'));

        $this->assertStringContainsString("'-2+3", $csv);
        $this->assertStringContainsString("'+cmd", $csv);
        $this->assertStringContainsString('1.50', $csv);
    }

    public function test_subscriptions_export_neutralizes_formulas_and_keeps_amount(): void
    {
        $user = User::factory()->create(['name' => "\t=1+1", 'role' => 'winery']);
        Subscription::factory()->create(['user_id' => $user->id, 'amount' => 19.99, 'paypal_subscription_id' => '=HYPERLINK("x")']);

        $csv = $this->csvOf(Livewire::actingAs($this->admin)->test(SubscriptionsIndex::class)->call('exportCsv'));

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'\t=1+1", $csv);
        $this->assertStringContainsString('19.99', $csv);
    }

    public function test_support_export_neutralizes_formulas(): void
    {
        $owner = User::factory()->create(['role' => 'viticulturist']);
        SupportTicket::create([
            'user_id' => $owner->id,
            'title' => '=2+5',
            'description' => 'd',
            'type' => 'bug',
            'status' => 'open',
        ]);

        $csv = $this->csvOf(Livewire::actingAs($this->admin)->test(SupportIndex::class)->call('exportCsv'));

        $this->assertStringContainsString("'=2+5", $csv);
        $this->assertStringNotContainsString(',=2+5', $csv);
    }

    public function test_leads_export_keeps_protection_and_numeric_scores(): void
    {
        ToolLead::create([
            'email' => 'l@example.com',
            'name' => '=cmd',
            'tool' => 'test-cuaderno-digital-2027',
            'consented_at' => now(),
            'context' => ['score' => 63],
        ]);

        $csv = $this->csvOf(Livewire::actingAs($this->admin)->test(LeadsIndex::class)->call('export'));

        $this->assertStringContainsString("'=cmd", $csv);
        $this->assertStringContainsString(';63;', $csv);
    }

    public function test_empty_and_numeric_values_are_not_altered(): void
    {
        $user = User::factory()->create(['name' => '-5', 'role' => 'winery']);

        $csv = $this->csvOf(Livewire::actingAs($this->admin)->test(UsersIndex::class)->call('exportCsv'));

        $this->assertStringContainsString("\n".$user->id.',-5,', $csv);
    }

    public function test_formulas_hidden_behind_leading_spaces_are_neutralized(): void
    {
        User::factory()->create(['name' => '  =1+1', 'role' => 'winery']);
        User::factory()->create(['name' => "\u{00A0}@SUM(1)", 'role' => 'winery']);

        $csv = $this->csvOf(Livewire::actingAs($this->admin)->test(UsersIndex::class)->call('exportCsv'));

        $this->assertStringContainsString("'  =1+1", $csv);
        $this->assertStringContainsString("'\u{00A0}@SUM(1)", $csv);
    }

    public function test_trait_table_of_inputs(): void
    {
        $sut = new class
        {
            use \App\Livewire\Concerns\WithSafeCsvExport;

            public function run(mixed $v): mixed
            {
                return $this->csvSafe($v);
            }
        };

        $this->assertSame('', $sut->run(''));
        $this->assertNull($sut->run(null));
        $this->assertSame(0, $sut->run(0));
        $this->assertSame('-5', $sut->run('-5'));
        $this->assertSame("'=a", $sut->run('=a'));
        $this->assertSame("' =a", $sut->run(' =a'));
        $this->assertSame("'\u{200B}=a", $sut->run("\u{200B}=a"));
        $this->assertSame("'\tx", $sut->run("\tx"));
        $this->assertSame('a=b', $sut->run('a=b'));
        $this->assertSame('María', $sut->run('María'));
        $this->assertSame("'-", $sut->run('-'));
    }

    private function csvOf($component): string
    {
        return base64_decode($component->effects['download']['content']);
    }
}
