<?php

namespace App\Policies;

use App\Models\LinkRequest;
use App\Models\User;

class LinkRequestPolicy
{
    public function view(User $user, LinkRequest $request): bool
    {
        return $user->isAdmin() || $request->involves($user);
    }

    /**
     * Solo quien debe consentir responde; nadie, ni un administrador, acepta en su nombre.
     */
    public function respond(User $user, LinkRequest $request): bool
    {
        return $request->isPending() && $request->target_id === $user->id;
    }

    public function cancel(User $user, LinkRequest $request): bool
    {
        return $request->isPending() && $request->requester_id === $user->id;
    }

    public function revoke(User $user, LinkRequest $request): bool
    {
        if (! $request->isAccepted()) {
            return false;
        }

        return $request->involves($user) || ($user->isAdmin() && ! $user->isReadOnlyAdmin());
    }
}
