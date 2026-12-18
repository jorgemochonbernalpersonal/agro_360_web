<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\FailedJobs\Index;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class FailedJobsManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true, 'is_readonly_admin' => false]);
    }

    public function test_retry_all_moves_every_job_exactly_once_and_logs(): void
    {
        $this->failed();
        $this->failed('emails');

        Livewire::actingAs($this->admin)->test(Index::class)->call('retryAll');

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(2, DB::table('jobs')->count());
        $this->assertSame(2, (int) SecurityEvent::where('event', 'failed_jobs_retry_all')->first()->context['count']);
    }

    public function test_retry_all_deletes_only_the_jobs_it_requeued(): void
    {
        $this->failed();
        $late = null;
        DB::listen(function ($query) use (&$late) {
            if ($late === null && str_starts_with($query->sql, 'insert into `jobs`')) {
                $late = $this->failed('late');
            }
        });

        Livewire::actingAs($this->admin)->test(Index::class)->call('retryAll');

        $this->assertNotNull($late);
        $this->assertNotNull(DB::table('failed_jobs')->where('id', $late)->first());
    }

    public function test_retry_all_handles_more_than_one_chunk(): void
    {
        for ($i = 0; $i < 520; $i++) {
            $this->failed();
        }

        Livewire::actingAs($this->admin)->test(Index::class)->call('retryAll');

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(520, DB::table('jobs')->count());
    }

    public function test_retry_all_is_all_or_nothing(): void
    {
        $this->failed();
        $this->failed(str_repeat('q', 400));

        Livewire::actingAs($this->admin)->test(Index::class)->call('retryAll');

        $this->assertSame(2, DB::table('failed_jobs')->count());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, SecurityEvent::where('event', 'failed_jobs_retry_all')->count());
    }

    public function test_retry_job_is_all_or_nothing(): void
    {
        $id = $this->failed(str_repeat('q', 400));

        Livewire::actingAs($this->admin)->test(Index::class)->call('retryJob', $id);

        $this->assertNotNull(DB::table('failed_jobs')->where('id', $id)->first());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_retry_job_twice_enqueues_only_once(): void
    {
        $id = $this->failed();
        $component = Livewire::actingAs($this->admin)->test(Index::class);

        $component->call('retryJob', $id)->call('retryJob', $id);

        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertSame(1, SecurityEvent::where('event', 'failed_job_retried')->count());
    }

    public function test_read_only_admin_cannot_retry_or_delete(): void
    {
        $readonly = User::factory()->create(['role' => 'admin', 'is_readonly_admin' => true, 'email_verified_at' => now(), 'can_login' => true]);
        $id = $this->failed();

        Livewire::actingAs($readonly)->test(Index::class)
            ->call('retryJob', $id)
            ->call('retryAll')
            ->call('deleteJob', $id)
            ->call('deleteAll');

        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_delete_all_removes_everything_and_logs(): void
    {
        $this->failed();
        $this->failed();

        Livewire::actingAs($this->admin)->test(Index::class)->call('deleteAll');

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(1, SecurityEvent::where('event', 'failed_jobs_flush')->count());
    }

    private function failed(string $queue = 'default'): int
    {
        return DB::table('failed_jobs')->insertGetId([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'connection' => 'database',
            'queue' => $queue,
            'payload' => '{"displayName":"Sintetico"}',
            'exception' => 'synthetic',
            'failed_at' => now(),
        ]);
    }
}
