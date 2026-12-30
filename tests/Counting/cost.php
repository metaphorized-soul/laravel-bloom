<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Exceptions as E;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;

foreach ([10000, 100000, 1000000] as $capacity) {
    $times = [];
    $measure = static function ($label, $fn) use (&$times) {
        $begin = hrtime(true);
        $result = $fn();
        $times[$label][] = (hrtime(true) - $begin) / 1000;

        return $result;
    };
    $config = new CountingFilterOptions(['capacity' => $capacity, 'counter_bits' => $width, 'max_bytes' => 33554432]);
    try {
        memory_reset_peak_usage();
        $f = $measure('create', fn () => $s->createCounting($n, $config));
    } catch (E\MemoryLimitExceeded|E\InvalidConfiguration) {
        echo "CBFlimit,$driver,$width,$capacity,$config->byteCount\n";

        continue;
    }
    $metadata = $f->persistence();
    for ($j = 0; $j < 20; $j++) {
        $measure('cold', fn () => $make()->open($n)->mightContain(-1));
        $measure('open', fn () => $s->open($n));
        $measure('underflow', fn () => refused(E\CounterUnderflow::class, fn () => $f->removeKnownPresent(1)));
        $id = $measure('issue', fn () => $f->operationId());
        $measure('add', fn () => $f->addOnce(1, $id));
        $measure('replay', fn () => $f->addOnce(1, $id));
        $measure('duplicate', fn () => $f->add(1));
        $measure('hit', fn () => $f->mightContain(1));
        $measure('miss', fn () => $f->mightContain(-1));
        $measure('remove', fn () => $f->removeKnownPresent(1));
        $measure('stats', fn () => $f->countingStatistics());
        $f->removeKnownPresent(1);
        $measure('batch', fn () => $f->addMany([2, 3]));
        $f->removeKnownPresent(2);
        $f->removeKnownPresent(3);
    }
    $measure('rebuild', fn () => $s->rebuild($n, [1, 1]));
    if ($width === 4) {
        $f = $s->open($n);
        $f->addMany(array_fill(0, 13, 1));
        for ($i = 0; $i < 20; $i++) {
            $measure('overflow', fn () => refused(E\CounterOverflow::class, fn () => $f->add(1)));
        }
    }
    foreach ($times as $label => $t) {
        sort($t);
        $count = count($t);
        echo implode(',', ['CBFcost', $driver, $width, $capacity, $config->byteCount, $metadata['image_bytes'], $metadata['pages'], $label, $count, ($t[intdiv($count - 1, 2)] + $t[intdiv($count, 2)]) / 2, $t[(int) ceil(.95 * $count) - 1], max($t), memory_get_peak_usage()])."\n";
    }
    $s->delete($n);
}
