<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Announcements\Index;
use App\Models\AdminAnnouncement;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class AnnouncementsManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->admin();
    }

    public function test_only_admins_reach_the_announcements_page(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'winery', 'email_verified_at' => now(), 'can_login' => true]))
            ->get(route('admin.announcements.index'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.announcements.index'))->assertOk();
    }

    public function test_an_announcement_is_created_with_audit(): void
    {
        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('openCreate')
            ->set('title', 'Mantenimiento')
            ->set('message', 'Habrá una parada breve esta noche.')
            ->set('type', 'warning')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('showModal', false);

        $announcement = AdminAnnouncement::first();
        $this->assertSame('warning', $announcement->type);
        $this->assertTrue($announcement->is_active);
        $this->assertSame($this->admin->id, $announcement->admin_id);
        $this->assertSame(1, SecurityEvent::where('event', 'announcement_created')->count());
    }

    public function test_validation_rejects_bad_type_empty_text_and_past_expiry(): void
    {
        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('openCreate')
            ->set('title', '')
            ->set('message', '')
            ->set('type', 'hack')
            ->set('expires_at', now()->subDay()->toDateString())
            ->call('save')
            ->assertHasErrors(['title', 'message', 'type', 'expires_at']);

        $this->assertSame(0, AdminAnnouncement::count());
    }

    public function test_message_length_is_limited(): void
    {
        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('openCreate')
            ->set('title', 'Largo')
            ->set('message', str_repeat('a', 1001))
            ->call('save')
            ->assertHasErrors(['message']);
    }

    public function test_an_expired_announcement_can_still_be_edited_without_touching_its_date(): void
    {
        $announcement = AdminAnnouncement::create([
            'admin_id' => $this->admin->id, 'title' => 'Viejo', 'message' => 'Texto antiguo', 'type' => 'info',
            'is_active' => false, 'expires_at' => now()->subWeek(),
        ]);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('openEdit', $announcement->id)
            ->set('title', 'Viejo corregido')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Viejo corregido', $announcement->fresh()->title);
    }

    public function test_changing_to_a_past_expiry_is_still_rejected_when_editing(): void
    {
        $announcement = AdminAnnouncement::create([
            'admin_id' => $this->admin->id, 'title' => 'Vigente', 'message' => 'Texto', 'type' => 'info',
            'is_active' => true, 'expires_at' => now()->addWeek(),
        ]);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('openEdit', $announcement->id)
            ->set('expires_at', now()->subDay()->toDateString())
            ->call('save')
            ->assertHasErrors('expires_at');
    }

    public function test_toggle_and_delete_work_for_a_full_admin(): void
    {
        $announcement = AdminAnnouncement::create(['admin_id' => $this->admin->id, 'title' => 'A', 'message' => 'Texto', 'type' => 'info', 'is_active' => true]);

        $component = Livewire::actingAs($this->admin)->test(Index::class)->call('toggleActive', $announcement->id);
        $this->assertFalse($announcement->fresh()->is_active);

        $component->call('delete', $announcement->id);
        $this->assertNull(AdminAnnouncement::find($announcement->id));
    }

    public function test_readonly_admin_cannot_write_announcements(): void
    {
        $announcement = AdminAnnouncement::create(['admin_id' => $this->admin->id, 'title' => 'A', 'message' => 'Texto', 'type' => 'info', 'is_active' => true]);
        $readonly = $this->admin();
        $readonly->forceFill(['is_readonly_admin' => true])->save();

        Livewire::actingAs($readonly)->test(Index::class)
            ->call('openCreate')->set('title', 'Nuevo')->set('message', 'Mensaje')->call('save')
            ->call('toggleActive', $announcement->id)
            ->call('delete', $announcement->id);

        $this->assertSame(1, AdminAnnouncement::count());
        $this->assertTrue($announcement->fresh()->is_active);
    }

    public function test_only_active_non_expired_announcements_are_visible(): void
    {
        $make = fn (array $a) => AdminAnnouncement::create(array_merge(['admin_id' => $this->admin->id, 'message' => 'm', 'type' => 'info', 'is_active' => true], $a));
        $make(['title' => 'Visible']);
        $make(['title' => 'Futuro', 'expires_at' => now()->addDay()]);
        $make(['title' => 'Inactivo', 'is_active' => false]);
        $make(['title' => 'Caducado', 'expires_at' => now()->subDay()]);

        $this->assertEqualsCanonicalizing(['Visible', 'Futuro'], AdminAnnouncement::visible()->pluck('title')->all());
    }

    public function test_the_banner_escapes_html_for_every_user(): void
    {
        AdminAnnouncement::create(['admin_id' => $this->admin->id, 'title' => 'Aviso', 'message' => '<script>alert(1)</script>', 'type' => 'info', 'is_active' => true]);

        $response = $this->actingAs($this->admin)->get(route('admin.announcements.index'))->assertOk();

        $response->assertDontSee('<script>alert(1)</script>', false);
        $response->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_api_lists_filters_and_paginates_announcements(): void
    {
        AdminAnnouncement::create(['admin_id' => $this->admin->id, 'title' => 'On', 'message' => 'm', 'type' => 'info', 'is_active' => true]);
        AdminAnnouncement::create(['admin_id' => $this->admin->id, 'title' => 'Off', 'message' => 'm', 'type' => 'info', 'is_active' => false]);
        Sanctum::actingAs($this->admin, ['*']);

        $this->getJson('/api/v1/admin/announcements')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/admin/announcements?active=1')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/announcements?active=0')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_api_create_update_and_delete_with_audit_and_validation(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $this->postJson('/api/v1/admin/announcements', ['title' => 'X', 'message' => 'm', 'type' => 'nope'])->assertStatus(422);
        $this->postJson('/api/v1/admin/announcements', ['title' => 'X', 'message' => 'm', 'type' => 'info', 'expires_at' => now()->subDay()->toDateString()])->assertStatus(422);

        $id = $this->postJson('/api/v1/admin/announcements', ['title' => 'API', 'message' => 'mensaje', 'type' => 'success'])->assertCreated()->json('data.id');

        $this->putJson("/api/v1/admin/announcements/{$id}", ['is_active' => false])->assertOk();
        $this->assertFalse(AdminAnnouncement::find($id)->is_active);
        $this->assertSame('API', AdminAnnouncement::find($id)->title);

        $this->deleteJson("/api/v1/admin/announcements/{$id}")->assertNoContent();
        $this->assertNull(AdminAnnouncement::find($id));
        $this->assertSame(1, SecurityEvent::where('event', 'admin_announcement_created')->count());
        $this->assertSame(1, SecurityEvent::where('event', 'admin_announcement_deleted')->count());
        $this->putJson('/api/v1/admin/announcements/999999', ['title' => 'x'])->assertNotFound();
    }

    public function test_api_denies_readonly_admins_and_other_roles(): void
    {
        $announcement = AdminAnnouncement::create(['admin_id' => $this->admin->id, 'title' => 'A', 'message' => 'm', 'type' => 'info', 'is_active' => true]);

        $readonly = $this->admin();
        $readonly->forceFill(['is_readonly_admin' => true])->save();
        Sanctum::actingAs($readonly, ['*']);
        $this->postJson('/api/v1/admin/announcements', ['title' => 'X', 'message' => 'm', 'type' => 'info'])->assertForbidden();
        $this->putJson("/api/v1/admin/announcements/{$announcement->id}", ['title' => 'Y'])->assertForbidden();
        $this->deleteJson("/api/v1/admin/announcements/{$announcement->id}")->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => 'winery', 'email_verified_at' => now(), 'can_login' => true]), ['*']);
        $this->getJson('/api/v1/admin/announcements')->assertForbidden();
        $this->assertSame('A', $announcement->fresh()->title);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true, 'is_readonly_admin' => false]);
    }
}
