<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Algorithms\ScalableBloomFilter;
use SunnyNath\Bloom\Core\Exceptions\IncompatibleConfiguration;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterStatistics;

function ensureScaled(bool $ok): void
{
    if (! $ok) {
        throw new RuntimeException('Scalable conformance failed');
    }
}
function refusal(string $type, callable $f): void
{
    try {
        $f();
    } catch (Throwable $e) {
        if ($e instanceof $type) {
            return;
        }
        throw $e;
    }
    throw new RuntimeException('Missing '.$type);
}
function compareScaled($actual, $expected): void
{
    $r = $actual->reservation;
    ensureScaled($r !== null && $r->bitmapBytes >= $expected->bytes);
    ensureScaled(array_slice($r->layers, 0, count($expected->layers)) == array_map(fn ($layer) => $layer->dimensions, $expected->layers));
    ensureScaled($actual == new ScalableFilterStatistics($expected->options, $expected->layers, $expected->changes, $r));
}
function conformance(object $store, object $other): void
{
    $name = new FilterName('scaledCheck');
    $options = new ScalableFilterOptions(['capacity' => 2, 'max_layers' => 5]);
    $f = $store->createScalable($name, $options);
    $ref = ScalableBloomFilter::create($name, $options);
    $live = $other->open($name);
    refusal(IncompatibleConfiguration::class, fn () => $store->getOrCreate($name, $options->initial));
    refusal(StaleFilterHandle::class, fn () => $other->deleteIfCurrent($f));
    $store->clearIfCurrent($f);
    refusal(StaleFilterHandle::class, fn () => $live->check(1));
    $f = $store->open($name);
    $live = $other->open($name);
    $values = [0, '0', '01', 1, "a\0b", "\xff", '雪', ...range(2, 55)];
    foreach ($values as $v) {
        ensureScaled($f->add($v) === $ref->add($v));
        compareScaled($live->scalableStatistics(), $ref->statistics());
        ensureScaled($live->mightContain($v));
    }
    ensureScaled($live->checkMany($values) === $ref->checkMany($values));
    ensureScaled($f->addMany((function () use ($values) {
        yield from $values;
    })()) === $ref->addMany($values));
    $store->verify($name);
    refusal(MemoryLimitExceeded::class, fn () => $store->rebuild($name, range(1, 150)));
    ensureScaled(! in_array(false, $live->mightContainMany($values), true));
    refusal(LifecycleConflict::class, fn () => $store->rebuild($name, (function () use ($live) {
        yield 4;
        $live->add('race');
    })()));
    $store->rebuild($name, [1, 2, 3]);
    refusal(StaleFilterHandle::class, fn () => $store->clearIfCurrent($f));
    refusal(StaleFilterHandle::class, fn () => $store->deleteIfCurrent($f));
    $store->clearIfCurrent($store->open($name));
    $empty = $store->open($name)->scalableStatistics();
    ensureScaled($empty->options == $options && $empty->occupied === 0);
    $store->rebuild($name, $values);
    $old = $store->open($name);
    $store->deleteIfCurrent($old);
    $store->createScalable($name, $options);
    refusal(StaleFilterHandle::class, fn () => $store->deleteIfCurrent($old));
    $store->delete($name);
    $f = $store->createScalable($name, new ScalableFilterOptions(['capacity' => 2, 'error_rate' => 0.9, 'tightening_ratio' => 0.1, 'max_layers' => 3]));
    $f->addMany([0, 3]);
    ensureScaled($other->open($name)->scalableStatistics()->saturated);
    $store->delete($name);
    echo get_class($store)." scalable conformance OK\n";
}
