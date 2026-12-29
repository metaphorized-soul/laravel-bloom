<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\ValueObjects;

use SunnyNath\Bloom\Core\Exceptions\InvalidFilterName;

final readonly class FilterName
{
    public string $value;

    public function __construct(mixed $value)
    {
        if (! is_string($value) || preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}\z/', $value) !== 1) {
            throw new InvalidFilterName('Use 1–64 ASCII letters, digits, underscores or hyphens, starting with a letter or digit.');
        }
        $this->value = $value;
    }
}
