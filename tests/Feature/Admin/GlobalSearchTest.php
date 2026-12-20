<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\GlobalSearch;
use App\Models\Plot;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class GlobalSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);
    }

    public function test_finds_users_by_name_and_email(): void
    {
        User::factory()->create(['name' => 'Zacarias Buscable', 'role' => 'winery']);

        Livewire::actingAs($this->admin)
            ->test(GlobalSearch::class)
            ->set('query', 'zacarias')
            ->assertSet('results.0.type', 'usuario')
            ->assertSet('results.0.title', 'Zacarias Buscable');
    }

    public function test_finds_support_tickets_by_title_and_description(): void
    {
        $owner = User::factory()->create(['role' => 'viticulturist']);
        SupportTicket::create([
            'user_id' => $owner->id,
            'title' => 'Fallo exportando vendimia',
            'description' => 'No descarga el pdf',
            'type' => 'bug',
        ]);

        $component = Livewire::actingAs($this->admin)
            ->test(GlobalSearch::class)
            ->set('query', 'exportando');

        $this->assertContains('ticket', array_column($component->get('results'), 'type'));
        $this->assertSame('Fallo exportando vendimia', collect($component->get('results'))->firstWhere('type', 'ticket')['title']);
    }

    public function test_finds_plots_by_name_without_failing(): void
    {
        $owner = User::factory()->create(['role' => 'viticulturist']);
        Plot::factory()->create(['viticulturist_id' => $owner->id, 'name' => 'Pago del Moscatel']);

        $component = Livewire::actingAs($this->admin)
            ->test(GlobalSearch::class)
            ->set('query', 'moscatel');

        $this->assertContains('parcela', array_column($component->get('results'), 'type'));
    }

    public function test_finds_plots_by_municipality_name(): void
    {
        $owner = User::factory()->create(['role' => 'viticulturist']);
        $plot = Plot::factory()->create(['viticulturist_id' => $owner->id, 'name' => 'Sin coincidencia']);
        $plot->municipality->update(['name' => 'Villalumbre']);

        $results = Livewire::actingAs($this->admin)
            ->test(GlobalSearch::class)
            ->set('query', 'villalum')
            ->get('results');

        $plotResult = collect($results)->firstWhere('type', 'parcela');
        $this->assertNotNull($plotResult);
        $this->assertStringContainsString('Villalumbre', $plotResult['subtitle']);
    }
}
