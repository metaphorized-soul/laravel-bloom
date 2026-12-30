<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Memory;

use SunnyNath\Bloom\Core\Contracts\CountingFilter;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterStatistics;

final readonly class CountingMemoryFilter extends MemoryFilter implements CountingFilter
{
    /** Requires independent proof of one outstanding typed insertion in this generation. */
    public function removeKnownPresent(mixed $value): void
    {
        $this->decrement($value);
    }

    public function countingStatistics(): CountingFilterStatistics
    {
        return $this->counterStats();
    }
}
