<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

abstract class RevocationTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database']);
    }

    protected function grantAccess(User $user): void
    {
        $user->createToken('old-phone');
        $user->forceFill(['remember_token' => 'old-remember-token'])->save();
        $this->storeSession('other-browser-'.$user->id, $user->id);
    }

    protected function storeSession(string $id, int $userId): void
    {
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $userId, 'payload' => '', 'last_activity' => time(),
        ]);
    }

    protected function assertAccessRevoked(User $user): void
    {
        $this->assertSame(0, $user->tokens()->count());
        $this->assertNotSame('old-remember-token', $user->fresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-browser-'.$user->id]);
    }

    protected function assertAccessKept(User $user): void
    {
        $this->assertSame(1, $user->tokens()->count());
        $this->assertSame('old-remember-token', $user->fresh()->remember_token);
        $this->assertDatabaseHas('sessions', ['id' => 'other-browser-'.$user->id]);
    }
}
