<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$path = dirname(__DIR__, 2).'/.build/r1memory';
try {
    new FileStoreOptions($path, batchSize: 4097);
    throw new RuntimeException('Invalid batch accepted');
} catch (InvalidConfiguration) {
}
$s = new FileStore(new FileStoreOptions($path, bin2hex(random_bytes(8)), batchSize: 4096));
$n = new FilterName('test');
$f = $s->create($n, new FilterOptions(['capacity' => 2000000]));
$values = range(0, 4095);
memory_reset_peak_usage();
$f->addMany($values);
if (in_array(false, $f->mightContainMany($values), true)) {
    throw new RuntimeException('Missing batch value');
}
$s->verify($n);
echo ini_get('memory_limit').' payload '.$f->statistics()->dimensions->byteCount.' batch 4096 peak '.memory_get_peak_usage(true);
$limit = ini_parse_quantity(ini_get('memory_limit'));
if ($limit > 0) {
    $pressure = str_repeat('x', $limit - memory_get_usage(true) - 3145728);
    try {
        $f->addMany(range(10001, 10100));
        throw new RuntimeException('Missing memory guard');
    } catch (MemoryLimitExceeded) {
        unset($pressure);
        echo ' controlled rejection';
    }
    $s->verify($n);
}
$s->delete($n);
echo " OK\n";
