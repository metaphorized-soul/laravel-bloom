<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Redis;

use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Enums\Capability;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\Storage\BinaryBitSet;
use SunnyNath\Bloom\Core\ValueObjects\FilterInfo;
use SunnyNath\Bloom\Core\ValueObjects\FilterStatistics;

final readonly class RedisFilter implements Filter
{
    /** @internal */
    public function __construct(private RedisConnection $connection, private RedisStoreOptions $options, private RedisManifest $original) {}

    public function info(): FilterInfo
    {
        $h = $this->original;
        $this->connection->run($this->options, 'info', $h->name->value, $h->body);

        return new FilterInfo($h->name, $h->dimensions->options, Capability::Clear, Capability::Delete, Capability::Rebuild);
    }

    public function statistics(): FilterStatistics
    {
        $h = $this->original;
        $reply = $this->connection->run($this->options, 'stats', $h->name->value, $h->body);
        $set = BinaryBitSet::fromBytes($h->dimensions->bitCount, $reply[0] ?? '', $this->options->maxFilterBytes);

        return new FilterStatistics($h->dimensions, $set->occupiedBitCount(), 'typed-v1');
    }

    /** @param list<mixed> $values
     * @return ($write is true ? list<Insertion> : list<Membership>)
     */
    private function block(array $values, bool $write): array
    {
        $h = $this->original;
        $encoder = new TypedValueEncoder;
        $generator = new IndexedHashGenerator;
        $data = '';
        foreach ($values as $value) {
            $data .= pack('N*', ...$generator->indexes($encoder->encode($value), $h->dimensions));
        }
        $reply = $this->connection->run($this->options, $write ? 'add' : 'check', $h->name->value, $h->body, $write ? RedisManifest::nonce() : '', $data);
        $flags = $reply[0] ?? '';
        if (strlen($flags) !== count($values) || strspn($flags, '01') !== strlen($flags)) {
            throw new StorageFailure('Unexpected Redis batch result.');
        }
        $result = [];
        foreach (str_split($flags) as $flag) {
            $result[] = $write ? ($flag === '1' ? Insertion::Changed : Insertion::Unchanged) : ($flag === '1' ? Membership::PossiblyPresent : Membership::DefinitelyAbsent);
        }

        return $result;
    }

    public function add(mixed $value): Insertion
    {
        return $this->block([$value], true)[0];
    }

    public function check(mixed $value): Membership
    {
        return $this->block([$value], false)[0];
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
        $size = min($this->options->batchSize, intdiv(2048, $this->original->dimensions->hashCount));
        $buffer = $results = [];
        foreach ($values as $value) {
            if (! is_int($value) && ! is_string($value)) {
                if ($write && $buffer) {
                    $this->block($buffer, true);
                }
                throw new \InvalidArgumentException('Expected an integer or string.');
            }
            $buffer[] = $value;
            if (count($buffer) === $size) {
                array_push($results, ...$this->block($buffer, $write));
                $buffer = [];
            }
        }
        if ($buffer) {
            array_push($results, ...$this->block($buffer, $write));
        } else {
            $this->info();
        }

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
    public function originalFor(RedisConnection $owner): RedisManifest
    {
        if ($this->connection !== $owner) {
            throw new StaleFilterHandle;
        }

        return $this->original;
    }
}
