<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Contracts;

interface ValueEncoder
{
    /** Stable, versioned identifier for the byte representation. */
    public function id(): string;

    /** @throws \InvalidArgumentException for unsupported input */
    public function encode(mixed $value): string;
}
