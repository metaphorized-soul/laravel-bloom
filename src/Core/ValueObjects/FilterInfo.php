<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\ValueObjects;

use SunnyNath\Bloom\Core\Enums\Capability;

final readonly class FilterInfo
{
    /** @var list<Capability> */
    public array $capabilities;

    public function __construct(public FilterName $name, public FilterOptions $options, Capability ...$capabilities)
    {
        $unique = [];
        foreach ($capabilities as $capability) {
            $unique[$capability->name] = $capability;
        }
        $this->capabilities = array_values($unique);
    }

    public function supports(Capability $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }
}
