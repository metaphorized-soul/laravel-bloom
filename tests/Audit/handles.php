<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\IndeterminateMutation;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;

require __DIR__.'/../Counting/checks.php';

[, $root, $mode] = $argv;
$s = new FileStore(new FileStoreOptions($root));
$n = new FilterName('sharing');
if ($mode === 'create') {
    $f = $s->createCounting($n, new CountingFilterOptions(['capacity' => 1000]));
    $f->add(1);
    file_put_contents($root.'/op', $f->operationId());

    return;
}
$f = $s->open($n);
$id = file_get_contents($root.'/op');
$s->verify($n);
expectCount($f->mightContain(1));
try {
    $f->addOnce(2, $id);
} catch (IndeterminateMutation $e) {
    expectCount($mode === 'hold' && $f->countingStatistics()->occurrences === 1);
    $cause = $e;
    while ($cause->getPrevious()) {
        $cause = $cause->getPrevious();
    }
    echo 'blocked '.str_replace(str_replace(DIRECTORY_SEPARATOR, '/', $root), '<root>', $cause->getMessage())."\n";

    return;
}
expectCount($f->countingStatistics()->occurrences === 2);
echo "published $mode\n";
