<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Contract;

use SunnyNath\Bloom\Core\Enums\Capability;
use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Redis\RedisStore;

final class RedisStoreContractTest extends FilterStoreContract
{
    protected function store(): RedisStore
    {
        require_once __DIR__.'/bootstrap.php';

        return redisStore();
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
