<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Storage\ScalableLayout;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;

require __DIR__.'/../../vendor/autoload.php';
$l = new ScalableLayout(new ScalableFilterOptions(['capacity' => 2]), 65536);
$l = ScalableLayout::parse($l->code(), $l->byteCount, 65536);
$pages = str_split($l->image(), 4096);
foreach (range(1, 50) as $value) {
    $l->operate($pages[0], $value, true, static fn (array $ids) => array_intersect_key($pages, array_flip($ids)), static function (array $dirty) use (&$pages) {
        $pages = $dirty + $pages;
    });
}
ksort($pages);
$l->verify(static fn (int $i) => $pages[$i]);
if (implode('', $pages) !== $l->image(range(1, 50))) {
    throw new RuntimeException('Image discrepancy');
}
foreach ([0, 32, 33, 4095] as $i) {
    $h = $pages[0];
    $h[$i] = ~$h[$i];
    try {
        $l->stats($h);
        throw new RuntimeException('Damaged header accepted');
    } catch (CorruptFilter) {
    }
}
echo "Scalable page image and damage checks passed\n";
