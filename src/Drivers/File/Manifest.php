<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedStorageFormat;
use SunnyNath\Bloom\Core\Storage\CountingLayout;
use SunnyNath\Bloom\Core\Storage\ScalableLayout;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

/** @internal */
final class Manifest
{
    public const PAGE = 4096;

    private const MAGIC = 'BLMfile1';

    private const PROFILE = 'standard:typed-v1:xxh64-floyd-v1:subset-bound-v1:msb0-v1:4096';

    private const HEADER = 258;

    public function __construct(public readonly FilterName $name, public readonly FilterDimensions|ScalableLayout|CountingLayout $dimensions, public readonly string $generation, public readonly int $bank, public string $revision = '', public string $table = '') {}

    public function count(): int
    {
        return intdiv($this->dimensions->byteCount - 1, self::PAGE) + 1;
    }

    public static function load(Disk $disk, string $folder, ?string $generation = null, FilterDimensions|ScalableLayout|CountingLayout|null $known = null): self
    {
        Disk::directory($folder);
        $h = Disk::open($folder.'/head', 'rb');
        try {
            $size = fstat($h)['size'] ?? 0;
            if ($size < self::HEADER + 65 || $size > self::HEADER + 32 + 33 * 8192 + 98) {
                throw new CorruptFilter('Invalid manifest length.');
            }
            $body = Disk::read($h, $size - 32);
            $counting = substr($body, 0, 8) === 'BLMfile3';
            $scaled = $counting || substr($body, 0, 8) === 'BLMfile2';
            if (! $scaled && (substr($body, 0, 8) !== self::MAGIC || substr($body, 8, 64) !== str_pad(self::PROFILE, 64, "\0"))) {
                throw new UnsupportedStorageFormat('Unknown file format or computational profile.');
            }
            if (hash('sha256', $body, true) !== Disk::read($h, 32)) {
                throw new CorruptFilter('Manifest digest mismatch.');
            }
        } finally {
            Disk::ok(fclose($h));
        }
        /** @var array{name:string,generation:string,revision:string,bank:int,capacity:int,rate:float,bits:int,k:int,length:int} $fields */
        $fields = unpack('a64name/a16generation/a16revision/Cbank/Jcapacity/Erate/Nbits/Ck/Nlength', $body, 136);
        try {
            $name = new FilterName(rtrim($fields['name'], "\0"));
            // The canonical body comparison below still checks every dimension byte.
            if ($known !== null && $fields['generation'] === $generation) {
                $d = $known;
            } else {
                $options = new FilterOptions(['capacity' => $fields['capacity'], 'error_rate' => $fields['rate']]);
                $d = $counting ? CountingLayout::parse(substr($body, self::HEADER, 96), $fields['length'], $disk->options->maxFilterBytes) : ($scaled ? ScalableLayout::parse(substr($body, self::HEADER, 98), $fields['length'], $disk->options->maxFilterBytes) : new FilterDimensions($options, $fields['bits'], $fields['k']));
            }
        } catch (\Throwable $e) {
            throw new CorruptFilter('Invalid file dimensions or identity.', 0, $e);
        }
        $m = new self($name, $d, $fields['generation'], $fields['bank'], $fields['revision'], substr($body, self::HEADER + ($counting ? 96 : ($scaled ? 98 : 0))));
        if (($folder !== $disk->dir.'/stage' && $disk->folder($name) !== $folder) || $m->bank > 1 || strlen($m->table) !== 33 * $m->count() || $body !== $m->body($disk)) {
            throw new CorruptFilter('Invalid file identity or layout.');
        }
        if ($d->byteCount > $disk->options->maxFilterBytes) {
            throw new InvalidConfiguration('File payload exceeds budget.');
        }
        for ($i = 0; $i < strlen($m->table); $i += 33) {
            if (ord($m->table[$i]) > 1) {
                throw new CorruptFilter('Invalid page selector.');
            }
        }
        $data = $folder.'/'.$m->bank;
        if (! Disk::regular($data) || filesize($data) !== 16 + 2 * $d->byteCount) {
            throw new CorruptFilter('Missing or truncated page file.');
        }

        return $m;
    }

    private function body(Disk $disk): string
    {
        $d = $this->dimensions;

        if ($d instanceof CountingLayout) {
            return 'BLMfile3'.pack('a64a64a64a16a16CJENCN', hash('sha256', CountingLayout::PROFILE), $disk->options->scope, $this->name->value, $this->generation, $this->revision, $this->bank, $d->options->capacity, $d->options->errorRate, $d->bitCount, 1, $d->byteCount).$d->code().$this->table;
        }

        if ($d instanceof ScalableLayout) {
            return 'BLMfile2'.pack('a64a64a64a16a16CJENCN', hash('sha256', ScalableLayout::PROFILE), $disk->options->scope, $this->name->value, $this->generation, $this->revision, $this->bank, $d->options->capacity, $d->options->errorRate, $d->bitCount, 1, $d->byteCount).$d->code().$this->table;
        }

        return self::MAGIC.pack('a64a64a64a16a16CJENCN', self::PROFILE, $disk->options->scope, $this->name->value, $this->generation, $this->revision, $this->bank, $d->options->capacity, $d->options->errorRate, $d->bitCount, $d->hashCount, $d->byteCount).$this->table;
    }

    public function publish(Disk $disk, string $folder): void
    {
        $this->revision = random_bytes(16);
        $body = $this->body($disk);
        $tmp = $folder.'/pending';
        Disk::remove($tmp);
        $h = Disk::open($tmp, 'x+b');
        try {
            Disk::write($h, $body.hash('sha256', $body, true));
            Disk::flush($h);
        } finally {
            Disk::ok(fclose($h));
        }
        // A failed attempt can leave pending. Only the next locked writer reclaims it.
        Disk::ok(rename($tmp, $folder.'/head'));
    }
}
