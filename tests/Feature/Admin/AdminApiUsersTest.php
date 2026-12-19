<?php

namespace Tests\Feature\Admin;

use App\Models\AdminNote;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminApiUsersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->makeUser('admin');
        Sanctum::actingAs($this->admin, ['*']);
    }

    public function test_every_admin_endpoint_rejects_guests_and_other_roles(): void
    {
        $target = $this->makeUser('winery');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/admin/users')->assertUnauthorized();
        $this->getJson('/api/v1/admin/dashboard')->assertUnauthorized();

        Sanctum::actingAs($this->makeUser('supervisor'), ['*']);
        foreach (['/users', '/users/pending', "/users/{$target->id}", '/dashboard', '/settings', '/security-log', '/announcements'] as $path) {
            $this->getJson('/api/v1/admin'.$path)->assertForbidden();
        }
        $this->postJson("/api/v1/admin/users/{$target->id}/deactivate")->assertForbidden();
        $this->assertTrue($target->fresh()->can_login);
    }

    public function test_index_filters_by_role_login_verification_and_search(): void
    {
        $this->makeUser('winery', ['name' => 'Bodega Norte', 'email' => 'norte@example.com']);
        $this->makeUser('viticulturist', ['name' => 'Ana Viñas', 'email' => 'ana@example.com', 'can_login' => false]);
        $this->makeUser('viticulturist', ['name' => 'Luis Campo', 'email' => 'luis@example.com', 'email_verified_at' => null]);

        $this->getJson('/api/v1/admin/users?role=winery')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/users?role=viticulturist&can_login=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Ana Viñas');
        $this->getJson('/api/v1/admin/users?verified=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Luis Campo');
        $this->getJson('/api/v1/admin/users?search=norte')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/users?search=ana@')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_pending_lists_only_inactive_non_admin_accounts(): void
    {
        $this->makeUser('winery', ['can_login' => false, 'name' => 'Pendiente']);
        $this->makeUser('winery', ['name' => 'Activo']);
        $inactiveAdmin = $this->makeUser('admin', ['can_login' => false, 'name' => 'Admin inactivo']);

        $response = $this->getJson('/api/v1/admin/users/pending')->assertOk();

        $names = collect($response->json('data'))->pluck('name')->all();
        $this->assertSame(['Pendiente'], $names);
        $this->assertNotContains($inactiveAdmin->name, $names);
    }

    public function test_show_returns_the_user_with_notes_and_404_for_unknown_ids(): void
    {
        $target = $this->makeUser('winery');
        AdminNote::create(['user_id' => $target->id, 'admin_id' => $this->admin->id, 'note' => 'Llamar el lunes']);

        $this->getJson("/api/v1/admin/users/{$target->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $target->id)
            ->assertJsonPath('notes.0.note', 'Llamar el lunes')
            ->assertJsonPath('notes.0.admin_name', $this->admin->name);

        $this->getJson('/api/v1/admin/users/999999')->assertNotFound();
    }

    public function test_update_changes_fields_audits_the_field_names_and_revokes_verification_on_email_change(): void
    {
        $target = $this->makeUser('winery', ['email' => 'viejo@example.com']);

        $this->putJson("/api/v1/admin/users/{$target->id}", ['name' => 'Nombre Nuevo', 'email' => 'nuevo@example.com'])->assertOk();

        $fresh = $target->fresh();
        $this->assertSame('Nombre Nuevo', $fresh->name);
        $this->assertNull($fresh->email_verified_at);
        $event = SecurityEvent::where('event', 'admin_user_updated')->first();
        $this->assertEqualsCanonicalizing(['name', 'email', 'email_verified_at'], $event->context['fields']);
    }

    public function test_update_keeps_verification_when_the_email_is_unchanged_and_validates_input(): void
    {
        $target = $this->makeUser('winery', ['email' => 'igual@example.com']);
        $other = $this->makeUser('winery', ['email' => 'ocupado@example.com']);

        $this->putJson("/api/v1/admin/users/{$target->id}", ['email' => 'igual@example.com'])->assertOk();
        $this->assertNotNull($target->fresh()->email_verified_at);

        $this->putJson("/api/v1/admin/users/{$target->id}", ['email' => $other->email])->assertStatus(422);
        $this->putJson("/api/v1/admin/users/{$target->id}", ['email' => 'no-es-email'])->assertStatus(422);
        $this->putJson("/api/v1/admin/users/{$target->id}", ['role' => 'dios'])->assertStatus(422);
    }

    public function test_update_cannot_touch_another_admin(): void
    {
        $otherAdmin = $this->makeUser('admin', ['name' => 'Otro Admin']);

        $this->putJson("/api/v1/admin/users/{$otherAdmin->id}", ['name' => 'Hackeado'])->assertForbidden();
        $this->assertSame('Otro Admin', $otherAdmin->fresh()->name);
    }

    public function test_approve_activates_and_verifies_without_overwriting_an_existing_verification(): void
    {
        $verifiedAt = now()->subDays(5);
        $pending = $this->makeUser('winery', ['can_login' => false, 'email_verified_at' => null]);
        $verified = $this->makeUser('winery', ['can_login' => false, 'email_verified_at' => $verifiedAt]);

        $this->postJson("/api/v1/admin/users/{$pending->id}/approve")->assertOk();
        $this->postJson("/api/v1/admin/users/{$verified->id}/approve")->assertOk();

        $this->assertTrue($pending->fresh()->can_login);
        $this->assertNotNull($pending->fresh()->email_verified_at);
        $this->assertSame($verifiedAt->timestamp, $verified->fresh()->email_verified_at->timestamp);
        $this->assertSame(2, SecurityEvent::where('event', 'admin_user_approved')->count());
    }

    public function test_activate_and_deactivate_round_trip_with_audit(): void
    {
        $target = $this->makeUser('winery', ['can_login' => false]);

        $this->postJson("/api/v1/admin/users/{$target->id}/activate")->assertOk()->assertJsonPath('data.can_login', true);
        $this->postJson("/api/v1/admin/users/{$target->id}/deactivate")->assertOk()->assertJsonPath('data.can_login', false);

        $this->assertSame(1, SecurityEvent::where('event', 'admin_user_activated')->count());
        $this->assertSame(1, SecurityEvent::where('event', 'admin_user_deactivated')->count());
    }

    public function test_readonly_admin_cannot_use_any_write_endpoint(): void
    {
        $target = $this->makeUser('winery');
        $readonly = $this->makeUser('admin');
        $readonly->forceFill(['is_readonly_admin' => true])->save();
        Sanctum::actingAs($readonly, ['*']);

        $this->putJson("/api/v1/admin/users/{$target->id}", ['name' => 'X'])->assertForbidden();
        $this->postJson("/api/v1/admin/users/{$target->id}/approve")->assertForbidden();
        $this->postJson("/api/v1/admin/users/{$target->id}/activate")->assertForbidden();
        $this->postJson("/api/v1/admin/users/{$target->id}/deactivate")->assertForbidden();
        $this->postJson("/api/v1/admin/users/{$target->id}/notes", ['note' => 'una nota'])->assertForbidden();

        $this->assertSame(0, AdminNote::count());
        $this->assertTrue($target->fresh()->can_login);
    }

    public function test_notes_are_stored_with_their_author_and_validated(): void
    {
        $target = $this->makeUser('winery');

        $this->postJson("/api/v1/admin/users/{$target->id}/notes", ['note' => 'Solicitó factura'])
            ->assertCreated()
            ->assertJsonPath('data.note', 'Solicitó factura');

        $this->assertSame($this->admin->id, AdminNote::first()->admin_id);
        $this->postJson("/api/v1/admin/users/{$target->id}/notes", ['note' => ''])->assertStatus(422);
        $this->postJson("/api/v1/admin/users/{$target->id}/notes", ['note' => str_repeat('a', 2001)])->assertStatus(422);
        $this->postJson('/api/v1/admin/users/999999/notes', ['note' => 'x'])->assertNotFound();
        $this->assertSame(1, AdminNote::count());
    }

    public function test_dashboard_summarises_users_plots_and_security(): void
    {
        $this->makeUser('winery');
        $this->makeUser('viticulturist', ['can_login' => false]);
        SecurityEvent::create(['level' => 'warning', 'event' => 'failed_login', 'message' => 'x', 'created_at' => now()]);

        $this->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.users.total', 3)
            ->assertJsonPath('data.users.pending_approvals', 1)
            ->assertJsonPath('data.users.by_role.admin', 1)
            ->assertJsonPath('data.security.last_7_days.warning', 1)
            ->assertJsonCount(1, 'data.security.recent');
    }

    public function test_dashboard_serialises_empty_security_summary_as_an_object(): void
    {
        $response = $this->get('/api/v1/admin/dashboard', ['Accept' => 'application/json'])->assertOk();

        $this->assertStringContainsString('"last_7_days":{}', $response->getContent());
    }

    private function makeUser(string $role, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => $role,
            'can_login' => true,
            'email_verified_at' => now(),
            'is_readonly_admin' => false,
        ], $attributes));
    }
}
