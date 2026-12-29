<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Contracts;

interface BitStorage
{
    public function bitCount(): int;

    /** @param array<array-key,mixed> $positions */
    public function testAll(array $positions): bool;

    /** Return whether any zero became one.
     * @param  array<array-key,mixed>  $positions
     */
    public function setMany(array $positions): bool;

    public function occupiedBitCount(): int;
}
