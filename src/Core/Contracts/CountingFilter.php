<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Contracts;

use SunnyNath\Bloom\Core\ValueObjects\CountingFilterStatistics;

interface CountingFilter extends Filter
{
    /** Consume one independently confirmed outstanding insertion of this exact typed value
     * in this generation. Resolve ambiguous writes first. A false positive can destroy
     * retained membership even when every numerical decrement succeeds.
     */
    public function removeKnownPresent(mixed $value): void;

    public function countingStatistics(): CountingFilterStatistics;
}
