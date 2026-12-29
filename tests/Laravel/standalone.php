<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;

require dirname(__DIR__, 2).'/.build/consumer-standalone/vendor/autoload.php';
foreach (InstalledVersions::getInstalledPackages() as $package) {
    if (str_starts_with($package, 'illuminate/') || $package === 'laravel/framework') {
        throw new RuntimeException('Unexpected framework dependency');
    }
}
$n = new FilterName('test');
$s = new MemoryStore;
foreach ([StandardBloomFilter::create($n), $s->create($n)] as $filter) {
    $filter->add(1);
    if (! $filter->mightContain(1)) {
        throw new RuntimeException('Membership failed');
    }
}
/** @var array{cases:list<array{bits:int,rows:list<array{payload:string}>}>} $fixture */
$fixture = json_decode(file_get_contents(__DIR__.'/../Fixtures/binary-v1.json') ?: '', true, flags: JSON_THROW_ON_ERROR);
$case = $fixture['cases'][1];
$vector = StandardBloomFilter::create($n, new FilterOptions(['capacity' => 1]));
$vector->add(1);
if (bin2hex($vector->snapshot()) !== $case['rows'][0]['payload']) {
    throw new RuntimeException('Binary fixture mismatch');
}
$old = $s->open($n);
$s->clear($n);
try {
    $old->check(1);
    throw new RuntimeException('Stale generation');
} catch (StaleFilterHandle) {
}
echo "Composer standalone OK\n";
