<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Organizations\Index;
use App\Models\Organization;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OrganizationsManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);
    }

    public function test_row_actions_have_accessible_names_that_include_the_organization(): void
    {
        $org = $this->makeOrg();

        Livewire::actingAs($this->admin)
            ->test(Index::class)
            ->assertSeeHtml('aria-label="Editar organización '.$org->name.'"')
            ->assertSeeHtml('aria-label="Eliminar organización '.$org->name.'"')
            ->assertSeeHtml('openEdit('.$org->id.')')
            ->assertSeeHtml('delete('.$org->id.')');
    }

    public function test_audit_log_keeps_real_changes_when_the_name_changes(): void
    {
        $org = $this->makeOrg();

        Livewire::actingAs($this->admin)
            ->test(Index::class)
            ->call('openEdit', $org->id)
            ->set('name', 'Bodega Renombrada')
            ->set('city', 'Jerez')
            ->call('save')
            ->assertHasNoErrors();

        $org->refresh();
        $this->assertSame('Bodega Renombrada', $org->name);
        $this->assertSame('bodega-renombrada-'.$org->id, $org->slug);

        $event = SecurityEvent::where('event', 'organization_updated')->first();
        $this->assertNotNull($event);
        $changes = $event->context['changes'];
        $this->assertSame('Bodega Renombrada', $changes['name']);
        $this->assertSame('Jerez', $changes['city']);
        $this->assertSame($org->slug, $changes['slug']);
    }

    public function test_an_organization_cannot_be_its_own_parent(): void
    {
        $org = $this->makeOrg();

        Livewire::actingAs($this->admin)
            ->test(Index::class)
            ->call('openEdit', $org->id)
            ->set('parent_id', $org->id)
            ->call('save')
            ->assertHasErrors('parent_id');

        $this->assertNull($org->fresh()->parent_id);
    }

    public function test_parent_must_be_a_denomination_of_origin(): void
    {
        $org = $this->makeOrg();
        $otherWinery = $this->makeOrg(['name' => 'Otra Bodega', 'slug' => 'otra-bodega']);

        Livewire::actingAs($this->admin)
            ->test(Index::class)
            ->call('openEdit', $org->id)
            ->set('parent_id', $otherWinery->id)
            ->call('save')
            ->assertHasErrors('parent_id');

        $this->assertNull($org->fresh()->parent_id);
    }

    public function test_parent_denomination_is_accepted(): void
    {
        $org = $this->makeOrg();
        $do = $this->makeOrg([
            'name' => 'DO Jerez',
            'slug' => 'do-jerez',
            'type' => Organization::TYPE_DENOMINATION,
        ]);

        Livewire::actingAs($this->admin)
            ->test(Index::class)
            ->call('openEdit', $org->id)
            ->set('parent_id', $do->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($do->id, $org->fresh()->parent_id);
    }

    public function test_nonexistent_province_is_rejected(): void
    {
        Livewire::actingAs($this->admin)
            ->test(Index::class)
            ->call('openCreate')
            ->set('name', 'Bodega Nueva')
            ->set('province_id', 999999)
            ->call('save')
            ->assertHasErrors('province_id');

        $this->assertSame(0, Organization::where('name', 'Bodega Nueva')->count());
    }

    private function makeOrg(array $attributes = []): Organization
    {
        return Organization::create(array_merge([
            'name' => 'Bodega Original',
            'type' => Organization::TYPE_WINERY,
            'slug' => 'bodega-original',
            'active' => true,
        ], $attributes));
    }
}
