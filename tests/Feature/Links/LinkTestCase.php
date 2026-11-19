<?php

namespace Tests\Feature\Links;

use App\Enums\LinkType;
use App\Models\User;
use App\Models\WineryViticulturist;
use App\Services\LinkRequestService;
use Tests\Feature\SupervisorTestCase;

abstract class LinkTestCase extends SupervisorTestCase
{
    protected function makeUser(string $role, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => $role,
            'email_verified_at' => now(),
            'can_login' => true,
        ], $attributes));
    }

    protected function makeOwnViticulturist(User $winery): User
    {
        $viticulturist = $this->makeUser('viticulturist');
        WineryViticulturist::create([
            'winery_id' => $winery->id,
            'viticulturist_id' => $viticulturist->id,
            'assigned_by' => $winery->id,
            'source' => WineryViticulturist::SOURCE_OWN,
        ]);

        return $viticulturist;
    }

    protected function enable(LinkType ...$types): void
    {
        foreach ($types as $type) {
            config(["links.enabled.{$type->value}" => true]);
        }
    }

    protected function service(): LinkRequestService
    {
        return app(LinkRequestService::class);
    }
}
