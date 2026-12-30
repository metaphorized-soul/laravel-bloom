<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\RedisBloom;

use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Enums\Capability;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\FilterInfo;

final readonly class RedisBloomFilter implements Filter
{
    /** @internal */
    public function __construct(private NativeConnection $connection, private RedisBloomInfo $original) {}

    public function nativeInfo(): RedisBloomInfo
    {
        $h = $this->original;

        return RedisBloomInfo::parse($h->name, $this->connection->run('open', $h->name->value, $h->body()));
    }

    public function info(): FilterInfo
    {
        $h = $this->nativeInfo();

        return new FilterInfo($h->name, $h->requested, Capability::Clear, Capability::Delete, Capability::Rebuild);
    }

    /** @param list<string> $values
     * @return ($write is true ? list<Insertion> : list<Membership>)
     */
    private function block(array $values, bool $write): array
    {
        $flags = $this->connection->flags($write ? 'add' : 'check', $this->original, $values);
        $result = [];
        foreach (str_split($flags) as $flag) {
            $result[] = $write ? ($flag === '1' ? Insertion::Changed : Insertion::Unchanged) : ($flag === '1' ? Membership::PossiblyPresent : Membership::DefinitelyAbsent);
        }

        return $result;
    }

    public function add(mixed $value): Insertion
    {
        return $this->block($this->connection->blocks([$value])->current(), true)[0];
    }

    public function check(mixed $value): Membership
    {
        return $this->block($this->connection->blocks([$value])->current(), false)[0];
    }

    public function mightContain(mixed $value): bool
    {
        return $this->check($value)->mightContain();
    }

    /** @param iterable<mixed> $values
     * @return ($write is true ? list<Insertion> : list<Membership>)
     */
    private function batch(iterable $values, bool $write): array
    {
        $this->info();
        $results = [];
        foreach ($this->connection->blocks($values) as $block) {
            array_push($results, ...$this->block($block, $write));
        }
        $this->info();

        return $results;
    }

    public function addMany(iterable $values): array
    {
        return $this->batch($values, true);
    }

    public function checkMany(iterable $values): array
    {
        return $this->batch($values, false);
    }

    public function mightContainMany(iterable $values): array
    {
        return array_map(static fn (Membership $m) => $m->mightContain(), $this->checkMany($values));
    }

    /** @internal */
    public function originalFor(NativeConnection $owner): RedisBloomInfo
    {
        if ($this->connection !== $owner) {
            throw new StaleFilterHandle;
        }

        return $this->original;
    }
}
