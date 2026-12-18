<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\FailedJobs\Index;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class FailedJobsTraceabilityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true, 'is_readonly_admin' => false]);
    }

    public function test_retry_all_requeues_database_jobs_and_leaves_other_connections_untouched(): void
    {
        $db = $this->failed('default', 'database', 'App\\Jobs\\A');
        $redis = $this->failed('default', 'redis', 'App\\Jobs\\B');
        $missing = $this->failed('default', 'ghost-connection', 'App\\Jobs\\C');

        Livewire::actingAs($this->admin)->test(Index::class)->call('retryAll');

        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertNull(DB::table('failed_jobs')->where('id', $db)->first());
        $this->assertNotNull(DB::table('failed_jobs')->where('id', $redis)->first());
        $this->assertNotNull(DB::table('failed_jobs')->where('id', $missing)->first());
    }

    public function test_retry_job_on_an_unsupported_connection_is_refused_without_side_effects(): void
    {
        $redis = $this->failed('default', 'redis', 'App\\Jobs\\B');

        Livewire::actingAs($this->admin)->test(Index::class)->call('retryJob', $redis);

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertNotNull(DB::table('failed_jobs')->where('id', $redis)->first());
        $this->assertSame(0, SecurityEvent::where('event', 'failed_job_retried')->count());
    }

    public function test_retry_all_audit_identifies_the_affected_jobs_and_the_skipped_ones(): void
    {
        $a = $this->failed('default', 'database', 'App\\Jobs\\A');
        $b = $this->failed('emails', 'database', 'App\\Jobs\\A');
        $c = $this->failed('default', 'redis', 'App\\Jobs\\B');

        Livewire::actingAs($this->admin)->test(Index::class)->call('retryAll');

        $context = SecurityEvent::where('event', 'failed_jobs_retry_all')->firstOrFail()->context;
        $this->assertSame(2, $context['count']);
        $this->assertEqualsCanonicalizing([$a, $b], $context['job_ids']);
        $this->assertSame(['default' => 1, 'emails' => 1], $context['by_queue']);
        $this->assertSame(['App\\Jobs\\A' => 2], $context['by_job']);
        $this->assertSame(1, $context['skipped']);
        $this->assertSame([$c], $context['skipped_ids']);
        $this->assertSame($this->admin->id, SecurityEvent::where('event', 'failed_jobs_retry_all')->first()->admin_id);
    }

    public function test_audit_never_stores_payload_or_exception_content(): void
    {
        $this->failed('default', 'database', 'App\\Jobs\\A', 'SECRETO-DE-PRUEBA');

        Livewire::actingAs($this->admin)->test(Index::class)->call('retryAll');

        $this->assertStringNotContainsString('SECRETO-DE-PRUEBA', json_encode(SecurityEvent::all()->toArray()));
    }

    public function test_delete_job_is_audited(): void
    {
        $id = $this->failed('emails', 'database', 'App\\Jobs\\A');

        Livewire::actingAs($this->admin)->test(Index::class)->call('deleteJob', $id);

        $this->assertNull(DB::table('failed_jobs')->where('id', $id)->first());
        $event = SecurityEvent::where('event', 'failed_job_deleted')->firstOrFail();
        $this->assertSame($id, $event->context['job_id']);
        $this->assertSame('emails', $event->context['queue']);
        $this->assertSame('App\\Jobs\\A', $event->context['job']);
    }

    public function test_delete_job_that_does_not_exist_is_not_audited(): void
    {
        Livewire::actingAs($this->admin)->test(Index::class)->call('deleteJob', 999999);

        $this->assertSame(0, SecurityEvent::where('event', 'failed_job_deleted')->count());
    }

    public function test_delete_all_deletes_only_the_jobs_it_audited(): void
    {
        $first = $this->failed('default', 'database', 'App\\Jobs\\A');
        $late = null;
        DB::listen(function ($query) use (&$late) {
            if ($late === null && str_starts_with($query->sql, 'delete from `failed_jobs`')) {
                $late = $this->failed('default', 'database', 'App\\Jobs\\Late');
            }
        });

        Livewire::actingAs($this->admin)->test(Index::class)->call('deleteAll');

        $this->assertNotNull($late);
        $this->assertNotNull(DB::table('failed_jobs')->where('id', $late)->first());
        $context = SecurityEvent::where('event', 'failed_jobs_flush')->firstOrFail()->context;
        $this->assertSame([$first], $context['job_ids']);
        $this->assertSame(1, $context['count']);
    }

    public function test_audit_ids_are_capped_but_the_count_is_exact(): void
    {
        for ($i = 0; $i < 130; $i++) {
            $this->failed();
        }

        Livewire::actingAs($this->admin)->test(Index::class)->call('retryAll');

        $context = SecurityEvent::where('event', 'failed_jobs_retry_all')->firstOrFail()->context;
        $this->assertSame(130, $context['count']);
        $this->assertCount(100, $context['job_ids']);
        $this->assertTrue($context['ids_truncated']);
    }

    public function test_connections_with_another_driver_or_database_connection_are_skipped(): void
    {
        config(['queue.connections.other-driver' => ['driver' => 'redis']]);
        config(['queue.connections.other-db' => ['driver' => 'database', 'connection' => 'some-other-db', 'table' => 'jobs']]);
        $a = $this->failed('default', 'other-driver');
        $b = $this->failed('default', 'other-db');

        Livewire::actingAs($this->admin)->test(Index::class)->call('retryAll');

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(2, DB::table('failed_jobs')->whereIn('id', [$a, $b])->count());
    }

    public function test_a_custom_queue_table_is_honoured(): void
    {
        config(['queue.connections.database.table' => 'jobs_alt']);
        DB::statement('create temporary table jobs_alt like jobs');
        $id = $this->failed();

        Livewire::actingAs($this->admin)->test(Index::class)->call('retryJob', $id);

        $this->assertSame(1, DB::table('jobs_alt')->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_audit_groups_are_bounded(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->failed('default', 'database', 'App\\Jobs\\Job'.$i);
        }

        Livewire::actingAs($this->admin)->test(Index::class)->call('retryAll');

        $this->assertCount(50, SecurityEvent::where('event', 'failed_jobs_retry_all')->firstOrFail()->context['by_job']);
    }

    public function test_the_destructive_button_names_what_it_deletes(): void
    {
        $this->failed();
        $this->failed();

        Livewire::actingAs($this->admin)->test(Index::class)
            ->assertSee('Eliminar todos (2)')
            ->assertDontSee('Vaciar cola');
    }

    private function failed(string $queue = 'default', string $connection = 'database', string $job = 'App\\Jobs\\X', string $exception = 'synthetic'): int
    {
        return DB::table('failed_jobs')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'connection' => $connection,
            'queue' => $queue,
            'payload' => json_encode(['displayName' => $job, 'data' => ['x' => 1]]),
            'exception' => $exception,
            'failed_at' => now(),
        ]);
    }
}
