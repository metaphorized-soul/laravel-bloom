<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Algorithms\ScalableBloomFilter;
use SunnyNath\Bloom\Core\Algorithms\ScalableFilterSizer;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;

require dirname(__DIR__, 2).'/vendor/autoload.php';
[$plans,$vectors,$occupied,$aggregate] = json_decode(file_get_contents(__DIR__.'/../Fixtures/scalable.json'), true, flags: JSON_THROW_ON_ERROR);
function verifyPlan(bool $ok): void
{
    if (! $ok) {
        throw new RuntimeException('Scalable reference disagreement');
    }
}
foreach ($plans as [$n,$p,$g,$r,$i,$capacity,$budget,$total,$m,$k,$estimate,$bits,$bytes]) {
    if ($i === 0) {
        $sum = 0.;
        $b = $size = 0;
        $options = new ScalableFilterOptions(['capacity' => $n, 'error_rate' => $p, 'growth_factor' => $g, 'tightening_ratio' => $r]);
    }
    $d = ScalableFilterSizer::layer($options, $i);
    $sum += $d->options->errorRate;
    $b += $d->bitCount;
    $size += $d->byteCount;
    verifyPlan($d->options->capacity === $capacity && abs($d->options->errorRate / $budget - 1) < 1e-14 && abs($sum / $total - 1) < 1e-14 && $sum <= $p);
    verifyPlan($d->bitCount === $m && $d->hashCount === $k && abs($d->estimatedErrorRate / $estimate - 1) < 1e-10 && $b === $bits && $size === $bytes);
}
$options = new ScalableFilterOptions(['capacity' => 10]);
$f = ScalableBloomFilter::create(new FilterName('test'), $options);
foreach ($vectors as $i => [$frame,$positions]) {
    verifyPlan((new ReflectionMethod($f, 'positions'))->invoke($f, hex2bin($frame), $i, ScalableFilterSizer::layer($options, $i)) === $positions);
}
$f->addMany(range(0, 69));
$s = $f->statistics();
verifyPlan(array_column($s->layers, 'occupiedBitCount') === $occupied && abs($s->estimatedRate / $aggregate - 1) < 1e-12);
echo PHP_VERSION.' scalable verified '.count($plans)." plans, 3 domains, aggregate occupancy estimate\n";
