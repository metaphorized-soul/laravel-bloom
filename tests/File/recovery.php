<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

// Included by the worker only. Verify exact logical images across process boundaries.
$options = new FilterOptions(['capacity' => 100000]);
$disk = new Disk($store->options);
$dir = $disk->folder($name);
$old = range(0, 79);
$added = range(100, 179);
$more = range(500, 509);
switch ($job) {
    case 'prepare':
        $f = $store->create($name, $options);
        $f->addMany(range(0, 69));
        $f->addMany(range(70, 78));
        $f->add(79);
        $m = Manifest::load($disk, $dir);
        $slots = [];
        for ($i = 0; $i < $m->count(); $i++) {
            $slots[ord($m->table[$i * 33])] = true;
        }
        expect(count($slots) === 2);
        break;
    case 'watch':
        $f = $store->open($name);
        gate('watch');
        try {
            $f->add('stale');
            expect(false);
        } catch (StaleFilterHandle) {
        }
        break;
    case 'createBefore':case 'createAfter':case 'createThrow':case 'stageRecovery':
        $store->create($name, $options);
        break;
    case 'clearBefore':case 'clearAfter':case 'clearThrow':
        $store->clear($name);
        break;
    case 'deleteBefore':case 'deleteAfter':case 'deleteThrow':case 'stageFail':
        $store->delete($name);
        break;
    case 'ambiguous':case 'retireFail':case 'replaceBefore':case 'replaceAfter':
        $store->rebuild($name, $added);
        break;
    case 'extra':
        $store->getOrCreate($name, $options)->addMany($more);
        break;
    case 'absent':
        try {
            $store->open($name);
            expect(false);
        } catch (FilterNotFound) {
        }
        expect(! $store->exists($name));
        break;
    default:
        if (str_starts_with($job, 'check')) {
            $expected = match (explode('_', $job)[1]) {
                'old' => $old,'new' => $added,'both' => [...$old, ...$added],'empty' => []
            };
            if (str_ends_with($job, '_extra')) {
                array_push($expected, ...$more);
            }
            $f = $store->open($name);
            $store->verify($name);
            expect(! in_array(false, $f->mightContainMany($expected), true));
            $direct = StandardBloomFilter::create($name, $options);
            $direct->addMany($expected);
            $head = Manifest::load($disk, $dir);
            $data = file_get_contents($dir.'/'.$head->bank);
            $image = '';
            for ($i = 0; $i < $head->count(); $i++) {
                $size = min(4096, $head->dimensions->byteCount - $i * 4096);
                $image .= substr($data, 16 + $i * 8192 + ord($head->table[$i * 33]) * $size, $size);
            }
            expect($image === $direct->snapshot());
        } else {
            if ($job === 'pendingFail') {
                file_put_contents($dir.'/pending', 'stale');
            }
            $store->open($name)->addMany($added);
        }
}
