<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

use SunnyNath\Bloom\Core\Exceptions\IndeterminateMutation;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;

require __DIR__.'/../Counting/checks.php';

function fwrite($stream, string $data): int|false
{
    global $fault;
    if ($fault === 'full') {
        return 0;
    }

    return \fwrite($stream, $fault === 'short' ? substr($data, 0, 257) : $data);
}

function fsync($stream): bool
{
    global $fault;

    return $fault !== 'sync' && \fsync($stream);
}

function rename($from, $to): bool
{
    global $fault;

    $ok = $fault !== 'rename' && \rename($from, $to);
    if ($ok && $fault === 'lost') {
        throw new StorageFailure('Lost acknowledgement');
    }

    return $ok;
}

$root = $argv[1];
$make = fn () => new FileStore(new FileStoreOptions($root));
$s = $make();
$n = new FilterName('stress');
$o = new CountingFilterOptions(['capacity' => 100]);
$fault = '';
$lock = null;
for ($i = 0; $i < 30; $i++) {
    $f = $s->createCounting($n, $o);
    $fault = 'short';
    $f->add(1);
    foreach (['full', 'sync', 'rename'] as $fault) {
        refused(StorageFailure::class, fn () => $f->add(2));
        $g = $make()->open($n);
        expectCount($g->mightContain(1) && $g->countingStatistics()->occurrences === 1);
        $s->verify($n);
    }
    $fault = '';
    $f->add(3);
    foreach ([false, true] as $remove) {
        $fault = 'lost';
        try {
            $remove ? $f->removeKnownPresent(3) : $f->add(3);
            throw new \RuntimeException('Expected lost acknowledgement');
        } catch (IndeterminateMutation $e) {
            $fault = '';
            $g = $make()->open($n);
            $before = $g->persistence()['revision'];
            $remove ? $g->removeKnownPresentOnce(3, $e->operation) : $g->addOnce(3, $e->operation);
            expectCount($g->persistence()['revision'] === $before && $g->countingStatistics()->occurrences === ($remove ? 2 : 3));
        }
    }
    expectCount(! glob($root.'/s*/f*/pending'));
    $s->clear($n);
    $s->rebuild($n, [4, 4]);
    $s->verify($n);
    $s->delete($n);
    $path = glob($root.'/s*/scope.lock')[0];
    $lock ??= fileinode($path);
    expectCount($lock === fileinode($path));
}
echo 'AUDIT disk '.PHP_OS_FAMILY." 30 rounds short full sync rename PASS\n";
