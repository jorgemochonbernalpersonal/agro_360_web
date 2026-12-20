<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Settings\Index;
use App\Models\AppSetting;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\TestCase;

class SettingsManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private array $baseline;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true, 'is_readonly_admin' => false]);
        $this->baseline = AppSetting::pluck('value', 'key')->all();
    }

    public function test_platform_settings_persist_and_the_audit_records_only_what_changed(): void
    {
        Livewire::actingAs($this->admin)->test(Index::class)
            ->set('registration_open', false)
            ->set('support_email', 'ayuda@example.test')
            ->call('savePlatform');

        $this->assertFalse(AppSetting::getBool('registration_open', true));
        $this->assertSame('ayuda@example.test', AppSetting::get('support_email'));
        $changes = SecurityEvent::where('event', 'settings_platform_changed')->firstOrFail()->context['changes'];
        $this->assertEqualsCanonicalizing(['registration_open', 'support_email'], array_keys($changes));
        $this->assertSame($this->admin->id, SecurityEvent::where('event', 'settings_platform_changed')->first()->admin_id);
    }

    public function test_saving_without_changes_does_not_create_an_audit_event(): void
    {
        Livewire::actingAs($this->admin)->test(Index::class)->call('savePlatform')->call('saveSecurity')->call('saveModules');

        $this->assertSame(0, SecurityEvent::where('event', 'like', 'settings_%')->count());
    }

    public function test_invalid_support_email_is_rejected_and_nothing_is_saved(): void
    {
        Livewire::actingAs($this->admin)->test(Index::class)
            ->set('support_email', 'no-es-un-email')
            ->set('registration_open', false)
            ->call('savePlatform')
            ->assertHasErrors('support_email');

        $this->assertSettingsUnchanged();
    }

    public function test_beta_date_must_be_in_the_future(): void
    {
        $component = Livewire::actingAs($this->admin)->test(Index::class);

        $component->set('beta_end_date', now()->subDay()->toDateString())->call('saveBeta')->assertHasErrors('beta_end_date');
        $component->set('beta_end_date', 'ayer')->call('saveBeta')->assertHasErrors('beta_end_date');
        $this->assertSettingsUnchanged();

        $future = now()->addMonth()->toDateString();
        $component->set('beta_end_date', $future)->call('saveBeta')->assertHasNoErrors();
        $this->assertSame($future, AppSetting::get('beta_end_date'));
        $this->assertSame(1, SecurityEvent::where('event', 'settings_beta_date_changed')->count());
    }

    public function test_a_historical_beta_date_can_be_kept_without_error_or_audit(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 18));
        AppSetting::set('beta_end_date', '2026-06-30');

        Livewire::actingAs($this->admin)->test(Index::class)
            ->assertSet('beta_end_date', '2026-06-30')
            ->call('saveBeta')
            ->assertHasNoErrors();

        $this->assertSame('2026-06-30', AppSetting::get('beta_end_date'));
        $this->assertSame(0, SecurityEvent::where('event', 'settings_beta_date_changed')->count());
    }

    public function test_changing_to_another_past_date_is_still_rejected_and_a_future_date_is_accepted(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 18));
        AppSetting::set('beta_end_date', '2026-06-30');

        $component = Livewire::actingAs($this->admin)->test(Index::class);
        $component->set('beta_end_date', '2026-07-15')->call('saveBeta')->assertHasErrors('beta_end_date');
        $this->assertSame('2026-06-30', AppSetting::get('beta_end_date'));

        $component->set('beta_end_date', '2027-03-31')->call('saveBeta')->assertHasNoErrors();
        $this->assertSame('2027-03-31', AppSetting::get('beta_end_date'));
    }

    public function test_unrelated_settings_save_while_the_beta_date_is_historical(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 18));
        AppSetting::set('beta_end_date', '2026-06-30');

        Livewire::actingAs($this->admin)->test(Index::class)
            ->set('support_email', 'nuevo@agro365.es')
            ->call('savePlatform')
            ->assertHasNoErrors();

        $this->assertSame('nuevo@agro365.es', AppSetting::get('support_email'));
        $this->assertSame('2026-06-30', AppSetting::get('beta_end_date'));
    }

    public function test_the_beta_status_is_reported_as_expired_or_active(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 18));
        AppSetting::set('beta_end_date', '2026-06-30');

        Livewire::actingAs($this->admin)->test(Index::class)->assertSee(__('Beta vencida'));

        AppSetting::set('beta_end_date', '2027-03-31');

        Livewire::actingAs($this->admin)->test(Index::class)->assertDontSee(__('Beta vencida'))->assertSee(__('Beta vigente'));
    }

    public function test_settings_without_effect_are_labelled_and_operative_ones_are_not(): void
    {
        $html = Livewire::actingAs($this->admin)->test(Index::class)->html();

        $this->assertSame(3, substr_count($html, __('No operativo todavía')));
        $this->assertStringNotContainsString('se aplican en el próximo login', $html);
        $this->assertStringNotContainsString('muestra una página de mantenimiento', strtolower($html));
    }

    public function test_password_length_is_bounded(): void
    {
        $component = Livewire::actingAs($this->admin)->test(Index::class);

        $component->set('password_min_length', 5)->call('saveSecurity')->assertHasErrors('password_min_length');
        $component->set('password_min_length', 33)->call('saveSecurity')->assertHasErrors('password_min_length');
        $this->assertSettingsUnchanged();

        $component->set('password_min_length', 12)->set('require_strong_password', true)->call('saveSecurity')->assertHasNoErrors();
        $this->assertSame(12, (int) AppSetting::get('password_min_length'));
        $this->assertTrue(AppSetting::getBool('require_strong_password'));
        $this->assertSame(2, count(SecurityEvent::where('event', 'settings_security_changed')->firstOrFail()->context['changes']));
    }

    public function test_module_switches_persist_and_audit(): void
    {
        Livewire::actingAs($this->admin)->test(Index::class)->set('module_pac', false)->call('saveModules');

        $this->assertFalse(AppSetting::getBool('module_pac', true));
        $this->assertTrue(AppSetting::getBool('module_silicie', true));
        $this->assertSame(['module_pac'], array_keys(SecurityEvent::where('event', 'settings_modules_changed')->firstOrFail()->context['changes']));
    }

    public function test_read_only_admin_cannot_change_any_setting(): void
    {
        $readOnly = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true, 'is_readonly_admin' => true]);

        Livewire::actingAs($readOnly)->test(Index::class)
            ->set('registration_open', false)
            ->set('maintenance_mode', true)
            ->set('password_min_length', 20)
            ->set('module_pac', false)
            ->set('beta_end_date', now()->addYear()->toDateString())
            ->call('savePlatform')->call('saveSecurity')->call('saveModules')->call('saveBeta');

        $this->assertSettingsUnchanged();
        $this->assertSame(0, SecurityEvent::where('event', 'like', 'settings_%')->count());
    }

    public function test_the_mounted_form_reflects_stored_values_and_only_admins_can_open_it(): void
    {
        AppSetting::set('support_email', 'guardado@example.test');
        AppSetting::set('module_silicie', '0');

        Livewire::actingAs($this->admin)->test(Index::class)
            ->assertSet('support_email', 'guardado@example.test')
            ->assertSet('module_silicie', false);

        $viticulturist = User::factory()->create(['role' => 'viticulturist', 'email_verified_at' => now(), 'can_login' => true, 'is_beta_user' => false]);
        $this->actingAs($viticulturist)->get(route('admin.settings.index'))->assertForbidden();
    }

    private function assertSettingsUnchanged(): void
    {
        $this->assertSame($this->baseline, AppSetting::pluck('value', 'key')->all());
    }
}
