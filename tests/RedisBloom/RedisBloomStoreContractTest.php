<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Contract;

use SunnyNath\Bloom\Core\Enums\Capability;
use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;

final class RedisBloomStoreContractTest extends FilterStoreContract
{
    protected function store(): RedisBloomStore
    {
        require_once __DIR__.'/../Redis/bootstrap.php';

        return new RedisBloomStore(redisClient(), new RedisBloomStoreOptions(bin2hex(random_bytes(8))));
    }

    public function test_lifecycle(): void
    {
        $s = $this->store();
        $n = new FilterName('demo');
        foreach (['clear', 'delete', 'rebuild'] as $operation) {
            try {
                match ($operation) {
                    'clear' => $s->clear($n),
                    'delete' => $s->delete($n),
                    'rebuild' => $s->rebuild($n, [])
                };
                self::fail('Missing filter accepted');
            } catch (FilterNotFound) {
                self::assertFalse($s->exists($n));
            }
        }
        $f = $s->create($n);
        self::assertSame([Capability::Clear, Capability::Delete, Capability::Rebuild], $f->info()->capabilities);
        self::assertFalse($f->info()->supports(Capability::Remove));
        $s->clear($n);
        $this->expectException(StaleFilterHandle::class);
        $f->check('x');
    }
}
