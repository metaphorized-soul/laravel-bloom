<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Contracts;

/** Only mutate the generation opened by this store. Reject stale or foreign handles. */
interface ConditionalLifecycle
{
    public function clearIfCurrent(Filter $filter): void;

    public function deleteIfCurrent(Filter $filter): void;
}
