<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Storage;

use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\CounterOverflow;
use SunnyNath\Bloom\Core\Exceptions\CounterUnderflow;
use SunnyNath\Bloom\Core\Exceptions\IndeterminateMutation;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterStatistics;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

/** @internal Control page, 256-way digest directories, then packed data. */
final readonly class CountingLayout
{
    public const PROFILE = 'cbf-v1:typed-v1:xxh64-floyd-v1:subset-bound-v1:high-be:4096';

    public const WINDOW = 32;

    public FilterOptions $options;

    public int $byteCount;

    public int $bitCount;

    private int $groups;

    private int $pages;

    public function __construct(public CountingFilterOptions $config, int $limit)
    {
        $this->options = $config->dimensions->options;
        if ($config->byteCount > min($limit, 33554432)) {
            throw new MemoryLimitExceeded('Counting payload exceeds driver limit.');
        }
        $this->pages = intdiv($config->byteCount + 4095, 4096);
        $this->groups = intdiv($this->pages + 255, 256);
        $this->byteCount = $config->byteCount + 4096 * (1 + $this->groups);
        if ($this->byteCount > min($limit, 33554432)) {
            throw new MemoryLimitExceeded('Counting image including directories exceeds driver limit.');
        }
        $this->bitCount = $this->byteCount * 8;
    }

    public function code(): string
    {
        $d = $this->config->dimensions;

        return bin2hex(pack('JECJJJCnN', $this->options->capacity, $this->options->errorRate, $this->config->counterBits, $this->config->maxBytes, $this->config->byteCount, $d->bitCount, $d->hashCount, $this->config->maximum, $this->pages));
    }

    public static function parse(string $code, int $bytes, int $limit): self
    {
        if (! preg_match('/\A[0-9a-f]{96}\z/', $code)) {
            throw new CorruptFilter;
        }
        /** @var array<string,int|float> $a */
        $a = unpack('Jcapacity/Eerror_rate/Ccounter_bits/Jmax_bytes', hex2bin($code) ?: '');
        $layout = new self(new CountingFilterOptions($a), $limit);
        if ($layout->code() !== $code || $layout->byteCount !== $bytes) {
            throw new CorruptFilter;
        }

        return $layout;
    }

    public static function revision(string $image): string
    {
        return substr(hash('sha256', substr($image, 0, 4096)), 0, 32);
    }

    private static function digest(string $page): string
    {
        return substr(hash('sha256', $page, true), 0, 14);
    }

    private function header(int $sequence, int $sum, int $used, int $full, string $roots, string $receipts): string
    {
        return str_pad(pack('a32JJNN', hash('sha256', $this->code(), true), $sequence, $sum, $used, $full).$roots.$receipts, 4096, "\0");
    }

    public function sequence(string $header): int
    {
        if (strlen($header) !== 4096) {
            throw new CorruptFilter('Incomplete counting header.');
        }
        /** @var array{1:int} $decoded */
        $decoded = unpack('J', $header, 32);

        return $decoded[1];
    }

    private function receipts(string $h, int $seq): string
    {
        return substr($h, 56 + 16 * $this->groups, min(self::WINDOW, $seq) * 64);
    }

    public function stats(string $h): CountingFilterStatistics
    {
        $seq = $this->sequence($h);
        /** @var array{sum:int,used:int,full:int} $a */
        $a = unpack('Jsum/Nused/Nfull', $h, 40);
        ['sum' => $sum,'used' => $used,'full' => $full] = $a;
        $roots = substr($h, 56, 16 * $this->groups);
        $peak = self::peak($roots);
        $max = $this->config->maximum;
        if ($seq < 0 || $sum < 0 || $used > $this->config->dimensions->bitCount || $sum % $this->config->dimensions->hashCount !== 0 || $full > $used || $peak > $max || ($peak === $max) !== ($full > 0) || ($used === 0) !== ($peak === 0) || $sum < $used + $full * ($max - 1) || $sum > $used * $peak || $sum < $peak || $h !== $this->header($seq, $sum, $used, $full, $roots, $this->receipts($h, $seq))) {
            throw new CorruptFilter('Invalid counting header.');
        }

        return new CountingFilterStatistics($this->config, $used, $sum, $full, $peak);
    }

    private function pageMaximum(string $data): int
    {
        if ($this->config->counterBits === 16) {
            /** @var non-empty-array<int,int> $words */
            $words = unpack('n*', $data);

            return max($words);
        }
        $peak = 0;
        foreach (count_chars($data, 1) as $byte => $_) {
            $peak = $this->config->counterBits === 8 ? $byte : max($peak, $byte >> 4, $byte & 15);
        }

        return $peak;
    }

    private static function peak(string $entries): int
    {
        $peak = 0;
        for ($i = 14; $i < strlen($entries); $i += 16) {
            $peak = max($peak, ord($entries[$i]) * 256 + ord($entries[$i + 1]));
        }

        return $peak;
    }

    /** @return array{int,int,int,int} */
    private function measure(string $data): array
    {
        $sum = $used = $full = $peak = 0;
        $w = $this->config->counterBits;
        if (strspn($data, "\0") === strlen($data)) {
            return [0, 0, 0, 0];
        }
        for ($i = 0; $i < strlen($data) * 8 / $w; $i++) {
            $v = PackedCounterArray::decode($data, $i, $w);
            $sum += $v;
            $used += (int) ($v > 0);
            $full += (int) ($v === $this->config->maximum);
            $peak = max($peak, $v);
        }

        return [$sum, $used, $full, $peak];
    }

    /** @param iterable<mixed> $values */
    public function image(iterable $values = []): string
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0 && $limit - memory_get_usage(true) < 4194304 + 4 * $this->byteCount) {
            throw new MemoryLimitExceeded('Insufficient counting build workspace.');
        }
        $storage = new PackedCounterArray($this->config);
        $encoder = new TypedValueEncoder;
        $hash = new IndexedHashGenerator;
        foreach ($values as $v) {
            $storage->update($hash->indexes($encoder->encode($v), $this->config->dimensions), true);
        }
        $data = $storage->packed();
        $directory = $roots = '';
        for ($i = 0; $i < $this->pages; $i++) {
            $page = substr($data, 4096 * $i, 4096);
            $directory .= self::digest($page).pack('n', $this->measure($page)[3]);
        }
        $directory = str_pad($directory, 4096 * $this->groups, "\0");
        for ($i = 0; $i < $this->groups; $i++) {
            $group = substr($directory, 4096 * $i, 4096);
            $roots .= self::digest($group).pack('n', self::peak($group));
        }
        $s = $storage->statistics();

        return $this->header(0, $s->sum, $s->nonzero, $s->saturated, $roots, '').$directory.$data;
    }

    private function validateData(string $data, int $id, string $entry): void
    {
        $last = $id === $this->pages - 1;
        if (strlen($data) !== min(4096, $this->config->byteCount - $id * 4096) || self::digest($data) !== substr($entry, 0, 14) || ($last && $this->config->counterBits === 4 && $this->config->dimensions->bitCount % 2 && (ord($data[-1]) & 15))) {
            throw new CorruptFilter('Invalid counting data page.');
        }
    }

    private function validateGroup(string $data, int $id, string $h): void
    {
        if (strlen($data) !== 4096 || self::digest($data).pack('n', self::peak($data)) !== substr($h, 56 + $id * 16, 16) || trim(substr($data, 16 * min(256, $this->pages - 256 * $id)), "\0") !== '') {
            throw new CorruptFilter('Invalid counting directory.');
        }
    }

    /** @param callable(int):string $page */
    public function verify(callable $page): void
    {
        $h = $page(0);
        $s = $this->stats($h);
        $sum = $used = $full = 0;
        for ($g = 0; $g < $this->groups; $g++) {
            $dir = $page(1 + $g);
            $this->validateGroup($dir, $g, $h);
            for ($i = $g * 256; $i < min($this->pages, ($g + 1) * 256); $i++) {
                $data = $page(1 + $this->groups + $i);
                $entry = substr($dir, 16 * ($i % 256), 16);
                $this->validateData($data, $i, $entry);
                [$a,$b,$c,$peak] = $this->measure($data);
                if (pack('n', $peak) !== substr($entry, 14)) {
                    throw new CorruptFilter;
                }
                $sum += $a;
                $used += $b;
                $full += $c;
            }
        }
        if ([$sum, $used, $full] !== [$s->sum, $s->nonzero, $s->saturated]) {
            throw new CorruptFilter('Counting totals mismatch.');
        }
    }

    /** @param callable(list<int>):array<int,string> $read
     * @param callable(array<int,string>):void $save */
    public function operate(string $h, string $generation, mixed $value, ?string $token, bool $remove, callable $read, callable $save): Insertion|Membership
    {
        $stats = $this->stats($h);
        $seq = $this->sequence($h);
        $frame = (new TypedValueEncoder)->encode($value);
        $log = $this->receipts($h, $seq);
        $receipt = '';
        if ($token !== null) {
            if (! preg_match('/\A([0-9a-f]{32})-([0-9]{1,19})-([0-9a-f]{32})\z/', $token, $m) || (string) (int) $m[2] !== $m[2]) {
                throw new InvalidConfiguration('Use the complete operationId token.');
            }
            if ($m[1] !== $generation) {
                throw new StaleFilterHandle;
            }
            $issued = (int) $m[2];
            $id = hash('sha256', $token, true);
            $receipt = $id.hash('sha256', ($remove ? '-' : '+').$frame, true);
            for ($i = 0; $i < strlen($log); $i += 64) {
                if (substr($log, $i, 32) === $id) {
                    if (substr($log, $i, 64) !== $receipt) {
                        throw new LifecycleConflict('Operation token reused with different input.');
                    }

                    return Insertion::Changed;
                }
            }
            if ($issued > $seq || $seq - $issued >= self::WINDOW || $seq === PHP_INT_MAX) {
                $reason = $issued > $seq ? 'future' : ($seq - $issued >= self::WINDOW ? 'expired' : 'sequence_limit');
                throw new IndeterminateMutation($token, reason: $reason);
            }
        }
        $width = $this->config->counterBits;
        $per = intdiv(32768, $width);
        $ids = $positions = [];
        foreach ((new IndexedHashGenerator)->indexes($frame, $this->config->dimensions) as $p) {
            $i = intdiv($p, $per);
            $ids[1 + intdiv($i, 256)] = true;
            $ids[1 + $this->groups + $i] = true;
            $positions[$i][] = $p % $per;
        }
        ksort($ids);
        $pages = $read(array_keys($ids));
        $used = $stats->nonzero;
        $full = $stats->saturated;
        $delta = $remove ? -1 : 1;
        $roots = substr($h, 56, $this->groups * 16);
        $changes = $groups = [];
        $present = true;
        foreach ($positions as $i => $mask) {
            $g = intdiv($i, 256);
            $groups[$g] = true;
            $dir = $pages[1 + $g];
            $this->validateGroup($dir, $g, $h);
            $data = $pages[1 + $this->groups + $i];
            $this->validateData($data, $i, substr($dir, 16 * ($i % 256), 16));
            foreach ($mask as $offset) {
                $old = PackedCounterArray::decode($data, $offset, $width);
                if ($old === 0) {
                    $present = false;
                }
                if ($token === null) {
                    continue;
                }
                if ($remove && $old === 0) {
                    throw new CounterUnderflow;
                }
                if (! $remove && $old === $this->config->maximum) {
                    throw new CounterOverflow;
                }
                $next = $old + $delta;
                $used += (int) ($old === 0) - (int) ($next === 0);
                $full += (int) ($next === $this->config->maximum) - (int) ($old === $this->config->maximum);
                $changes[$i][$offset] = $next;
            }
        }
        if ($token === null) {
            return $present ? Membership::PossiblyPresent : Membership::DefinitelyAbsent;
        }
        foreach ($changes as $i => $mask) {
            $index = 1 + $this->groups + $i;
            foreach ($mask as $offset => $next) {
                PackedCounterArray::encode($pages[$index], $offset, $width, $next);
            }
            $data = $pages[$index];
            $g = intdiv($i, 256);
            $previous = self::peak(substr($pages[1 + $g], 16 * ($i % 256), 16));
            $peak = $remove ? (in_array($previous - 1, $mask, true) ? $this->pageMaximum($data) : $previous) : max($previous, max($mask));
            $entry = self::digest($data).pack('n', $peak);
            $pages[1 + $g] = substr_replace($pages[1 + $g], $entry, 16 * ($i % 256), 16);
        }
        foreach ($groups as $g => $_) {
            $dir = $pages[1 + $g];
            $roots = substr_replace($roots, self::digest($dir).pack('n', self::peak($dir)), 16 * $g, 16);
        }
        $pages[0] = $this->header($seq + 1, $stats->sum + $delta * $this->config->dimensions->hashCount, $used, $full, $roots, substr($receipt.$log, 0, 64 * self::WINDOW));
        $this->stats($pages[0]);
        ksort($pages);
        $save($pages);

        return Insertion::Changed;
    }
}
