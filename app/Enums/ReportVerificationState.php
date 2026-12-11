<?php

namespace App\Enums;

enum ReportVerificationState: string
{
    public function isCryptographic(): bool
    {
        return in_array($this, [self::Authenticated, self::SignatureOnly], true);
    }
    case Authenticated = 'authenticated';
    case SignatureOnly = 'signature_only';
    case Limited = 'limited';
    case Unverifiable = 'unverifiable';
    case Invalidated = 'invalidated';
}
