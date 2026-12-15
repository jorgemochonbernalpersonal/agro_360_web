<?php

namespace App\Services\InventoryAudit;

enum Certainty: string
{
    case Confirmed = 'confirmed';
    case Probable = 'probable';
    case Unverifiable = 'unverifiable';
}
