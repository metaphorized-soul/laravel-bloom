<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedStorageFormat;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\File\Disk;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Drivers\File\Manifest;
use SunnyNath\Bloom\Drivers\File\Pages;

final class FileStoreTest extends TestCase
{
    private string $root;

    private FileStore $store;

    private FilterName $name;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2).'/.build/files/'.bin2hex(random_bytes(8));
        $this->store = new FileStore(new FileStoreOptions($this->root, 'fixtures'));
        $this->name = new FilterName('users');
    }

    public function test_paths_and_budgets(): void
    {
        foreach (['', '.', "bad\0name", 'php://memory', 'file:///tmp', '//server/share', 'relative/path', $this->root.'/../escape', 'C:relative'] as $path) {
            try {
                new FileStoreOptions($path);
                self::fail();
            } catch (InvalidConfiguration $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        foreach ([['namespace' => ''], ['tenant' => '..'], ['batchSize' => 0], ['maxFilters' => -1], ['lockTimeoutMs' => '3'], ['maxFilterBytes' => PHP_INT_MAX]] as $args) {
            try {
                new FileStoreOptions($this->root, ...$args);
                self::fail();
            } catch (InvalidConfiguration $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        $small = new FileStore(new FileStoreOptions($this->root, maxFilterBytes: 2, maxFilters: 1));
        try {
            $small->create($this->name);
            self::fail();
        } catch (InvalidConfiguration) {
            self::assertSame([], $small->names());
        }
        $small->create($this->name, new FilterOptions(['capacity' => 1]));
        $this->expectException(InvalidConfiguration::class);
        $small->create(new FilterName('second'), new FilterOptions(['capacity' => 1]));
    }

    public function test_names_scopes_and_reentrancy(): void
    {
        $names = ['users', 'Users', 'USERS', '0', '1', '01', '001', 'CON', 'NUL', 'COM1', 'LPT1'];
        foreach ($names as $name) {
            $this->store->create(new FilterName($name));
        }
        sort($names, SORT_STRING);
        self::assertSame($names, array_map(static fn (FilterName $n) => $n->value, $this->store->names()));
        self::assertSame([], (new FileStore(new FileStoreOptions($this->root, 'fixtures', 'a')))->names());
        $f = $this->store->open($this->name);
        $f->add('prior');
        try {
            $this->store->rebuild($this->name, (function () use ($f) {
                yield 1;
                $this->store->open(new FilterName('0'))->add(8);
                $f->add('prior');
            })());
            self::fail();
        } catch (LifecycleConflict) {
            self::assertTrue($f->mightContain('prior'));
        }
        try {
            $this->store->rebuild($this->name, (static function () {
                yield 8;
                throw new \DomainException;
            })());
            self::fail();
        } catch (\DomainException) {
            self::assertTrue($f->mightContain('prior'));
        }
        $this->store->clear($this->name);
        $this->expectException(StaleFilterHandle::class);
        $f->checkMany([]);
    }

    public function test_corruption_and_missing_files(): void
    {
        $store = $this->store;
        $name = $this->name;
        $f = $store->create($name, new FilterOptions(['capacity' => 1]));
        $f->add(1);
        $folder = (new Disk($store->options))->folder($name);
        $path = $folder.'/head';
        $head = file_get_contents($path) ?: '';
        $bytes = file_get_contents($folder.'/0') ?: '';
        self::assertNotEmpty($head);
        self::assertNotEmpty($bytes);
        $body = substr($head, 0, -32);
        $fields = [232 => "\x02", 233 => pack('J', 0), 241 => pack('E', 1.0), 249 => pack('N', 0), 253 => "\0", 254 => pack('N', 3), 258 => "\x02"];
        foreach ([0, 7, 8, 17, 26, 41, 56, 72, 136, 200, 259] as $i) {
            $fields[$i] = $body[$i] ^ "\x01";
        }
        foreach ($fields as $offset => $replacement) {
            $bad = substr_replace($body, $replacement, $offset, strlen($replacement));
            self::assertNotSame($body, $bad);
            file_put_contents($path, $bad.hash('sha256', $bad, true));
            try {
                if ($offset === 259) {
                    $store->verify($name);
                } else {
                    $store->getOrCreate($name);
                }
                self::fail("offset $offset");
            } catch (StorageFailure $error) {
                if ($offset < 72) {
                    self::assertInstanceOf(UnsupportedStorageFormat::class, $error);
                } else {
                    self::assertNotSame('', $error->getMessage());
                }
            }
        }
        foreach (['', substr($head, 0, -1), $head.'x', substr($head, 0, -1).(substr($head, -1) ^ "\x01")] as $bad) {
            file_put_contents($path, $bad);
            try {
                $store->exists($name);
                self::fail();
            } catch (StorageFailure $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
        file_put_contents($path, $head);
        foreach (['', substr($bytes, 0, -1), $bytes.'x', (substr($bytes, 0, 1) ^ "\x01").substr($bytes, 1), substr($bytes, 0, -2)."\0\0"] as $bad) {
            file_put_contents($folder.'/0', $bad);
            try {
                $f->check(1);
                self::fail();
            } catch (StorageFailure $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
        $bytes = substr($bytes, 0, -1)."\x01";
        file_put_contents($folder.'/0', $bytes);
        $body = substr($body, 0, -32).hash('sha256', substr($bytes, 0, 16).pack('N', 0).substr($bytes, -2), true);
        file_put_contents($path, $body.hash('sha256', $body, true));
        try {
            $store->verify($name);
            self::fail();
        } catch (StorageFailure $error) {
            self::assertNotSame('', $error->getMessage());
        }
        unlink($folder.'/0');
        try {
            $store->names();
            self::fail();
        } catch (StorageFailure $error) {
            self::assertNotSame('', $error->getMessage());
        }
        unlink($path);
        $this->expectException(StorageFailure::class);
        $store->getOrCreate($name);
    }

    public function test_stage_and_non_directory(): void
    {
        $disk = new Disk($this->store->options);
        self::assertSame([], $this->store->names());
        mkdir($disk->dir.'/stage');
        file_put_contents($disk->dir.'/stage/pending', 'partial');
        $this->store->create($this->name);
        self::assertDirectoryDoesNotExist($disk->dir.'/stage');
        file_put_contents($disk->folder(new FilterName('invalid')), 'x');
        $this->expectException(StorageFailure::class);
        $this->store->names();
    }

    public function test_frozen_generations(): void
    {
        /** @var list<array{name:string,source:int,count:int,occupied:int,head:string,data:string}> $cases */
        $cases = json_decode(file_get_contents(__DIR__.'/../Fixtures/file-v1.json') ?: '', true, flags: JSON_THROW_ON_ERROR);
        /** @var array{cases:list<array{capacity:int,target:float,rows:list<array{kind:string,value:string}>}>} $source */
        $source = json_decode(file_get_contents(__DIR__.'/../Fixtures/binary-v1.json') ?: '', true, flags: JSON_THROW_ON_ERROR);
        $disk = new Disk($this->store->options);
        self::assertSame([], $this->store->names());
        foreach ($cases as $case) {
            $name = new FilterName($case['name']);
            $folder = $disk->folder($name);
            mkdir($folder);
            file_put_contents($folder.'/head', hex2bin($case['head']));
            file_put_contents($folder.'/0', hex2bin($case['data']));
            $f = $this->store->open($name);
            $c = $source['cases'][$case['source']];
            $direct = StandardBloomFilter::create($name, new FilterOptions(['capacity' => $c['capacity'], 'error_rate' => $c['target']]));
            foreach (array_slice($c['rows'], 0, $case['count']) as $row) {
                $v = $row['kind'] === 'int' ? (int) $row['value'] : hex2bin($row['value']);
                $direct->add($v);
                self::assertTrue($f->mightContain($v));
            }
            self::assertSame($case['occupied'], $f->statistics()->occupiedBitCount);
            self::assertSame(bin2hex($direct->snapshot()), substr($case['data'], -2 * strlen($direct->snapshot())));
        }
    }

    public function test_partial_and_mixed_pages(): void
    {
        /** @var list<array{name:string,bank:int,bits:int,positions:list<int>,offsets:list<int>,head:string,data:string}> $cases */
        $cases = json_decode(file_get_contents(__DIR__.'/../Fixtures/file-pages-v1.json') ?: '', true, flags: JSON_THROW_ON_ERROR);
        $disk = new Disk($this->store->options);
        self::assertSame([], $this->store->names());
        foreach ($cases as $case) {
            $name = new FilterName($case['name']);
            $dir = $disk->folder($name);
            mkdir($dir);
            file_put_contents($dir.'/head', hex2bin($case['head']));
            $path = $dir.'/'.$case['bank'];
            file_put_contents($path, hex2bin($case['data']));
            $this->store->verify($name);
            $f = $this->store->open($name);
            self::assertSame(count($case['positions']), $f->statistics()->occupiedBitCount);
            $m = Manifest::load($disk, $dir);
            foreach ($case['offsets'] as $i => $expected) {
                $len = min(4096, $m->dimensions->byteCount - 4096 * $i);
                self::assertSame($expected, 16 + 8192 * $i + ord($m->table[$i * 33]) * $len);
            }
            $last = $m->count() - 1;
            $prefix = substr($case['data'], 0, 2 * (16 + 8192 * $last));
            foreach ([2, 3] as $delta) {
                $before = ord($m->table[33 * $last]);
                $disk->locked(true, static function () use ($disk, $m, $case, $delta) {
                    Pages::run($disk, $m, true, static function (Pages $pages) use ($case, $delta) {
                        self::assertTrue($pages->testAll($case['positions']));
                        self::assertFalse($pages->testAll([1]));
                        self::assertTrue($pages->setMany([$case['bits'] - $delta]));
                    });
                });
                $m = Manifest::load($disk, $dir);
                self::assertSame(1 - $before, ord($m->table[$last * 33]));
                self::assertSame($prefix, substr(bin2hex(file_get_contents($path) ?: ''), 0, strlen($prefix)));
                $this->store->verify($name);
                self::assertSame(count($case['positions']) + $delta - 1, $f->statistics()->occupiedBitCount);
            }
        }
    }

    public function test_required_page_is_checked_even_after_zero(): void
    {
        $s = $this->store;
        $n = $this->name;
        $f = $s->create($n);
        $disk = new Disk($s->options);
        $dir = $disk->folder($n);
        $m = Manifest::load($disk, $dir);
        self::assertInstanceOf(FilterDimensions::class, $m->dimensions);
        $hash = new IndexedHashGenerator;
        $encode = new TypedValueEncoder;
        $pages = static fn (int $v) => array_map(static fn (int $p) => intdiv($p, 32768), $hash->indexes($encode->encode($v), $m->dimensions));
        $required = $pages(0);
        $page = $required[1];
        self::assertNotSame($required[0], $page);
        $other = 1;
        while (in_array($page, $pages($other), true)) {
            $other++;
        }
        file_put_contents($dir.'/pending', 'partial');
        file_put_contents($dir.'/1', 'partial');
        $s->verify($n);
        $data = file_get_contents($dir.'/0') ?: '';
        $data[16 + 8192 * $page] = "\x80";
        file_put_contents($dir.'/0', $data);
        self::assertTrue($s->exists($n));
        self::assertFalse($s->getOrCreate($n)->mightContain($other));
        foreach ([fn () => $s->open($n)->check(0), fn () => $f->check(0), fn () => $f->add(0), fn () => $s->verify($n), fn () => $s->names(), fn () => $f->statistics()] as $action) {
            try {
                $action();
                self::fail('Corrupt page accepted');
            } catch (CorruptFilter $e) {
                self::assertStringContainsString('checksum', $e->getMessage());
            }
        }
        self::assertSame($data, file_get_contents($dir.'/0'));
    }

    public function test_unexpected_stage_files_are_preserved(): void
    {
        $disk = new Disk($this->store->options);
        $this->store->names();
        $stage = $disk->dir.'/stage';
        mkdir($stage);
        file_put_contents($stage.'/head', 'sentinel');
        file_put_contents($stage.'/other', 'foreign');
        try {
            $this->store->create($this->name);
            self::fail();
        } catch (StorageFailure) {
            self::assertSame('sentinel', file_get_contents($stage.'/head'));
            unlink($stage.'/other');
            try {
                $this->store->create($this->name);
                self::fail('Foreign stage removed');
            } catch (StorageFailure) {
                self::assertSame('sentinel', file_get_contents($stage.'/head'));
            }
        }
    }
}
