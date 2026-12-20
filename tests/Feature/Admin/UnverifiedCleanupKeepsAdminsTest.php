<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UnverifiedCleanupKeepsAdminsTest extends TestCase
{
    use RefreshDatabase;

    public static function commands(): array
    {
        return [
            'scheduled' => ['users:delete-unverified'],
            'manual' => ['users:cleanup-unverified'],
        ];
    }

    #[DataProvider('commands')]
    public function test_unverified_admin_survives_the_cleanup(string $command): void
    {
        $admin = $this->staleUser('admin');

        Artisan::call($command, ['--hours' => 24, '--no-interaction' => true]);

        $this->assertDatabaseHas('users', ['id' => $admin->id]);
    }

    #[DataProvider('commands')]
    public function test_unverified_regular_user_is_still_deleted(string $command): void
    {
        $user = $this->staleUser('viticulturist');

        Artisan::call($command, ['--hours' => 24, '--no-interaction' => true]);

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    private function staleUser(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'can_login' => true,
            'email_verified_at' => null,
            'created_at' => Carbon::now()->subHours(25),
        ]);
    }
}
