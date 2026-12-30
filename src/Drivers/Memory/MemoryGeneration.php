<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Memory;

use SunnyNath\Bloom\Core\Algorithms\CountingBloomFilter;
use SunnyNath\Bloom\Core\Algorithms\ScalableBloomFilter;
use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Enums\Capability;
use SunnyNath\Bloom\Core\ValueObjects\FilterInfo;

/** @internal Owned by the registry for exactly one publication. */
final class MemoryGeneration
{
    public bool $replacing = false;

    public readonly FilterInfo $info;

    public StandardBloomFilter|ScalableBloomFilter|CountingBloomFilter|null $engine;

    public function __construct(StandardBloomFilter|ScalableBloomFilter|CountingBloomFilter $engine, public int $bytes)
    {
        $this->engine = $engine;
        $source = $engine->info();
        $this->info = new FilterInfo($source->name, $source->options, Capability::Clear, Capability::Delete, Capability::Rebuild, ...$source->capabilities);
    }
}
