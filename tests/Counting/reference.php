<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Algorithms\CountingBloomFilter;
use SunnyNath\Bloom\Core\Exceptions as E;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;

require __DIR__.'/checks.php';

use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\Storage\PackedCounterArray;

[$plans,$steps,[$m,$k,$mask,$fake]] = json_decode(file_get_contents(__DIR__.'/../Fixtures/counting.json'), true, flags: JSON_THROW_ON_ERROR);
$name = new FilterName('counts');
foreach ([4, 8, 16] as $width) {
    $large = new CountingFilterOptions(['capacity' => 10000, 'counter_bits' => $width]);
    $packed = new PackedCounterArray($large);
    $last = $large->dimensions->bitCount - 1;
    $maskAcrossBlocks = range($last - $large->dimensions->hashCount + 1, $last);
    $maskAcrossBlocks[0] = 0;
    $height = $width === 16 ? 513 : 9;
    for ($j = 0; $j <= $height; $j++) {
        $packed->update($maskAcrossBlocks, true);
    }
    $packed->update($maskAcrossBlocks, false);
    expectCount($packed->statistics()->maximumObserved === $height);
}
foreach ($plans as [$n,$p,$w,$bits,$hashes,$rate,$bytes,$maximum]) {
    $o = new CountingFilterOptions(['capacity' => $n, 'error_rate' => $p, 'counter_bits' => $w, 'max_bytes' => PHP_INT_MAX]);
    $d = $o->dimensions;
    expectCount([$bits, $hashes, $bytes, $maximum] === [$d->bitCount, $d->hashCount, $o->byteCount, $o->maximum] && abs($d->estimatedErrorRate / $rate - 1) < 1e-10);
}
foreach ($steps as [$w,$op,$v,$ids,$ok,$hex,$b,$sum,$rate]) {
    if (! isset($f) || $w !== $f->options->counterBits) {
        $f = CountingBloomFilter::create($name, new CountingFilterOptions(['capacity' => 10, 'error_rate' => .01, 'counter_bits' => $w]));
    }
    $value = is_int($v) ? $v : hex2bin($v);
    expectCount((new IndexedHashGenerator)->indexes((new TypedValueEncoder)->encode($value), $f->options->dimensions) === $ids);
    if (! $ok) {
        refused(E\CounterUnderflow::class, fn () => $f->removeKnownPresent($value));
    } elseif ($op === '+') {
        expectCount($f->add($value) === Insertion::Changed);
    } else {
        $f->removeKnownPresent($value);
    }
    $stats = $f->countingStatistics();
    expectCount(bin2hex(image($f)) === $hex && $stats->nonzero === $b && $stats->sum === $sum && abs($stats->conditionalErrorRate - $rate) < 1e-14);
}
foreach ([4, 8, 16] as $w) {
    $o = new CountingFilterOptions(['capacity' => 1, 'counter_bits' => $w, 'error_rate' => .1]);
    $a = new PackedCounterArray($o);
    foreach (['', "\x00\x00\x01", str_repeat("\xff", $o->byteCount + 1)] as $invalid) {
        refused(E\UnsupportedCapability::class, fn () => $a->__unserialize(['bytes' => $invalid]));
    }
    refused(E\UnsupportedCapability::class, fn () => serialize($a));
    expectCount($o->dimensions->bitCount === $m && $k === 2);
    foreach ([-1, 5, '1', null] as $p) {
        refused(E\InvalidConfiguration::class, fn () => $a->read($p));
    }
    foreach ([[0, 0], [1], [0, 5]] as $bad) {
        refused(E\InvalidConfiguration::class, fn () => $a->update($bad, true));
    }
    for ($i = 0; $i < $o->maximum; $i++) {
        $a->update([0, 4], true);
    }
    $before = field($a, 'bytes');
    expectCount(bin2hex($before) === match ($w) {
        4 => 'f000f0',8 => 'ff000000ff',16 => 'ffff000000000000ffff'
    });
    foreach ([[1, 4], [0, 1]] as $bad) {
        refused(E\CounterOverflow::class, fn () => $a->update($bad, true));
        expectCount(field($a, 'bytes') === $before);
    }
    $a->update([0, 4], false);
    $a->update([0, 4], true);
    expectCount(field($a, 'bytes') === $before && $a->statistics()->saturated === 2);
    $a->update([1, 2], true);
    $a->update([0, 4], false);
    expectCount($a->read(1) === 1 && $a->read(0) === $o->maximum - 1);
    $a->update([1, 2], false);
    expectCount($a->read(0) === $o->maximum - 1 && $a->read(1) === 0);
    echo "width $w max $o->maximum atomic overflow PASS\n";
}
$o = new CountingFilterOptions(['capacity' => 1, 'error_rate' => .001, 'counter_bits' => 4]);
$a = new PackedCounterArray($o);
$ids = range(0, $o->dimensions->hashCount - 1);
$a->update($ids, true);
foreach ([0, intdiv(count($ids), 2), count($ids) - 1] as $i) {
    $bad = $ids;
    $bad[$i] = count($ids);
    $before = field($a, 'bytes');
    refused(E\CounterUnderflow::class, fn () => $a->update($bad, false));
    expectCount($before === field($a, 'bytes'));
    $partial = $before;
    $partial[0] = chr(ord($partial[0]) - 1);
    refused(RuntimeException::class, fn () => expectCount($partial === field($a, 'bytes')));
}
foreach ([0, -1, 1, 32, 8.0, true, '8', null] as $bad) {
    refused(E\InvalidConfiguration::class, fn () => new CountingFilterOptions(['counter_bits' => $bad]));
}
foreach ([['capacity' => 0], ['capacity' => '1'], ['capacity' => PHP_INT_MAX], ['error_rate' => NAN], ['error_rate' => INF], ['error_rate' => 1e-10], ['max_bytes' => 0], ['max_bytes' => '123'], ['unknown' => 0]] as $bad) {
    refused(E\InvalidConfiguration::class, fn () => new CountingFilterOptions($bad));
}
$f = CountingBloomFilter::create($name, new CountingFilterOptions(['capacity' => 1, 'error_rate' => .1, 'counter_bits' => 4]));
$f->add(1);
expectCount($f->mightContain($fake) && $fake !== 1);
// Intentional misuse on a disposable instance.
$f->removeKnownPresent($fake);
expectCount(! $f->mightContain(1));
echo PHP_VERSION.' counting '.count($plans).' plans '.count($steps)." images underflow first/middle/last PASS. Intentional misuse removed absent $fake and lost 1\n";
