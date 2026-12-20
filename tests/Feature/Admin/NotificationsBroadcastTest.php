<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Notifications\Index;
use App\Mail\AdminBroadcastMail;
use App\Models\NotificationLog;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class NotificationsBroadcastTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->admin = $this->makeUser('admin', ['email' => 'admin@example.com']);
    }

    public function test_only_admins_can_open_the_broadcast_page(): void
    {
        $this->actingAs($this->makeUser('winery'))->get(route('admin.notifications.index'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.notifications.index'))->assertOk();
    }

    public function test_default_audience_is_verified_and_active_users_only(): void
    {
        $ok = $this->makeUser('viticulturist', ['email' => 'ok@example.com']);
        $this->makeUser('viticulturist', ['email' => 'sinverificar@example.com', 'email_verified_at' => null]);
        $this->makeUser('viticulturist', ['email' => 'inactivo@example.com', 'can_login' => false]);

        $this->broadcast()->assertHasNoErrors();

        Mail::assertQueuedCount(2);
        Mail::assertQueued(AdminBroadcastMail::class, fn ($mail) => $mail->hasTo('ok@example.com'));
        Mail::assertQueued(AdminBroadcastMail::class, fn ($mail) => $mail->hasTo('admin@example.com'));
        Mail::assertNotQueued(AdminBroadcastMail::class, fn ($mail) => $mail->hasTo('sinverificar@example.com'));
        Mail::assertNotQueued(AdminBroadcastMail::class, fn ($mail) => $mail->hasTo('inactivo@example.com'));
        $this->assertTrue($ok->exists);
    }

    public function test_role_filter_limits_recipients(): void
    {
        $this->makeUser('winery', ['email' => 'bodega@example.com']);
        $this->makeUser('viticulturist', ['email' => 'viti@example.com']);

        $this->broadcast(['audienceRole' => 'winery']);

        Mail::assertQueuedCount(1);
        Mail::assertQueued(AdminBroadcastMail::class, fn ($mail) => $mail->hasTo('bodega@example.com'));
    }

    public function test_an_empty_filter_widens_the_audience_to_unverified_and_inactive_users(): void
    {
        $this->makeUser('winery', ['email' => 'a@example.com', 'email_verified_at' => null]);
        $this->makeUser('winery', ['email' => 'b@example.com', 'can_login' => false]);

        $this->broadcast(['audienceRole' => 'winery', 'audienceVerified' => '', 'audienceActive' => '']);

        Mail::assertQueuedCount(2);
    }

    public function test_an_unknown_role_reaches_nobody_and_records_nothing(): void
    {
        $this->broadcast(['audienceRole' => 'rol-inexistente']);

        Mail::assertNothingQueued();
        $this->assertSame(0, NotificationLog::count());
        $this->assertSame(0, SecurityEvent::where('event', 'admin_broadcast_sent')->count());
    }

    public function test_invalid_subject_or_message_sends_nothing(): void
    {
        $this->makeUser('winery');

        $this->broadcast(['subject' => 'ab', 'message' => 'corto'])->assertHasErrors(['subject', 'message']);
        $this->broadcast(['subject' => str_repeat('a', 201)])->assertHasErrors(['subject']);

        Mail::assertNothingQueued();
        $this->assertSame(0, NotificationLog::count());
    }

    public function test_preview_only_opens_when_the_form_is_valid(): void
    {
        Livewire::actingAs($this->admin)->test(Index::class)
            ->set('subject', 'ab')
            ->call('openPreview')
            ->assertHasErrors('subject')
            ->assertSet('showPreviewModal', false)
            ->set('subject', 'Aviso importante')
            ->set('message', 'Mensaje suficientemente largo')
            ->call('openPreview')
            ->assertHasNoErrors()
            ->assertSet('showPreviewModal', true);

        Mail::assertNothingQueued();
    }

    public function test_readonly_admin_cannot_send_broadcasts(): void
    {
        $this->makeUser('winery');
        $readonly = $this->makeUser('admin', ['email' => 'ro@example.com']);
        $readonly->forceFill(['is_readonly_admin' => true])->save();

        Livewire::actingAs($readonly)->test(Index::class)
            ->set('subject', 'Aviso importante')
            ->set('message', 'Mensaje suficientemente largo')
            ->call('send');

        Mail::assertNothingQueued();
        $this->assertSame(0, NotificationLog::count());
    }

    public function test_a_send_is_logged_and_audited_and_the_form_is_reset(): void
    {
        $this->makeUser('winery');

        $component = $this->broadcast(['audienceRole' => 'winery', 'subject' => 'Mantenimiento', 'message' => 'Texto interno del aviso']);
        $component->assertSet('subject', '')->assertSet('message', '')->assertSet('showPreviewModal', false);

        $log = NotificationLog::first();
        $this->assertSame($this->admin->id, $log->admin_id);
        $this->assertSame(1, $log->recipient_count);
        $this->assertSame('winery', $log->audience_role);
        $this->assertTrue($log->audience_verified);
        $this->assertTrue($log->audience_active);

        $event = SecurityEvent::where('event', 'admin_broadcast_sent')->first();
        $this->assertNotNull($event);
        $this->assertSame(1, $event->context['recipient_count']);
        $this->assertStringNotContainsString('Texto interno del aviso', json_encode($event->context));
    }

    public function test_the_mail_escapes_html_in_the_message(): void
    {
        $html = (new AdminBroadcastMail('Asunto', '<script>alert(1)</script> hola'))->render();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_recipient_count_matches_the_filters(): void
    {
        $this->makeUser('winery');
        $this->makeUser('winery');

        Livewire::actingAs($this->admin)->test(Index::class)
            ->set('audienceRole', 'winery')
            ->assertViewHas('recipientCount', 2);
    }

    private function broadcast(array $state = [])
    {
        $state = array_merge(['subject' => 'Aviso importante', 'message' => 'Mensaje suficientemente largo'], $state);
        $component = Livewire::actingAs($this->admin)->test(Index::class);

        foreach ($state as $property => $value) {
            $component->set($property, $value);
        }

        return $component->call('send');
    }

    private function makeUser(string $role, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => $role,
            'email_verified_at' => now(),
            'can_login' => true,
        ], $attributes));
    }
}
