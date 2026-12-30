<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$store = new MemoryStore;
$f = $store->createScalable(new FilterName('small'), new ScalableFilterOptions(['capacity' => 1, 'growth_factor' => 3000000]));
$f->add('first');
$before = $f->scalableStatistics();
try {
    $f->add('second');
    throw new RuntimeException('Expected headroom refusal under 10M');
} catch (InvalidConfiguration $e) {
    if (! str_contains($e->getMessage(), 'headroom') || $before != $f->scalableStatistics() || ! $f->mightContain('first') || $store->reservedBytes() !== 0) {
        throw $e;
    }
}
echo "Low-memory growth refused, retained state unchanged\n";
