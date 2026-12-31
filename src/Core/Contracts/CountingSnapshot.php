<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Contracts;

use SunnyNath\Bloom\Core\ValueObjects\CountingFilterStatistics;

/** Metadata and statistics from the same published counting revision. */
interface CountingSnapshot extends PersistentCountingFilter
{
    /** @return array{array<string,int|string>,CountingFilterStatistics} */
    public function countingSnapshot(): array;
}
