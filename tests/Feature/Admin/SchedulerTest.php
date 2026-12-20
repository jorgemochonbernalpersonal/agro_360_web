<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Scheduler\Index;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\TestCase;

class SchedulerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true, 'is_readonly_admin' => false]);
    }

    public function test_commands_outside_the_whitelist_and_queue_work_are_never_executed(): void
    {
        Artisan::shouldReceive('call')->never();

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('runNow', 'migrate:fresh')
            ->call('runNow', 'queue:work')
            ->call('runNow', '');

        $this->assertSame(0, SecurityEvent::where('event', 'scheduler_command_run')->count());
    }

    public function test_a_whitelisted_command_runs_records_last_run_and_audits(): void
    {
        Artisan::shouldReceive('call')->once()->with('logs:cleanup')->andReturn(0);

        Livewire::actingAs($this->admin)->test(Index::class)->call('runNow', 'logs:cleanup');

        $this->assertNotNull(Cache::get('scheduler.last_run.logs:cleanup'));
        $event = SecurityEvent::where('event', 'scheduler_command_run')->firstOrFail();
        $this->assertSame('logs:cleanup', $event->context['command']);
        $this->assertSame($this->admin->id, $event->admin_id);
    }

    public function test_a_failing_command_does_not_record_a_last_run_and_audits_the_failure(): void
    {
        Artisan::shouldReceive('call')->once()->with('logs:cleanup')->andThrow(new \RuntimeException('boom'));

        Livewire::actingAs($this->admin)->test(Index::class)->call('runNow', 'logs:cleanup');

        $this->assertNull(Cache::get('scheduler.last_run.logs:cleanup'));
        $this->assertSame('failed', SecurityEvent::where('event', 'scheduler_command_run')->firstOrFail()->context['result']);
    }

    public function test_a_command_with_a_non_zero_exit_code_is_a_failure(): void
    {
        Artisan::shouldReceive('call')->once()->with('logs:cleanup')->andReturn(1);

        Livewire::actingAs($this->admin)->test(Index::class)->call('runNow', 'logs:cleanup');

        $this->assertNull(Cache::get('scheduler.last_run.logs:cleanup'));
        $this->assertSame('failed', SecurityEvent::where('event', 'scheduler_command_run')->firstOrFail()->context['result']);
    }

    public function test_read_only_admin_cannot_run_commands(): void
    {
        $readOnly = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true, 'is_readonly_admin' => true]);
        Artisan::shouldReceive('call')->never();

        Livewire::actingAs($readOnly)->test(Index::class)->call('runNow', 'logs:cleanup');

        $this->assertNull(Cache::get('scheduler.last_run.logs:cleanup'));
    }

    public function test_the_page_lists_tasks_and_is_admin_only(): void
    {
        Livewire::actingAs($this->admin)->test(Index::class)
            ->assertViewHas('tasks', fn ($tasks) => $tasks->contains('command', 'logs:cleanup'));

        $viticulturist = User::factory()->create(['role' => 'viticulturist', 'email_verified_at' => now(), 'can_login' => true, 'is_beta_user' => false]);
        $this->actingAs($viticulturist)->get(route('admin.scheduler.index'))->assertForbidden();
    }
}
