<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Redis;

use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;

final class RedisConnection
{
    private readonly RedisTransport $transport;

    private readonly string $script;

    public function __construct(object $client)
    {
        $this->transport = new RedisTransport($client);
        $file = __DIR__.'/bitmap.lua';
        $this->script = is_readable($file) && ($script = file_get_contents($file)) !== false ? $script : throw new StorageFailure('Missing Redis script.');
    }

    /**
     * @internal
     *
     * @return list<string>
     */
    public function run(RedisStoreOptions $options, string $operation, string $name = '', string $body = '', string $revision = '', string $data = '', string $next = '', string $bytes = ''): array
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        $reserve = 4194304 + 4 * strlen($bytes) + ($operation === 'stats' ? 3 * $options->maxFilterBytes : 0);
        if ($limit > 0 && $limit - memory_get_usage(true) < $reserve) {
            throw new MemoryLimitExceeded('Insufficient PHP memory for Redis transfer.');
        }
        $reply = $this->transport->execute($this->script, [$options->key()], [$operation, $name, $body, $revision, $data, $next, $bytes, (string) $options->maxFilters, $options->namespace]);
        $status = array_shift($reply);

        return match ($status) {
            'ok' => $reply,
            'missing' => throw new FilterNotFound,
            'stale' => throw new StaleFilterHandle,
            'limit' => throw new InvalidConfiguration('Redis filter quota exceeded.'),
            'conflict' => throw new LifecycleConflict,
            'corrupt' => throw new CorruptFilter('Damaged Redis metadata, catalogue, page or unexpected TTL.'),
            'primary' => throw new StorageFailure('Redis primary required.'),
            default => throw new StorageFailure('Unexpected Redis status.')
        };
    }
}
