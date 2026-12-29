<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Enums;

enum Capability
{
    case Clear;
    case Delete;
    case Rebuild;
    case Remove;
}
