<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Settings\Index as SettingsIndex;
use App\Models\AppSetting;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class AdminApiSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/settings';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_show_lists_every_managed_key(): void
    {
        AppSetting::set('support_email', 'ayuda@example.com');
        Sanctum::actingAs($this->admin(), ['*']);

        $response = $this->getJson(self::URL)->assertOk();

        foreach (['registration_open', 'maintenance_mode', 'support_email', 'beta_end_date', 'password_min_length', 'require_strong_password', 'module_silicie', 'module_pac'] as $key) {
            $this->assertArrayHasKey($key, $response->json('data'));
        }
        $this->assertSame('ayuda@example.com', $response->json('data.support_email'));
    }

    public function test_non_admin_and_guests_cannot_use_the_settings_api(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create(['role' => 'winery', 'can_login' => true, 'email_verified_at' => now()]), ['*']);
        $this->getJson(self::URL)->assertForbidden();
        $this->putJson(self::URL, ['support_email' => 'x@example.com'])->assertForbidden();
    }

    public function test_readonly_admin_cannot_update_settings(): void
    {
        $readonly = $this->admin();
        $readonly->forceFill(['is_readonly_admin' => true])->save();
        Sanctum::actingAs($readonly, ['*']);

        $this->putJson(self::URL, ['support_email' => 'nuevo@example.com'])->assertForbidden();
        $this->assertNotSame('nuevo@example.com', AppSetting::get('support_email'));
    }

    public function test_update_persists_only_sent_keys_and_logs_the_key_names(): void
    {
        AppSetting::set('support_email', 'previo@example.com');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $this->putJson(self::URL, ['registration_open' => false])->assertOk()
            ->assertJsonPath('data.registration_open', '0');

        $this->assertSame('previo@example.com', AppSetting::get('support_email'));
        $event = SecurityEvent::where('event', 'admin_settings_updated')->latest('id')->first();
        $this->assertNotNull($event);
        $this->assertSame(['registration_open'], $event->context['keys']);
    }

    public function test_update_validates_email_and_booleans(): void
    {
        Sanctum::actingAs($this->admin(), ['*']);

        $this->putJson(self::URL, ['support_email' => 'no-es-email'])->assertStatus(422);
        $this->putJson(self::URL, ['registration_open' => 'quizas'])->assertStatus(422);
    }

    public function test_beta_date_in_the_past_is_rejected_when_it_changes_the_stored_value(): void
    {
        AppSetting::set('beta_end_date', now()->addMonth()->toDateString());
        Sanctum::actingAs($this->admin(), ['*']);

        $this->putJson(self::URL, ['beta_end_date' => now()->subDay()->toDateString()])->assertStatus(422);
        $this->assertSame(now()->addMonth()->toDateString(), AppSetting::get('beta_end_date'));
    }

    public function test_beta_date_cannot_be_cleared_through_the_api(): void
    {
        AppSetting::set('beta_end_date', now()->addMonth()->toDateString());
        Sanctum::actingAs($this->admin(), ['*']);

        $this->putJson(self::URL, ['beta_end_date' => null])->assertStatus(422);
        $this->assertSame(now()->addMonth()->toDateString(), AppSetting::get('beta_end_date'));
    }

    public function test_an_unchanged_historical_beta_date_can_be_resent_like_in_the_web(): void
    {
        $historical = now()->subMonth()->toDateString();
        AppSetting::set('beta_end_date', $historical);
        Sanctum::actingAs($this->admin(), ['*']);

        $this->putJson(self::URL, ['beta_end_date' => $historical, 'support_email' => 'a@example.com'])->assertOk();
        $this->assertSame($historical, AppSetting::get('beta_end_date'));
    }

    public function test_a_future_beta_date_is_accepted_and_web_and_api_agree(): void
    {
        $past = now()->subMonth()->toDateString();
        AppSetting::set('beta_end_date', $past);
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $this->putJson(self::URL, ['beta_end_date' => now()->addDays(10)->toDateString()])->assertOk();

        Livewire::actingAs($admin)->test(SettingsIndex::class)
            ->set('beta_end_date', $past)
            ->call('saveBeta')
            ->assertHasErrors('beta_end_date');
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'can_login' => true, 'email_verified_at' => now(), 'is_readonly_admin' => false]);
    }
}
