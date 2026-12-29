<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Enums;

use SunnyNath\Bloom\Core\Exceptions\MembershipUnknown;

enum Membership
{
    case DefinitelyAbsent;
    case PossiblyPresent;
    case Unknown;

    public function mightContain(): bool
    {
        return match ($this) {
            self::DefinitelyAbsent => false,
            self::PossiblyPresent => true,
            self::Unknown => throw new MembershipUnknown('Membership is unknown. Consult the authoritative source.'),
        };
    }
}
