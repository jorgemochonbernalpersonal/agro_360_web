<?php

namespace App\Models\Traits;

use Illuminate\Database\Eloquent\Builder;

trait HasAccountAccess
{
    public static function bootHasAccountAccess(): void
    {
        static::saving(fn (self $account) => $account->syncAccountAccess());
    }

    public function initializeHasAccountAccess(): void
    {
        $this->mergeCasts(['deactivated_at' => 'datetime', 'activation_pending_at' => 'datetime']);
    }

    public static function deactivationAttributes(): array
    {
        return [
            'can_login' => false,
            'deactivated_at' => now(),
            'activation_pending_at' => null,
            'invitation_token' => null,
            'invitation_sent_at' => null,
            'invitation_expires_at' => null,
        ];
    }

    public static function activationAttributes(): array
    {
        return ['can_login' => true, 'deactivated_at' => null, 'activation_pending_at' => null];
    }

    public function deactivate(): void
    {
        $this->forceFill(static::deactivationAttributes())->save();
    }

    public function awaitsActivation(): bool
    {
        return ! $this->can_login
            && $this->deactivated_at === null
            && $this->activation_pending_at !== null;
    }

    public function scopeAwaitingActivation(Builder $query): Builder
    {
        return $query->where('can_login', false)
            ->whereNull('deactivated_at')
            ->whereNotNull('activation_pending_at');
    }

    public function scopeClaimableWith(Builder $query, string $token): Builder
    {
        return $this->scopeAwaitingActivation($query)
            ->where('invitation_token', hash('sha256', $token))
            ->where('invitation_expires_at', '>', now());
    }

    private function syncAccountAccess(): void
    {
        if (! array_key_exists('can_login', $this->attributes)) {
            return;
        }

        if ($this->can_login) {
            if ($this->isDirty('can_login')) {
                $this->forceFill(['deactivated_at' => null, 'activation_pending_at' => null]);
            }

            return;
        }

        if (! $this->exists) {
            $this->activation_pending_at = $this->deactivated_at === null ? ($this->activation_pending_at ?? now()) : null;
        } elseif ($this->isDirty('can_login')) {
            $this->forceFill(['deactivated_at' => $this->deactivated_at ?? now(), 'activation_pending_at' => null]);
        } elseif ($this->isDirty('email') && ! $this->isDirty('invitation_token')) {
            $this->forceFill([
                'email_verified_at' => null,
                'invitation_token' => null,
                'invitation_sent_at' => null,
                'invitation_expires_at' => null,
            ]);
        }

        if ($this->isDirty(['can_login', 'invitation_token']) && ! $this->awaitsActivation()) {
            $this->forceFill(['invitation_token' => null, 'invitation_sent_at' => null, 'invitation_expires_at' => null]);
        }
    }
}
