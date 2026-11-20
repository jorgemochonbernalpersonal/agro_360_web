<?php

namespace App\Services;

use App\Enums\LinkRequestStatus;
use App\Enums\LinkType;
use App\Exceptions\LinkRequestException;
use App\Models\AuditLog;
use App\Models\LinkRequest;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Único escritor del ciclo de vida de una solicitud de vinculación.
 * Una solicitud pendiente nunca concede acceso: el vínculo se crea solo al aceptar.
 */
class LinkRequestService
{
    private const MAX_TEXT_LENGTH = 500;

    public function __construct(private readonly LinkRecordStore $records) {}

    public function request(LinkType $type, User $requester, User $target, ?User $context = null, ?string $message = null): LinkRequest
    {
        $this->assertFitsColumn($message);
        $this->assertEligible($type, $requester, $target, $context);
        $this->assertNoConflict($type, $requester, $target, $context);

        try {
            return DB::transaction(function () use ($type, $requester, $target, $context, $message) {
                $request = LinkRequest::create([
                    'type' => $type,
                    'status' => LinkRequestStatus::Pending,
                    'requester_id' => $requester->id,
                    'target_id' => $target->id,
                    'context_id' => $context?->id,
                    'message' => $message,
                    'expires_at' => now()->addDays((int) config('links.expiry_days')),
                ]);
                $this->audit($request, 'link_requested', $requester, null);

                return $request;
            });
        } catch (UniqueConstraintViolationException) {
            throw new LinkRequestException(__('Ya existe una solicitud pendiente para esta vinculación.'));
        }
    }

    public function accept(LinkRequest $request, User $actor): LinkRequest
    {
        Gate::forUser($actor)->authorize('respond', $request);

        return $this->transition($request, function (LinkRequest $locked) use ($actor) {
            $this->assertEligible($locked->type, $locked->requester, $locked->target, $locked->context);
            $this->assertNoConflict($locked->type, $locked->requester, $locked->target, $locked->context, checkPending: false);
            $this->records->create($locked);
            $this->setStatus($locked, LinkRequestStatus::Accepted, $actor, 'link_accepted', ['responded_at' => now()]);
        });
    }

    public function reject(LinkRequest $request, User $actor): LinkRequest
    {
        Gate::forUser($actor)->authorize('respond', $request);

        return $this->transition($request, fn (LinkRequest $locked) => $this->setStatus(
            $locked, LinkRequestStatus::Rejected, $actor, 'link_rejected', ['responded_at' => now()]
        ));
    }

    public function cancel(LinkRequest $request, User $actor): LinkRequest
    {
        Gate::forUser($actor)->authorize('cancel', $request);

        return $this->transition($request, fn (LinkRequest $locked) => $this->setStatus(
            $locked, LinkRequestStatus::Cancelled, $actor, 'link_cancelled'
        ));
    }

    public function revoke(LinkRequest $request, User $actor, ?string $reason = null): LinkRequest
    {
        Gate::forUser($actor)->authorize('revoke', $request);

        $this->assertFitsColumn($reason);
        $byAdmin = $actor->isAdmin() && ! $request->involves($actor);
        if ($byAdmin && blank($reason)) {
            throw new LinkRequestException(__('La intervención del administrador requiere un motivo.'));
        }

        return DB::transaction(function () use ($request, $actor, $reason, $byAdmin) {
            $locked = LinkRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! $locked->isAccepted()) {
                throw new LinkRequestException(__('Solo se puede revocar una vinculación aceptada.'));
            }

            $this->records->deleteFor($locked);
            $this->setStatus($locked, LinkRequestStatus::Revoked, $actor, 'link_revoked', [
                'revoked_at' => now(),
                'revoked_by' => $actor->id,
                'revoke_reason' => $reason,
                'revoked_by_admin' => $byAdmin,
            ]);

            return $locked;
        });
    }

    public function expire(LinkRequest $request): bool
    {
        return DB::transaction(function () use ($request) {
            $locked = LinkRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! $locked->isPending() || ! $locked->hasExpired()) {
                return false;
            }
            $this->setStatus($locked, LinkRequestStatus::Expired, null, 'link_expired');

            return true;
        });
    }

    /**
     * Bloquea la solicitud y revalida estado y caducidad antes de aplicar el cambio.
     * La caducidad se confirma dentro de la transacción y la excepción se lanza después,
     * para que el rollback no deshaga el registro de la caducidad.
     *
     * @param callable(LinkRequest): void $apply
     */
    private function transition(LinkRequest $request, callable $apply): LinkRequest
    {
        $result = DB::transaction(function () use ($request, $apply) {
            $locked = LinkRequest::query()->with(['requester', 'target', 'context'])->lockForUpdate()->findOrFail($request->id);
            if (! $locked->isPending()) {
                throw new LinkRequestException(__('La solicitud ya no está pendiente.'));
            }
            if ($locked->hasExpired()) {
                $this->setStatus($locked, LinkRequestStatus::Expired, null, 'link_expired');

                return $locked;
            }
            $apply($locked);

            return $locked;
        });

        if ($result->status === LinkRequestStatus::Expired) {
            throw new LinkRequestException(__('La solicitud ha caducado.'));
        }

        return $result;
    }

    private function assertFitsColumn(?string $text): void
    {
        if ($text !== null && mb_strlen($text) > self::MAX_TEXT_LENGTH) {
            throw new LinkRequestException(__('El texto no puede superar :max caracteres.', ['max' => self::MAX_TEXT_LENGTH]));
        }
    }

    private function assertEligible(LinkType $type, User $requester, User $target, ?User $context): void
    {
        $valid = $type->enabled()
            && $type->isRequestable()
            && $requester->id !== $target->id
            && $requester->can_login
            && $target->can_login
            && $type->canBeRequestedBy($requester)
            && $type->canBeAnsweredBy($target)
            && ($type->requiresContext() ? $context !== null && $type->canBeContext($context) : $context === null);

        if (! $valid) {
            throw new LinkRequestException(__('Esta vinculación no está permitida.'));
        }
    }

    private function assertNoConflict(LinkType $type, User $requester, User $target, ?User $context, bool $checkPending = true): void
    {
        if ($this->records->exists($type, $requester, $target, $context)) {
            throw new LinkRequestException(__('Los usuarios ya están vinculados.'));
        }
        if ($type === LinkType::WineryViticulturistOwn && $this->records->belongsToAnotherWinery($target, $requester)) {
            throw new LinkRequestException(__('Este viticultor ya está vinculado a otra bodega.'));
        }
        if (! $this->records->contextIsValid($type, $requester, $target, $context)) {
            throw new LinkRequestException(__('El contexto de la vinculación no es válido.'));
        }
        if ($checkPending && $this->hasBlockingRequest($type, $requester, $target)) {
            throw new LinkRequestException(__('Ya existe una solicitud pendiente o rechazada recientemente.'));
        }
    }

    private function hasBlockingRequest(LinkType $type, User $requester, User $target): bool
    {
        $pairs = LinkRequest::where('type', $type)->where('requester_id', $requester->id)->where('target_id', $target->id);

        return (clone $pairs)->pending()->exists()
            || (clone $pairs)->where('status', LinkRequestStatus::Rejected)
                ->where('responded_at', '>', now()->subDays((int) config('links.resend_cooldown_days')))
                ->exists();
    }

    /** @param array<string, mixed> $attributes */
    private function setStatus(LinkRequest $request, LinkRequestStatus $to, ?User $actor, string $event, array $attributes = []): void
    {
        $from = $request->status;
        $request->update(['status' => $to] + $attributes);
        $this->audit($request, $event, $actor, $from);
    }

    private function audit(LinkRequest $request, string $event, ?User $actor, ?LinkRequestStatus $from): void
    {
        AuditLog::create([
            'user_id' => $actor?->id,
            'auditable_type' => LinkRequest::class,
            'auditable_id' => $request->id,
            'event' => $event,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'url' => request()->fullUrl(),
            'old_values' => $from ? ['status' => $from->value] : null,
            'new_values' => ['status' => $request->status->value],
            'metadata' => [
                'type' => $request->type->value,
                'requester_id' => $request->requester_id,
                'target_id' => $request->target_id,
                'context_id' => $request->context_id,
                'revoked_by_admin' => $request->revoked_by_admin,
                'revoke_reason' => $request->revoke_reason,
            ],
        ]);
    }
}
