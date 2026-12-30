<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Algorithms\CountingBloomFilter;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Exceptions as E;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;

$mode = substr($action, 1);
$option = new CountingFilterOptions(['capacity' => 100000, 'counter_bits' => 4]);
if ($action === 'Xsetup') {
    $f = $s->createCounting($n, $option);
    $mask = fn ($v) => (new IndexedHashGenerator)->indexes((new TypedValueEncoder)->encode($v), $option->dimensions);
    $first = $mask(0);
    $pages = array_map(fn ($p) => intdiv($p, 8192), $first);
    for ($i = 1; $i < 500000; $i++) {
        $other = $mask($i);
        if (! isset($disjoint) && ! array_intersect($pages, array_map(fn ($p) => intdiv($p, 8192), $other))) {
            $disjoint = $i;
        }
        if (array_intersect(array_map(fn ($p) => $p ^ 1, $first), $other)) {
            $neighbor = $i;
            break;
        }
    }
    expectCount(isset($neighbor,$disjoint));
    file_put_contents("$root/ids", json_encode([0, $neighbor, $disjoint]));
    echo "CBF inputs $driver neighbor $neighbor disjoint $disjoint\n";

    return;
}
$f = $s->open($n);
$ids = json_decode(file_get_contents("$root/ids"), true);
if ($action === 'Xprep') {
    $s->rebuild($n, match ($id) {
        'overflow' => array_fill(0, 14, 1),'underflow' => [1],default => []
    });
    file_put_contents("$root/token", $s->open($n)->operationId());

    return;
}
if ($action === 'Xverify') {
    $s->verify($n);
    $results = array_map('file_get_contents', glob("$root/out*"));
    sort($results);
    $expected = match ($id) {
        'overflow' => ['ok', 'overflow'],'underflow' => ['ok', 'underflow'],'conflict' => ['conflict', 'ok'],'pages' => ['ok', 'ok', 'ok'],default => ['stale', 'stale']
    };
    expectCount($expected === $results);
    $bag = match ($id) {
        'overflow' => array_fill(0, 15, 1),'pages' => $ids,'rebuild' => [4, 4],default => []
    };
    if ($id === 'conflict') {
        $bag = [file_get_contents("$root/out0") === 'ok' ? 0 : 1];
    }
    $reference = CountingBloomFilter::create($n, $option);
    $reference->addMany($bag);
    expectCount(substr(rawImage(), 8192) === image($reference));
    echo "CBF barrier $driver $id ".implode(',', $results)." PASS\n";

    return;
}
if ($action === 'Xreplace') {
    if ($id === 'clear') {
        $s->clearIfCurrent($f);
    }
    if ($id === 'rebuild') {
        $s->rebuild($n, [4, 4]);
    }
    if ($id === 'recreate') {
        $s->deleteIfCurrent($f);
        $s->createCounting($n, $option);
    }

    return;
}
if ($action === 'Xend') {
    $s->delete($n);

    return;
}
$token = file_get_contents("$root/token");
touch("$root/ready$id");
while (! file_exists("$root/go")) {
    usleep(1000);
}
$result = 'ok';
try {
    if ($mode === 'underflow') {
        $f->removeKnownPresent(1);
    } elseif ($mode === 'overflow') {
        $f->add(1);
    } elseif ($mode === 'pages') {
        $f->add($ids[$id]);
    } elseif ($mode === 'conflict') {
        $f->addOnce((int) $id, $token);
    } elseif ($id === '0') {
        $s->deleteIfCurrent($f);
    } else {
        $f->addOnce(2, $token);
    }
} catch (E\CounterOverflow) {
    $result = 'overflow';
} catch (E\CounterUnderflow) {
    $result = 'underflow';
} catch (E\LifecycleConflict) {
    $result = 'conflict';
} catch (E\StaleFilterHandle) {
    $result = 'stale';
}
file_put_contents("$root/out$id", $result);
