<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\RedisBloom;

use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedCapability;
use SunnyNath\Bloom\Drivers\Redis\RedisTransport;

/** @internal */
final readonly class NativeConnection
{
    private RedisTransport $transport;

    private string $script;

    public function __construct(object $client, public RedisBloomStoreOptions $options)
    {
        $this->transport = new RedisTransport($client);
        $file = __DIR__.'/native.lua';
        $this->script = is_readable($file) && ($lua = file_get_contents($file)) !== false ? $lua : throw new StorageFailure('Native script missing.');
        $this->run('probe');
    }

    /** @param list<string> $items
     * @return list<string>
     */
    public function run(string $op, string $name = '', string $expected = '', string $revision = '', string $next = '', array $items = []): array
    {
        $memory = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($memory > 0 && $memory - memory_get_usage(true) < 4194304) {
            throw new MemoryLimitExceeded('Insufficient native batch headroom.');
        }
        $cat = $this->options->root;
        $base = $cat.':'.$name;
        $keys = [$cat, $base.':a', $base.':b', $base.':stage', $base.':lease'];
        $destination = $base.':data:'.(explode('|', $next)[3] ?? '');
        $nonce = bin2hex(random_bytes(16));
        do {
            $payload = $base.':data:'.(explode('|', $expected)[3] ?? '');
            $reply = $this->transport->execute($this->script, [...$keys, $payload, $destination], [$op, $name, $expected, $revision, $next, $nonce, (string) $this->options->maxFilters, ...$items]);
            if ($reply[0] !== 'resolve') {
                break;
            }
            if ($expected !== '' || ! isset($reply[1]) || ! preg_match('/^[a-f0-9]{32}$/D', explode('|', $reply[1])[3] ?? '')) {
                throw new CorruptFilter('Invalid native resolution.');
            }
            $expected = $reply[1];
        } while (true);

        return match (array_shift($reply)) {
            'ok' => $reply,
            'unsupported' => throw new UnsupportedCapability('RedisBloom requires BF.RESERVE, BF.INSERT, BF.MEXISTS and BF.INFO.'),
            'denied' => throw new StorageFailure('Redis ACL denied native script commands.'),
            'primary' => throw new StorageFailure('Native filter requires a primary.'),
            'missing' => throw new FilterNotFound,
            'stale' => throw new StaleFilterHandle,
            'conflict' => throw new LifecycleConflict,
            'corrupt' => throw new CorruptFilter('Missing or invalid native storage, ownership or TTL.'),
            'limit' => throw new InvalidConfiguration('Native filter quota exceeded.'),
            'full' => throw new NativeCapacityExceeded('Native filter full. Earlier items may have committed.'),
            default => throw new StorageFailure('Native operation failed or incomplete. Earlier items may have committed. Reconnect and reconcile before retrying.'),
        };
    }

    /** @param iterable<mixed> $values
     * @return \Generator<int, list<string>>
     */
    public function blocks(iterable $values): \Generator
    {
        $encoder = new TypedValueEncoder;
        $buffer = [];
        $bytes = 0;
        foreach ($values as $value) {
            if ((! is_int($value) && ! is_string($value)) || (is_string($value) && strlen($value) > 65531)) {
                if ($buffer) {
                    yield $buffer;
                }
                throw new \InvalidArgumentException('Expected integer or string up to 65531 bytes.');
            }
            $frame = $encoder->encode($value);
            if ($bytes + strlen($frame) > 262144) {
                yield $buffer;
                $buffer = [];
                $bytes = 0;
            }
            $buffer[] = $frame;
            $bytes += strlen($frame);
            if (count($buffer) === $this->options->batchSize) {
                yield $buffer;
                $buffer = [];
                $bytes = 0;
            }
        }
        if ($buffer) {
            yield $buffer;
        }
    }

    /** @param list<string> $items */
    public function flags(string $op, RedisBloomInfo $head, array $items, string $candidate = ''): string
    {
        $reply = $this->run($op, $head->name->value, $head->body(), $candidate === '' ? '' : $head->revision, $candidate, $items);
        if (count($reply) !== 1 || strlen($reply[0]) !== count($items) || strspn($reply[0], '01') !== count($items)) {
            throw new StorageFailure('Invalid native batch response.');
        }

        return $reply[0];
    }
}
