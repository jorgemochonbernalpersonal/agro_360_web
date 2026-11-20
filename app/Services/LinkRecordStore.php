<?php

namespace App\Services;

use App\Enums\LinkType;
use App\Models\LinkRequest;
use App\Models\SupervisorViticulturist;
use App\Models\SupervisorWinery;
use App\Models\User;
use App\Models\WineryViticulturist;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Lee y escribe las filas de las tres tablas de vínculo.
 * Solo LinkRequestService la utiliza al aceptar o revocar una solicitud.
 */
class LinkRecordStore
{
    public function exists(LinkType $type, User $requester, User $target, ?User $context): bool
    {
        return match ($type) {
            LinkType::SupervisorWinery => SupervisorWinery::where('supervisor_id', $requester->id)->where('winery_id', $target->id)->exists(),
            LinkType::SupervisorViticulturist => SupervisorViticulturist::where('supervisor_id', $requester->id)->where('viticulturist_id', $target->id)->exists(),
            LinkType::WineryViticulturistOwn, LinkType::WineryViticulturistPool => $this->wineryLink($requester->id, $target->id),
            LinkType::WineryViticulturistDo => $this->wineryLink($context?->id, $target->id),
            LinkType::WineryViticulturistSelf => $this->wineryLink($target->id, $requester->id),
            LinkType::ViticulturistViticulturist => WineryViticulturist::whereNull('winery_id')
                ->where('viticulturist_id', $target->id)
                ->where('parent_viticulturist_id', $requester->id)
                ->exists(),
        };
    }

    /**
     * Misma regla que la web para C1: cuenta cualquier vínculo con otra bodega, sea cual sea su origen.
     * Las filas sin bodega (winery_id NULL) no cuentan.
     */
    public function belongsToAnotherWinery(User $viticulturist, User $winery): bool
    {
        return WineryViticulturist::where('viticulturist_id', $viticulturist->id)
            ->whereNotNull('winery_id')
            ->where('winery_id', '!=', $winery->id)
            ->exists();
    }

    /**
     * C3 y C4: el viticultor debe estar en el pool de la D.O. y la bodega debe estar supervisada por ella.
     */
    public function contextIsValid(LinkType $type, User $requester, User $target, ?User $context): bool
    {
        [$supervisor, $winery] = match ($type) {
            LinkType::WineryViticulturistDo => [$requester, $context],
            LinkType::WineryViticulturistPool => [$context, $requester],
            default => [null, null],
        };

        if (! $type->requiresContext()) {
            return true;
        }

        return $supervisor !== null && $winery !== null
            && SupervisorWinery::where('supervisor_id', $supervisor->id)->where('winery_id', $winery->id)->exists()
            && SupervisorViticulturist::where('supervisor_id', $supervisor->id)->where('viticulturist_id', $target->id)->exists();
    }

    public function create(LinkRequest $request): Model
    {
        $base = ['assigned_by' => $request->requester_id, 'link_request_id' => $request->id];

        return match ($request->type) {
            LinkType::SupervisorWinery => SupervisorWinery::create($base + [
                'supervisor_id' => $request->requester_id,
                'winery_id' => $request->target_id,
            ]),
            LinkType::SupervisorViticulturist => SupervisorViticulturist::create($base + [
                'supervisor_id' => $request->requester_id,
                'viticulturist_id' => $request->target_id,
                'notebook_access' => false,
            ]),
            LinkType::WineryViticulturistOwn => $this->createWineryLink($request, $base, $request->requester_id),
            LinkType::WineryViticulturistPool => $this->createWineryLink($request, $base + ['supervisor_id' => $request->context_id], $request->requester_id),
            LinkType::WineryViticulturistDo => $this->createWineryLink($request, $base + ['supervisor_id' => $request->requester_id], $request->context_id),
            LinkType::ViticulturistViticulturist => $this->createWineryLink($request, $base + ['parent_viticulturist_id' => $request->requester_id], null),
            LinkType::WineryViticulturistSelf => throw new LogicException('C2 se gestiona con WineryJoinRequest.'),
        };
    }

    /**
     * Elimina por modelo (no en bloque) para conservar los efectos de los eventos del modelo.
     */
    public function deleteFor(LinkRequest $request): void
    {
        $records = match ($request->type) {
            LinkType::SupervisorWinery => SupervisorWinery::where('link_request_id', $request->id)->get(),
            LinkType::SupervisorViticulturist => SupervisorViticulturist::where('link_request_id', $request->id)->get(),
            default => WineryViticulturist::where('link_request_id', $request->id)->get(),
        };

        $records->each->delete();
    }

    private function wineryLink(?int $wineryId, int $viticulturistId): bool
    {
        return $wineryId !== null
            && WineryViticulturist::where('winery_id', $wineryId)->where('viticulturist_id', $viticulturistId)->exists();
    }

    /** @param array<string, mixed> $attributes */
    private function createWineryLink(LinkRequest $request, array $attributes, ?int $wineryId): WineryViticulturist
    {
        return WineryViticulturist::create($attributes + [
            'winery_id' => $wineryId,
            'viticulturist_id' => $request->target_id,
            'source' => $request->type->source(),
            'notebook_access' => false,
        ]);
    }
}
