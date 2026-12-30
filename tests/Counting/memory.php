<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Algorithms\CountingBloomFilter;
use SunnyNath\Bloom\Core\Exceptions as E;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;

require __DIR__.'/checks.php';

$name = new FilterName('bounded');
$o = new CountingFilterOptions(['capacity' => 400000]);
$s = new MemoryStore;
$f = $s->createCounting($name, $o);
$f->add(1);
refused(E\MemoryLimitExceeded::class, fn () => $s->rebuild($name, [1]));
refused(E\MemoryLimitExceeded::class, fn () => CountingBloomFilter::create($name, new CountingFilterOptions(['capacity' => 1000000, 'max_bytes' => 20000000])));
refused(E\MemoryLimitExceeded::class, fn () => new CountingFilterOptions(['max_bytes' => 1]));
for ($i = 0; $i < 500; $i++) {
    $f->add($i);
    $f->removeKnownPresent($i);
}
expectCount($s->reservedBytes() === 0 && $s->activeBytes() === $o->byteCount && $f->mightContain(1));
echo "Counting limited $o->byteCount bytes peak ".memory_get_peak_usage()." PASS\n";
