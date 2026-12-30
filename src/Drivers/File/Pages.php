<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

use SunnyNath\Bloom\Core\Contracts\BitStorage;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Storage\BinaryBitSet;
use SunnyNath\Bloom\Core\Storage\CountingLayout;
use SunnyNath\Bloom\Core\Storage\ScalableLayout;

/** @internal One locked transaction. */
final class Pages implements BitStorage
{
    /** @var array<int,string> */
    private array $cache = [];

    /** @var array<int,true> */
    private array $dirty = [];

    /** @param resource $stream */
    private function __construct(private readonly Manifest $head, private $stream) {}

    /** @template T
     * @param  callable(self):T  $action
     * @return T
     */
    public static function run(Disk $disk, Manifest $head, bool $write, callable $action): mixed
    {
        $folder = $disk->folder($head->name);
        $h = Disk::open($folder.'/'.$head->bank, $write ? 'r+b' : 'rb');
        try {
            if (Disk::read($h, 16) !== $head->generation) {
                throw new CorruptFilter('Mismatched data generation.');
            }
            $pages = new self($head, $h);
            if (($head->dimensions instanceof ScalableLayout || $head->dimensions instanceof CountingLayout)) {
                $head->dimensions->stats($pages->read([0])[0]);
            }
            $result = $action($pages);
            if ($write) {
                $pages->save();
            }
        } finally {
            Disk::ok(fclose($h));
        }
        if ($write && ($pages->dirty || ! $head->dimensions instanceof CountingLayout)) {
            $head->publish($disk, $folder);
        }

        return $result;
    }

    public static function build(Manifest $m, string $folder, string $bytes): void
    {
        $path = $folder.'/'.$m->bank;
        Disk::remove($path);
        $h = Disk::open($path, 'x+b');
        try {
            Disk::write($h, $m->generation);
            for ($i = 0; $i < $m->count(); $i++) {
                $chunk = substr($bytes, $i * Manifest::PAGE, Manifest::PAGE);
                $m->table .= "\0".self::digest($m, $i, $chunk);
                Disk::write($h, $chunk.str_repeat("\0", strlen($chunk)));
            }
            Disk::flush($h);
            $pages = new self($m, $h);
            $pages->verify();
        } finally {
            Disk::ok(fclose($h));
        }
    }

    private static function digest(Manifest $m, int $i, string $chunk): string
    {
        return hash('sha256', $m->generation.pack('N', $i).$chunk, true);
    }

    private function seek(int $i, int $slot, int $size): void
    {
        Disk::ok(fseek($this->stream, 16 + 2 * $i * Manifest::PAGE + $slot * $size) === 0);
    }

    private function load(int $i): void
    {
        if (isset($this->cache[$i])) {
            return;
        }
        $m = $this->head;
        $size = min(Manifest::PAGE, $m->dimensions->byteCount - $i * Manifest::PAGE);
        $this->seek($i, ord($m->table[$i * 33]), $size);
        $chunk = Disk::read($this->stream, $size);
        if (substr($m->table, $i * 33 + 1, 32) !== self::digest($m, $i, $chunk)) {
            throw new CorruptFilter('Bloom page checksum failed.');
        }
        if ($i === $m->count() - 1 && (ord($chunk[-1]) & ((1 << ((8 - $this->bitCount() % 8) % 8)) - 1))) {
            throw new CorruptFilter('Nonzero page padding.');
        }
        $this->cache[$i] = $chunk;
    }

    private function save(): void
    {
        $m = $this->head;
        foreach ($this->dirty as $i => $_) {
            $chunk = $this->cache[$i];
            $slot = 1 - ord($m->table[$i * 33]);
            $this->seek($i, $slot, strlen($chunk));
            Disk::write($this->stream, $chunk);
            $entry = chr($slot).self::digest($m, $i, $chunk);
            for ($j = 0; $j < 33; $j++) {
                $m->table[$i * 33 + $j] = $entry[$j];
            }
        }
        if ($this->dirty) {
            Disk::flush($this->stream);
        }
    }

    /** @param list<int> $ids
     * @return array<int,string> */
    public function read(array $ids): array
    {
        foreach ($ids as $id) {
            $this->load($id);
        }

        return array_intersect_key($this->cache, array_flip($ids));
    }

    /** @param array<int,string> $dirty */
    public function replace(array $dirty): void
    {
        foreach ($dirty as $id => $data) {
            $this->cache[$id] = $data;
            $this->dirty[$id] = true;
        }
    }

    public function verify(): void
    {
        if (($this->head->dimensions instanceof ScalableLayout || $this->head->dimensions instanceof CountingLayout)) {
            $this->head->dimensions->verify(function (int $i) {
                $this->load($i);
                $bytes = $this->cache[$i];
                unset($this->cache[$i]);

                return $bytes;
            });

            return;
        }
        for ($i = 0; $i < $this->head->count(); $i++) {
            $this->load($i);
            unset($this->cache[$i]);
        }
    }

    public function occupiedBitCount(): int
    {
        $count = 0;
        for ($i = 0; $i < $this->head->count(); $i++) {
            $this->load($i);
            $count += BinaryBitSet::fromBytes(strlen($this->cache[$i]) * 8, $this->cache[$i])->occupiedBitCount();
            unset($this->cache[$i]);
        }

        return $count;
    }

    public function bitCount(): int
    {
        return $this->head->dimensions->bitCount;
    }

    public function testAll(array $positions): bool
    {
        return ! $this->missing($positions, false);
    }

    public function setMany(array $positions): bool
    {
        return $this->missing($positions, true);
    }

    /** @param array<array-key,mixed> $positions */
    private function missing(array $positions, bool $write): bool
    {
        $missing = false;
        foreach ($positions as $p) {
            if (! is_int($p) || $p < 0 || $p >= $this->bitCount()) {
                throw new \OutOfBoundsException;
            }
            $i = intdiv($p, 8 * Manifest::PAGE);
            $this->load($i);
            $offset = intdiv($p, 8) % Manifest::PAGE;
            $byte = ord($this->cache[$i][$offset]);
            $mask = 128 >> ($p % 8);
            if (! ($byte & $mask)) {
                $missing = true;
                if ($write) {
                    $this->cache[$i][$offset] = chr($byte | $mask);
                    $this->dirty[$i] = true;
                }
            }
        }

        return $missing;
    }
}
