<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Algorithms\FilterSizer;
use SunnyNath\Bloom\Core\Algorithms\ScalableBloomFilter;
use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;

spl_autoload_register(static function (string $class): void {
    $prefix = 'SunnyNath\\Bloom\\';
    if (! str_starts_with($class, $prefix)) {
        throw new RuntimeException('External dependency: '.$class);
    }
    require dirname(__DIR__).'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
});
$shape = FilterSizer::calculate(new FilterOptions);
$positions = (new IndexedHashGenerator)->indexes((new TypedValueEncoder)->encode(1), $shape);
if (count($positions) !== $shape->hashCount) {
    throw new RuntimeException('Incomplete index sequence.');
}
$filter = StandardBloomFilter::create(new FilterName('demo'));
if ($filter->add('demo@example.org') !== Insertion::Changed || ! $filter->mightContain('demo@example.org')) {
    throw new RuntimeException('Local membership failed.');
}
$store = new MemoryStore;
$name = new FilterName('shared');
$store->create($name)->add(42);
if (! $store->open($name)->mightContain(42)) {
    throw new RuntimeException('Named membership failed.');
}
$scalable = ScalableBloomFilter::create($name, new ScalableFilterOptions(['capacity' => 1]));
$scalable->addMany(range(1, 20));
if (! $scalable->mightContain(1) || count($scalable->statistics()->layers) < 4) {
    throw new RuntimeException('Standalone scalable membership failed.');
}
echo "Standalone OK\n";
