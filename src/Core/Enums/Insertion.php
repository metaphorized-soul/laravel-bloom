<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Enums;

enum Insertion
{
    case Changed;
    case Unchanged;
    case Unknown;
}
