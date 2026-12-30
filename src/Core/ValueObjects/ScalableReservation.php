<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\ValueObjects;

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Storage\ScalableLayout;

final readonly class ScalableReservation
{
    public const CONTROL_BYTES = 4096;

    public int $capacity;

    public int $bitmapBytes;

    public int $layerCount;

    /** @internal
     * @param non-empty-list<FilterDimensions> $layers */
    public function __construct(public array $layers, public int $imageBytes, public int $ceiling, public string $stopReason)
    {
        $this->layerCount = count($layers);
        $this->bitmapBytes = $imageBytes - self::CONTROL_BYTES;
        $this->capacity = array_sum(array_map(static fn (FilterDimensions $d) => $d->options->capacity, $layers));
    }

    public static function plan(ScalableFilterOptions $options, int $maxFilterBytes): self
    {
        if ($maxFilterBytes < 1 || $maxFilterBytes > 33554432) {
            throw new InvalidConfiguration('Supply a supported store byte ceiling.');
        }

        return (new ScalableLayout($options, $maxFilterBytes))->reservation;
    }
}
