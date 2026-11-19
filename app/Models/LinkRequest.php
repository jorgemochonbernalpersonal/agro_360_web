<?php

namespace App\Models;

use App\Enums\LinkRequestStatus;
use App\Enums\LinkType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LinkRequest extends Model
{
    protected $fillable = [
        'type',
        'status',
        'requester_id',
        'target_id',
        'context_id',
        'message',
        'expires_at',
        'reminded_at',
        'responded_at',
        'revoked_at',
        'revoked_by',
        'revoke_reason',
        'revoked_by_admin',
    ];

    protected $casts = [
        'type' => LinkType::class,
        'status' => LinkRequestStatus::class,
        'expires_at' => 'datetime',
        'reminded_at' => 'datetime',
        'responded_at' => 'datetime',
        'revoked_at' => 'datetime',
        'revoked_by_admin' => 'boolean',
    ];

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    /** @return BelongsTo<User, $this> */
    public function target(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_id');
    }

    /** @return BelongsTo<User, $this> */
    public function context(): BelongsTo
    {
        return $this->belongsTo(User::class, 'context_id');
    }

    /** @return BelongsTo<User, $this> */
    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function isPending(): bool
    {
        return $this->status === LinkRequestStatus::Pending;
    }

    public function isAccepted(): bool
    {
        return $this->status === LinkRequestStatus::Accepted;
    }

    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function involves(User $user): bool
    {
        return in_array($user->id, [$this->requester_id, $this->target_id], true);
    }

    /**
     * @param Builder<LinkRequest> $query
     *
     * @return Builder<LinkRequest>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', LinkRequestStatus::Pending);
    }

    protected static function booted(): void
    {
        // Mantiene el índice único de «una sola solicitud pendiente» sin depender de cada llamador.
        static::saving(function (LinkRequest $request) {
            $request->pending_flag = $request->isPending() ? 1 : null;
        });
    }
}
