<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Redis;

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use Throwable;

/** Dedicated standalone client. Raw commands bypass both client prefix processors. */
final class RedisTransport
{
    private readonly bool $native;

    private readonly string $prefix;

    private bool $failed = false;

    public function __construct(private readonly object $client)
    {
        $this->native = is_a($client, 'Redis');
        if (! $this->native && ! is_a($client, 'Predis\\Client')) {
            throw new InvalidConfiguration('Expected a dedicated PhpRedis or Predis client.');
        }
        $this->prefix = $this->settings();
    }

    private static function predisError(bool $rejected, mixed $result): ?string
    {
        if (! $rejected) {
            return null;
        }
        if (! is_string($result)) {
            throw new StorageFailure('Invalid Predis error response.');
        }

        return $result;
    }

    private function settings(): string
    {
        $client = $this->client;
        if ($this->native) {
            if (! is_callable([$client, 'getMode']) || ! is_callable([$client, 'getOption']) ||
                ! defined('Redis::OPT_MAX_RETRIES') || $client->getMode() !== 0 ||
                $client->getOption(constant('Redis::OPT_SERIALIZER')) !== 0 ||
                (defined('Redis::OPT_COMPRESSION') && $client->getOption(constant('Redis::OPT_COMPRESSION')) !== 0) ||
                $client->getOption(constant('Redis::OPT_MAX_RETRIES')) !== 0) {
                throw new InvalidConfiguration('Use atomic PhpRedis with serialization, compression and retries disabled.');
            }
            if (! is_callable([$client, 'getPersistentID']) || is_string($client->getPersistentID())) {
                throw new InvalidConfiguration('Use a nonpersistent PhpRedis connection.');
            }
            $prefix = $client->getOption(constant('Redis::OPT_PREFIX')) ?? '';
        } else {
            if (! is_callable([$client, 'getConnection']) || ! is_callable([$client, 'getOptions']) ||
                ! is_string($version = constant('Predis\\Client::VERSION')) || ! str_starts_with($version, '2.') ||
                ! is_object($stream = $client->getConnection()) || ! is_callable([$stream, 'getParameters'])) {
                throw new InvalidConfiguration('Use a standalone Predis 2 stream connection.');
            }
            if (! is_object($params = $stream->getParameters()) || $stream::class !== 'Predis\\Connection\\StreamConnection' || ! empty($params->persistent)) {
                throw new InvalidConfiguration('Use a nonpersistent Predis connection.');
            }
            $options = $client->getOptions();
            $processor = is_object($options) && isset($options->prefix) ? $options->prefix : null;
            $prefix = $processor === null ? '' : (is_object($processor) && is_callable([$processor, 'getPrefix']) ? $processor->getPrefix() : false);
        }
        if (! is_string($prefix) || ! preg_match('/\A[A-Za-z0-9_.:-]{0,128}\z/', $prefix)) {
            throw new InvalidConfiguration('Unsupported Redis client prefix.');
        }

        return $prefix;
    }

    /** @param list<string> $command */
    private function send(array $command): mixed
    {
        $client = $this->client;
        if ($this->native && is_callable([$client, 'rawCommand']) && is_callable([$client, 'clearLastError']) && is_callable([$client, 'getLastError'])) {
            $client->clearLastError();
            $result = $client->rawCommand(...$command);
            $error = $client->getLastError();
        } elseif (! $this->native && is_callable([$client, 'executeRaw'])) {
            $rejected = false;
            $result = $client->executeRaw($command, $rejected);
            $error = self::predisError($rejected, $result);
        } else {
            throw new InvalidConfiguration('Missing Redis raw command support.');
        }
        if ($command[0] === 'EVALSHA' && is_string($error) && $error === 'NOSCRIPT No matching script. Please use EVAL.') {
            return null;
        }
        if (is_string($error)) {
            $reason = match (true) {
                str_contains($error, 'NOPERM') || str_contains($error, 'ACL') => 'Redis ACL denied access.',
                str_contains($error, 'WRONGTYPE') => 'Wrong Redis key type.',
                str_starts_with($error, 'READONLY') => 'Redis primary required.',
                str_starts_with($error, 'OOM') => 'Redis memory limit reached.',
                default => 'Redis command or script rejected.'
            };
            throw new StorageFailure($reason);
        }
        if ($error !== null || ! is_array($result)) {
            throw new StorageFailure('Redis rejected the command. Check ACL, key type, memory and scripting support.');
        }

        return $result;
    }

    /**
     * @param  non-empty-list<string>  $keys
     * @param  list<string>  $arguments
     * @return non-empty-list<string>
     */
    public function execute(string $script, array $keys, array $arguments): array
    {
        if ($this->failed) {
            throw new StorageFailure('Discard failed Redis connection and reconcile.');
        }
        try {
            if ($this->settings() !== $this->prefix) {
                throw new InvalidConfiguration('Redis prefix changed.');
            }
            $args = [(string) count($keys), ...array_map(fn (string $key) => $this->prefix.$key, $keys), ...$arguments];
            $reply = $this->send(['EVALSHA', sha1($script), ...$args]) ?? $this->send(['EVAL', $script, ...$args]);
            if (! is_array($reply) || ! array_is_list($reply) || ! $reply) {
                throw new StorageFailure('Invalid Redis reply.');
            }
            foreach ($reply as $part) {
                if (! is_string($part)) {
                    throw new StorageFailure('Invalid Redis response type.');
                }
            }
        } catch (InvalidConfiguration $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->failed = true;
            throw new StorageFailure($e instanceof StorageFailure ? $e->getMessage() : 'Redis execution failed. Outcome unknown, reconnect and reconcile.', 0, $e);
        }

        return $reply;
    }
}
