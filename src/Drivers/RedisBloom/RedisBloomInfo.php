<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\RedisBloom;

use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

final readonly class RedisBloomInfo
{
    private function __construct(public FilterName $name, public FilterOptions $requested, public string $generation, public string $revision, public int $expansion, public int $capacity, public int $bytes, public int $subfilters, public int $items) {}

    public function body(): string
    {
        return self::descriptor($this->name, $this->requested, $this->expansion, $this->generation);
    }

    public static function descriptor(FilterName $name, FilterOptions $options, int $growth, string $id): string
    {
        return implode('|', [RedisBloomStore::FORMAT, 'typed-v1', $name->value, $id, $options->capacity, sprintf('%.17H', $options->errorRate), $growth]);
    }

    /** @param list<string> $reply */
    public static function parse(FilterName $name, array $reply): self
    {
        $p = explode('|', $reply[0] ?? '');
        if (count($p) !== 7 || count($reply) !== 6 || ! preg_match('/^[a-f0-9]{32}$/D', $p[3]) || ! preg_match('/^[a-f0-9]{32}$/D', $reply[1])) {
            throw new CorruptFilter('Invalid native generation.');
        }
        foreach (array_slice($reply, 2) as $number) {
            if ((string) (int) $number !== $number || (int) $number < 0) {
                throw new CorruptFilter('Invalid native counters.');
            }
        }
        $requested = new FilterOptions(['capacity' => (int) $p[4], 'error_rate' => (float) $p[5]]);
        $info = new self($name, $requested, $p[3], $reply[1], (int) $p[6], (int) $reply[2], (int) $reply[3], (int) $reply[4], (int) $reply[5]);
        if ($info->body() !== $reply[0] || $info->capacity < $requested->capacity || $info->bytes === 0 || $info->subfilters === 0) {
            throw new CorruptFilter('Native filter identity mismatch.');
        }

        return $info;
    }
}
