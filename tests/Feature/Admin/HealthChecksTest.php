<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Health\Index;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

class HealthChecksTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admins_cannot_open_the_health_page(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'winery', 'email_verified_at' => now(), 'can_login' => true]))
            ->get(route('admin.health.index'))
            ->assertForbidden();
    }

    public function test_queue_is_ok_when_empty(): void
    {
        $this->assertSame(['status' => 'ok', 'pending' => 0, 'failed' => 0], $this->check('checkQueue'));
    }

    public function test_queue_reports_error_with_failed_jobs_and_warning_with_a_backlog(): void
    {
        $this->insertPendingJobs(51);
        $this->assertSame('warning', $this->check('checkQueue')['status']);

        DB::table('failed_jobs')->insert([
            'uuid' => 'a-uuid-1', 'connection' => 'database', 'queue' => 'default',
            'payload' => '{}', 'exception' => 'boom', 'failed_at' => now(),
        ]);

        $result = $this->check('checkQueue');
        $this->assertSame('error', $result['status']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame(51, $result['pending']);
    }

    public function test_security_status_escalates_with_alerts_and_warning_volume(): void
    {
        $this->assertSame('ok', $this->check('checkSecurity')['status']);

        foreach (range(1, 11) as $i) {
            $this->event('warning', 'failed_login');
        }
        $result = $this->check('checkSecurity');
        $this->assertSame('warning', $result['status']);
        $this->assertSame(11, $result['failed_logins']);

        $this->event('alert', 'account_locked');
        $result = $this->check('checkSecurity');
        $this->assertSame('error', $result['status']);
        $this->assertSame(1, $result['alerts']);
        $this->assertSame(1, $result['locked']);
    }

    public function test_security_status_ignores_events_older_than_a_day(): void
    {
        $this->event('critical', 'old_event', now()->subHours(30));

        $result = $this->check('checkSecurity');

        $this->assertSame('ok', $result['status']);
        $this->assertSame(0, $result['total']);
    }

    public function test_cache_and_disk_checks_return_a_status(): void
    {
        $this->assertSame('ok', $this->check('checkCache')['status']);
        $this->assertArrayHasKey('status', $this->check('checkDisk'));
        $this->assertArrayHasKey('status', $this->check('checkDatabase'));
    }

    public function test_email_check_is_local_for_log_driver_and_warns_without_a_host(): void
    {
        config(['mail.default' => 'log']);
        $this->assertSame('ok', $this->check('checkEmail')['status']);

        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => null]);
        $this->assertSame('warning', $this->check('checkEmail')['status']);
    }

    private function check(string $method): array
    {
        $reflection = new ReflectionMethod(Index::class, $method);

        return $reflection->invoke(new Index);
    }

    private function insertPendingJobs(int $count): void
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = ['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => time(), 'created_at' => time()];
        }
        DB::table('jobs')->insert($rows);
    }

    private function event(string $level, string $event, $at = null): void
    {
        SecurityEvent::create(['level' => $level, 'event' => $event, 'message' => $event, 'created_at' => $at ?? now()]);
    }
}
