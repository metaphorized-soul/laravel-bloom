<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Algorithms\FilterSizer;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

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
echo "Standalone OK\n";
