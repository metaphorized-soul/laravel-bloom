<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Contract;

use SunnyNath\Bloom\Core\Enums\Capability;
use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;

final class FileStoreContractTest extends FilterStoreContract
{
    protected function store(): FileStore
    {
        return new FileStore(new FileStoreOptions(dirname(__DIR__, 2).'/.build/contracts', bin2hex(random_bytes(8))));
    }

    public function test_replacement_during_clear_preparation(): void
    {
        $s = $this->store();
        $n = new FilterName('prepared');
        $handle = $s->create($n);
        $generation = (new \ReflectionProperty($handle, 'generation'))->getValue($handle);
        $barrier = (static function () use ($s, $n): \Generator {
            $s->clear($n);
            $s->open($n)->add('winner');
            yield from [];
        })();
        try {
            (new \ReflectionMethod($s, 'build'))->invoke($s, $n, $barrier, $generation);
            self::fail('Stale publication succeeded');
        } catch (StaleFilterHandle) {
            self::assertTrue($s->open($n)->mightContain('winner'));
        }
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
