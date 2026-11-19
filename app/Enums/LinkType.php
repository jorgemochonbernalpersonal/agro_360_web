<?php

namespace App\Enums;

use App\Models\User;
use App\Models\WineryViticulturist;

enum LinkType: string
{
    public function enabled(): bool
    {
        return (bool) config("links.enabled.{$this->value}", false);
    }

    /**
     * El tipo C2 sigue gestionándose con WineryJoinRequest.
     */
    public function isRequestable(): bool
    {
        return $this !== self::WineryViticulturistSelf;
    }

    public function requiresContext(): bool
    {
        return in_array($this, [self::WineryViticulturistDo, self::WineryViticulturistPool], true);
    }

    public function canBeRequestedBy(User $user): bool
    {
        return match ($this) {
            self::SupervisorWinery, self::SupervisorViticulturist, self::WineryViticulturistDo => $user->isSupervisor(),
            self::WineryViticulturistOwn, self::WineryViticulturistPool => $user->hasWineryAccess(),
            self::ViticulturistViticulturist => $user->hasViticulturistAccess(),
            self::WineryViticulturistSelf => false,
        };
    }

    public function canBeAnsweredBy(User $user): bool
    {
        return match ($this) {
            self::SupervisorWinery, self::WineryViticulturistSelf => $user->hasWineryAccess(),
            default => $user->hasViticulturistAccess(),
        };
    }

    public function canBeContext(User $user): bool
    {
        return match ($this) {
            self::WineryViticulturistDo => $user->hasWineryAccess(),
            self::WineryViticulturistPool => $user->isSupervisor(),
            default => false,
        };
    }

    public function source(): ?string
    {
        return match ($this) {
            self::WineryViticulturistOwn => WineryViticulturist::SOURCE_OWN,
            self::WineryViticulturistSelf => WineryViticulturist::SOURCE_SELF,
            self::WineryViticulturistDo, self::WineryViticulturistPool => WineryViticulturist::SOURCE_SUPERVISOR,
            self::ViticulturistViticulturist => WineryViticulturist::SOURCE_VITICULTURIST,
            default => null,
        };
    }
    case SupervisorWinery = 'supervisor_winery';
    case SupervisorViticulturist = 'supervisor_viticulturist';
    case WineryViticulturistOwn = 'winery_viticulturist_own';
    case WineryViticulturistSelf = 'winery_viticulturist_self';
    case WineryViticulturistDo = 'winery_viticulturist_do';
    case WineryViticulturistPool = 'winery_viticulturist_pool';
    case ViticulturistViticulturist = 'viticulturist_viticulturist';
}
