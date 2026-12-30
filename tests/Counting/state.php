<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Exceptions as E;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;
use SunnyNath\Bloom\Drivers\Memory\MemoryStoreOptions;

require __DIR__.'/checks.php';

use SunnyNath\Bloom\Core\Contracts\CountingFilter;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;

$name = new FilterName('count');
$o = new CountingFilterOptions(['capacity' => 12, 'counter_bits' => 4, 'error_rate' => .01]);
$d = $o->dimensions;
$encoder = new TypedValueEncoder;
$generator = new IndexedHashGenerator;
foreach ([13, 71, 503] as $seed) {
    mt_srand($seed);
    $store = new MemoryStore(new MemoryStoreOptions($o->byteCount, $o->byteCount * 2, 1));
    $f = $store->createCounting($name, $o);
    $other = $store->open($name);
    $bag = [];
    $rejected = 0;
    for ($step = 0; $step < 600; $step++) {
        $value = mt_rand(0, 17);
        if (mt_rand(0, 1)) {
            $value = (string) $value;
        }
        $action = mt_rand(0, 99);
        $before = image($f);
        if ($action < 50) {
            try {
                $other->add($value);
                $bag[] = $value;
            } catch (E\CounterOverflow) {
                expectCount(image($f) === $before);
                $rejected++;
            }
        } elseif ($action < 77 && $bag) {
            $i = array_rand($bag);
            $f->removeKnownPresent($bag[$i]);
            unset($bag[$i]);
        } elseif ($action < 82) {
            $absent = "absent$step";
            if ($other->countingStatistics()->zero === 0) {
                $store->clear($name);
                $f = $store->open($name);
                $other = $store->open($name);
                $bag = [];
                $before = image($f);
            }
            for ($tries = 0; $other->mightContain($absent); $tries++) {
                expectCount($tries < 10000);
                $absent .= 'x';
            }
            refused(E\CounterUnderflow::class, fn () => $other->removeKnownPresent($absent));
            expectCount(image($f) === $before);
            $rejected++;
        } elseif ($action < 88) {
            for ($j = 0; $j <= 15; $j++) {
                $before = image($f);
                try {
                    $f->add($value);
                    $bag[] = $value;
                } catch (E\CounterOverflow) {
                    expectCount($before === image($f));
                    $rejected++;
                    break;
                }
            }
        } elseif ($action >= 95) {
            if ($action === 99) {
                $store->deleteIfCurrent($other);
                $bag = [];
                $store->createCounting($name, $o);
            } elseif ($action === 98) {
                $store->clearIfCurrent($f);
                $bag = [];
            } else {
                $store->rebuild($name, $bag);
            }
            refused(E\StaleFilterHandle::class, fn () => $other->removeKnownPresent(1));
            refused(E\StaleFilterHandle::class, fn () => $f->add(1));
            $f = $store->open($name);
            $other = $store->open($name);
        } else {
            $other->check($value);
        }
        $a = array_fill(0, $d->bitCount, 0);
        foreach ($bag as $v) {
            expectCount($other->mightContain($v));
            foreach ($generator->indexes($encoder->encode($v), $d) as $i) {
                $a[$i]++;
            }
        }
        $expected = implode('', array_map(dechex(...), $a));
        $stats = $f->countingStatistics();
        expectCount(max($a) <= 15 && bin2hex(image($other)) === str_pad($expected, 2 * $o->byteCount, '0'));
        expectCount($stats->nonzero === count(array_filter($a)) && $stats->maximumObserved === max($a) && $stats->saturated === (array_count_values($a)[15] ?? 0) && $stats->sum === count($bag) * $d->hashCount && $stats->occurrences === count($bag));
        expectCount($store->activeBytes() === $o->byteCount && $store->reservedBytes() === 0);
    }
    foreach ($bag as $v) {
        $f->removeKnownPresent($v);
    }
    expectCount(image($f) === str_repeat("\0", $o->byteCount));
    echo "Counting seed $seed steps $step refusals $rejected drain PASS\n";
}
$s = new MemoryStore;
$f = $s->createCounting($name, $o);
expectCount($f instanceof CountingFilter && $s->open($name) instanceof CountingFilter);
$standard = $s->create(new FilterName('standard'));
$scaled = $s->createScalable(new FilterName('scaled'), new ScalableFilterOptions);
foreach ([$standard, $scaled] as $plain) {
    expectCount(! method_exists($plain, 'removeKnownPresent'));
}
refused(E\FilterAlreadyExists::class, fn () => $s->createCounting($name));
refused(E\IncompatibleConfiguration::class, fn () => $s->getOrCreate($name));
refused(E\StaleFilterHandle::class, fn () => (new MemoryStore)->clearIfCurrent($f));
expectCount($f->addMany([]) === [] && $f->checkMany([]) === [] && $f->mightContainMany([]) === []);
$throw = function () {
    yield 1;
    yield '1';
    throw new LogicException;
};
refused(LogicException::class, fn () => $f->addMany($throw()));
refused(InvalidArgumentException::class, fn () => $f->addMany([1, false]));
expectCount($f->countingStatistics()->occurrences === 3 && $f->mightContainMany([1, '1', 1]) === [true, true, true]);
$active = $s->activeBytes();
foreach ([[E\CounterOverflow::class, array_fill(0, 16, 1)], [LogicException::class, $throw()], [InvalidArgumentException::class, [1, []]]] as [$error,$source]) {
    $before = image($f);
    refused($error, fn () => $s->rebuild($name, $source));
    expectCount($s->reservedBytes() === 0 && image($f) === $before && $s->activeBytes() === $active);
}
$s->rebuild($name, (function () use ($s, $f) {
    yield 1;
    expectCount($f->mightContain('1'));
    refused(E\LifecycleConflict::class, fn () => $f->removeKnownPresent(1));
    refused(E\LifecycleConflict::class, fn () => $s->deleteIfCurrent($f));
    yield 1;
})());
$g = $s->open($name);
$g->removeKnownPresent(1);
expectCount($g->mightContain(1));
refused(E\CounterOverflow::class, fn () => $g->addMany(array_fill(0, 15, 1)));
expectCount($g->countingStatistics()->occurrences === 15);
refused(E\CounterUnderflow::class, function () use ($g) {
    for ($i = 0; $i < 16; $i++) {
        $g->removeKnownPresent(1);
    }
});
expectCount($g->countingStatistics()->sum === 0);
refused(E\StaleFilterHandle::class, fn () => $g->addMany((function () use ($s, $name, $g) {
    yield 1;
    $g->add(1);
    $s->clear($name);
    yield 2;
})()));
expectCount($s->open($name)->countingStatistics()->options === $o);
$s->delete($name);
expectCount($s->activeBytes() === $active - $o->byteCount);
$s = new MemoryStore(new MemoryStoreOptions($o->byteCount, $o->byteCount, 2));
$g = $s->createCounting($name, $o);
refused(E\MemoryLimitExceeded::class, fn () => $s->createCounting(new FilterName('another'), $o));
refused(E\MemoryLimitExceeded::class, fn () => $s->clear($name));
expectCount($s->reservedBytes() === 0);
echo "Counting lifecycle and batches PASS\n";
