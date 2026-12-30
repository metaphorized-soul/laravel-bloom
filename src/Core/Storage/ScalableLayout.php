<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Storage;

use SunnyNath\Bloom\Core\Algorithms\ScalableBloomFilter;
use SunnyNath\Bloom\Core\Algorithms\ScalableFilterSizer;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterStatistics;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterStatistics;
use SunnyNath\Bloom\Core\ValueObjects\ScalableReservation;

/** @internal Immutable reservation. Only page zero and touched data pages change on growth. */
final readonly class ScalableLayout
{
    public const PROFILE = 'sbf-pages-v1:typed-v1:xxh64-floyd-v1:subset-bound-v1:sbf-layer-v1:msb0-v1:4096';

    public FilterOptions $options;

    public int $byteCount;

    public int $bitCount;

    /** @var non-empty-list<FilterDimensions> */
    private array $plans;

    /** @var non-empty-list<int> */
    private array $offsets;

    private string $signature;

    public ScalableReservation $reservation;

    public function __construct(public ScalableFilterOptions $config, int $limit, bool $stored = false)
    {
        $this->options = $config->initial;
        $size = ScalableReservation::CONTROL_BYTES;
        $reason = 'max_layers';
        $plans = $offsets = [];
        $shape = self::PROFILE.$this->code();
        for ($i = 0; $i < $config->maxLayers; $i++) {
            try {
                $d = ScalableFilterSizer::layer($config, $i);
            } catch (InvalidConfiguration $e) {
                if (! $i) {
                    throw $e;
                }
                $reason = 'mathematical_limit';
                break;
            }
            if ($d->byteCount > min($limit - $size, $config->maxLayerBytes, $config->maxBytes - ($size - 4096))) {
                $reason = match (true) {
                    $d->byteCount > $config->maxLayerBytes => 'max_layer_bytes',
                    $d->byteCount > $config->maxBytes - ($size - 4096) => 'max_bytes',
                    $stored => 'stored_reservation',
                    default => 'store_limit',
                };
                break;
            }
            $plans[] = $d;
            $offsets[] = $size;
            $shape .= pack('JENC', $d->options->capacity, $d->options->errorRate, $d->bitCount, $d->hashCount);
            $size += $d->byteCount;
        }
        if (! $plans) {
            throw new MemoryLimitExceeded('First scalable layer exceeds available storage.');
        }
        $this->reservation = new ScalableReservation($plans, $size, $limit, $reason);
        $this->plans = $plans;
        $this->offsets = $offsets;
        $this->signature = hash('sha256', $shape, true);
        $this->byteCount = $size;
        $this->bitCount = $size * 8;
    }

    public function code(): string
    {
        $o = $this->config;

        return bin2hex(pack('JEJECJJ', $this->options->capacity, $this->options->errorRate, $o->growthFactor, $o->tighteningRatio, $o->maxLayers, $o->maxBytes, $o->maxLayerBytes));
    }

    public static function parse(string $code, int $bytes, int $limit): self
    {
        if (! preg_match('/\A[a-f0-9]{98}\z/', $code) || $bytes < 4097 || $bytes > 33554432) {
            throw new CorruptFilter('Invalid scalable reservation.');
        }
        if ($bytes > $limit) {
            throw new InvalidConfiguration('Stored scalable reservation exceeds local ceiling.');
        }
        try {
            /** @var array<string,int|float> $fields */
            $fields = unpack('Jcapacity/Eerror_rate/Jgrowth_factor/Etightening_ratio/Cmax_layers/Jmax_bytes/Jmax_layer_bytes', (string) hex2bin($code));
            $layout = new self(new ScalableFilterOptions($fields), $bytes, true);
        } catch (\Throwable $e) {
            throw new CorruptFilter('Invalid scalable options.', 0, $e);
        }
        if ($layout->byteCount !== $bytes || $layout->code() !== $code) {
            throw new CorruptFilter('Inconsistent reservation.');
        }

        return $layout;
    }

    /** @param array<int,int> $changes
     * @param array<int,int> $occupied */
    private function header(array $changes, array $occupied): string
    {
        $data = $this->signature.chr(count($changes));
        foreach ($changes as $i => $n) {
            $data .= pack('JN', $n, $occupied[$i]);
        }

        return str_pad($data, 4096, "\0");
    }

    public function stats(string $header): ScalableFilterStatistics
    {
        if (strlen($header) !== 4096 || ($count = ord($header[32])) < 1 || $count > count($this->plans)) {
            throw new CorruptFilter('Invalid committed layer count.');
        }
        $changes = $occupied = $layers = [];
        for ($i = 0; $i < $count; $i++) {
            $d = $this->plans[$i];
            /** @var array{n:int,bits:int} $row */
            $row = unpack('Jn/Nbits', $header, 33 + 12 * $i);
            $n = $row['n'];
            $bits = $row['bits'];
            if ($n < ($i ? 1 : 0) || $n > $d->options->capacity || ($i + 1 < $count && $n !== $d->options->capacity) || $bits > min($d->bitCount, $n * $d->hashCount) || $bits < ($n ? $n + $d->hashCount - 1 : 0) || ($i + 1 < $count && $bits === $d->bitCount)) {
                throw new CorruptFilter('Impossible scalable counters.');
            }
            $changes[] = $n;
            $occupied[] = $bits;
            $layers[] = new FilterStatistics($d, $bits, 'typed-v1');
        }
        if ($header !== $this->header($changes, $occupied)) {
            throw new CorruptFilter('Scalable plan mismatch.');
        }

        return new ScalableFilterStatistics($this->config, $layers, $changes, $this->reservation);
    }

    /** @param callable(list<int>):array<int,string> $read
     * @param callable(array<int,string>):void $save
     * @return ($write is true ? Insertion : Membership) */
    public function operate(string $header, mixed $value, bool $write, callable $read, callable $save): Insertion|Membership
    {
        $stats = $this->stats($header);
        $last = $stats->activeLayer;
        $target = $last + (int) ($write && $stats->changes[$last] === $this->plans[$last]->options->capacity);
        $frame = (new TypedValueEncoder)->encode($value);
        $masks = $indices = [];
        for ($i = 0; $i <= $target && isset($this->plans[$i]); $i++) {
            $d = $this->plans[$i];
            foreach (ScalableBloomFilter::positions($frame, $i, $d) as $pos) {
                $byte = $this->offsets[$i] + intdiv($pos, 8);
                $page = intdiv($byte, 4096);
                $indices[$page] = true;
                $masks[$i][] = [$page, $byte % 4096, 128 >> ($pos % 8)];
            }
        }
        self::reserve(count($indices) * 32768);
        $pages = $read(array_keys($indices));
        foreach ($indices as $index => $_) {
            if (! isset($pages[$index]) || strlen($pages[$index]) !== min(4096, $this->byteCount - 4096 * $index)) {
                throw new CorruptFilter('Missing scalable page.');
            }
        }
        $dirty = [];
        $delta = 0;
        foreach ($masks as $i => $mask) {
            $present = true;
            foreach ($mask as [$page,$byte,$bit]) {
                $old = ord($pages[$page][$byte]);
                if (! ($old & $bit)) {
                    $present = false;
                    if ($write && $i === $target) {
                        $chunk = $pages[$page];
                        $chunk[$byte] = chr($old | $bit);
                        $pages[$page] = $chunk;
                        $dirty[$page] = true;
                        $delta++;
                    }
                }
            }
            if ($present && $i <= $last) {
                return $write ? Insertion::Unchanged : Membership::PossiblyPresent;
            }
        }
        if (! $write) {
            return Membership::DefinitelyAbsent;
        }
        if (! isset($this->plans[$target])) {
            throw new MemoryLimitExceeded('Scalable reservation exhausted.');
        }
        if ($target > $last && $delta !== $this->plans[$target]->hashCount) {
            throw new CorruptFilter('Dirty unallocated layer.');
        }
        $changes = $stats->changes;
        $occupied = array_map(static fn (FilterStatistics $l) => $l->occupiedBitCount, $stats->layers);
        $changes[$target] = ($changes[$target] ?? 0) + 1;
        $occupied[$target] = ($occupied[$target] ?? 0) + $delta;
        $next = $this->header($changes, $occupied);
        $this->stats($next);
        $save([0 => $next] + array_intersect_key($pages, $dirty));

        return Insertion::Changed;
    }

    /** @param callable(int):string $page */
    public function verify(callable $page): void
    {
        $stats = $this->stats($page(0));
        $offset = 4096;
        foreach ($stats->layers as $layer) {
            $remaining = $layer->dimensions->bitCount;
            $occupied = 0;
            while ($remaining > 0) {
                $start = $offset % 4096;
                $bits = min($remaining, (4096 - $start) * 8);
                $len = intdiv($bits + 7, 8);
                try {
                    $occupied += BinaryBitSet::fromBytes($bits, substr($page(intdiv($offset, 4096)), $start, $len))->occupiedBitCount();
                } catch (InvalidConfiguration $e) {
                    throw new CorruptFilter('Invalid layer padding.', 0, $e);
                }
                $remaining -= $bits;
                $offset += $len;
            }
            if ($occupied !== $layer->occupiedBitCount) {
                throw new CorruptFilter('Incorrect layer occupancy.');
            }
        }
        while ($offset < $this->byteCount) {
            $tail = substr($page(intdiv($offset, 4096)), $offset % 4096);
            if ($tail === '' || trim($tail, "\0") !== '') {
                throw new CorruptFilter('Dirty scalable reserve.');
            }
            $offset += strlen($tail);
        }
    }

    private static function reserve(int $bytes): void
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0 && $limit - memory_get_usage(true) < 4194304 + $bytes) {
            throw new MemoryLimitExceeded('Insufficient scalable working memory.');
        }
    }

    /** @param iterable<mixed> $values */
    public function image(iterable $values = []): string
    {
        self::reserve(3 * $this->byteCount);
        $filter = ScalableBloomFilter::create(new FilterName('stage'), $this->config);
        foreach ($values as $v) {
            $filter->addWithin($v, $this->byteCount - 4096 - $filter->byteCount());
        }
        $s = $filter->statistics();
        $header = $this->header($s->changes, array_map(static fn (FilterStatistics $l) => $l->occupiedBitCount, $s->layers));

        return str_pad($header.$filter->bitmapBytes(), $this->byteCount, "\0");
    }
}
