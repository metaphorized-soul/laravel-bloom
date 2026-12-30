<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Contracts;

use SunnyNath\Bloom\Core\Enums\Insertion;

interface PersistentCountingFilter extends CountingFilter
{
    public function operationId(?string $id = null): string;

    public function addOnce(mixed $value, string $operation): Insertion;

    /** Requires an independently authorized outstanding occurrence, even on first submission. */
    public function removeKnownPresentOnce(mixed $value, string $operation): void;

    /** @return array<string,int|string> */
    public function persistence(): array;
}
