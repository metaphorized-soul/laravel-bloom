<?php

declare(strict_types=1);

use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Storage\CountingLayout;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;
use SunnyNath\Bloom\Drivers\File\Disk;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Drivers\File\Manifest;
use SunnyNath\Bloom\Drivers\File\Pages;

require __DIR__.'/../Counting/checks.php';
[, $driver,$root] = $argv;
if (! in_array($driver, ['file', 'sqlite'], true)) {
    expectCount(getenv('BLOOM_AUDIT_DISPOSABLE') === 'yes');
}
$n = new FilterName('semantic');
for ($capacity = 100; $capacity < 200; $capacity++) {
    $options = new CountingFilterOptions(['capacity' => $capacity, 'counter_bits' => 4]);
    if ($options->dimensions->bitCount % 2) {
        break;
    }
}
expectCount($capacity < 200 && $options->byteCount < 4096);
if ($driver === 'file') {
    $store = new FileStore(new FileStoreOptions($root));
} elseif ($driver === 'redis') {
    require __DIR__.'/../Redis/bootstrap.php';
    putenv('BLOOM_REDIS_CLIENT=phpredis');
    $store = redisStore();
    $r = redisClient();
    $key = $store->options->key();
} else {
    $dsn = match ($driver) {
        'sqlite' => 'sqlite::memory:',
        'postgres' => 'pgsql:host=postgres;dbname='.getenv('BLOOM_TEST_USER'),
        'mysql', 'mariadb' => "mysql:host=$driver;dbname=".getenv('BLOOM_TEST_USER'),
    };
    $db = $driver === 'sqlite' ? new PDO($dsn) : new PDO($dsn, getenv('BLOOM_TEST_USER'), getenv('BLOOM_TEST_PASSWORD'));
    $o = new DatabaseStoreOptions('semantic', 'semantic_');
    DatabaseSchema::install($db, $o);
    $store = new DatabaseStore($db, $o);
}
$f = $store->createCounting($n, $options);
$f->add(1);
$store->verify($n);
if ($driver === 'file') {
    $disk = new Disk($store->options);
    $io = fn ($data) => $disk->locked($data !== null, fn () => Pages::run($disk, Manifest::load($disk, $disk->folder($n)), $data !== null, fn ($p) => $data === null ? $p->read([0, 1, 2]) : $p->replace($data)));
    $good = $io(null);
    $write = $io;
} elseif ($driver === 'redis') {
    $meta = substr($r->hGet($key, 'm:semantic'), 40);
    $parts = explode('|', $meta);
    $slot = array_pop($parts);
    array_pop($parts);
    $body = implode('|', $parts);
    $good = array_map(fn ($i) => substr($r->hGet($key, "p:semantic:$i"), 40), [0, 1, 2]);
    $write = static function ($data, $case) use ($r, $key, $body, $slot) {
        $rev = $case === 'revision' ? str_repeat('0', 32) : CountingLayout::revision($data[0]);
        $value = "$body|$rev|$slot";
        $fields = ['m:semantic' => sha1($key."\0m:semantic\0".$value).$value];
        foreach ($data as $i => $bytes) {
            if (($case === 'missing_data' && $i === 2) || ($case === 'missing_directory' && $i === 1)) {
                $r->hDel($key, "p:semantic:$i");

                continue;
            }
            $binding = $body;
            if ($i === 2 && in_array($case, ['owner', 'generation'], true)) {
                $parts = explode('|', $body);
                $parts[$case === 'owner' ? 2 : 3] = $case === 'owner' ? 'other' : str_repeat('0', 32);
                $binding = implode('|', $parts);
            }
            $fields["p:semantic:$i"] = sha1($binding."\0$i\0".$bytes).$bytes;
        }
        $r->hMSet($key, $fields);
    };
} else {
    [$key,$descriptor] = $db->query('SELECT filter_id,descriptor FROM semantic_filters')->fetch(PDO::FETCH_NUM);
    $good = [];
    foreach ($db->query('SELECT payload FROM semantic_pages ORDER BY page_no')->fetchAll(PDO::FETCH_COLUMN) as $bytes) {
        $good[] = is_resource($bytes) ? stream_get_contents($bytes) : $bytes;
    }
    $write = static function ($data, $case) use ($db, $descriptor, $key) {
        $parts = explode('|', $descriptor);
        $parts[4] = $case === 'revision' ? str_repeat('0', 32) : CountingLayout::revision($data[0]);
        $body = implode('|', $parts);
        $db->prepare('UPDATE semantic_filters SET descriptor=?,checksum=?')->execute([$body, hash('sha256', $body)]);
        $db->exec('DELETE FROM semantic_pages');
        foreach ($data as $i => $bytes) {
            if (($case === 'missing_data' && $i === 2) || ($case === 'missing_directory' && $i === 1)) {
                continue;
            }
            $binding = ($case === 'owner' && $i === 2 ? 'other' : $key).($case === 'generation' && $i === 2 ? str_repeat('0', 32) : $parts[3]);
            $st = $db->prepare('INSERT INTO semantic_pages (filter_id,page_no,payload,checksum) VALUES (?,?,?,?)');
            $st->bindValue(1, $key);
            $st->bindValue(2, $i);
            $st->bindValue(3, $bytes, PDO::PARAM_LOB);
            $st->bindValue(4, hash('sha256', $binding.pack('N', $i).$bytes));
            $st->execute();
        }
    };
}
[$header,$dir,$data] = $good;
expectCount(strlen($data) === $options->byteCount);
$cases = [
    'width_binding' => [0, str_repeat("\0", 32)],
    'receipt_sequence' => [32, pack('J', 0)],
    'receipt_length' => [136, 'x'],
    'sum' => [40, pack('J', 1)],
    'nonzero' => [48, pack('N', 99999)],
    'saturated' => [52, pack('N', 1)],
    'maximum' => [70, pack('n', 16)],
];
$images = [];
foreach ($cases as $case => [$offset,$change]) {
    $images[$case] = [substr_replace($header, $change, $offset, strlen($change)), $dir, $data];
}
$bad = $data;
$bad[-1] = chr(ord($bad[-1]) | 1);
$digest = fn ($bytes) => substr(hash('sha256', $bytes, true), 0, 14);
$index = $digest($bad).substr($dir, 14);
$images['padding'] = [substr_replace($header, $digest($index), 56, 14), $index, $bad];
$images['historical_data'] = [$header, $dir, str_repeat("\0", strlen($data))];
$images['directory'] = [$header, str_repeat("\0", 4096), $data];
if ($driver !== 'file') {
    $images['revision'] = $good;
    $images['length'] = [$header, $dir, substr($data, 1)];
}
if ($driver !== 'file') {
    foreach (['owner', 'generation', 'missing_directory', 'missing_data'] as $case) {
        $images[$case] = $good;
    }
}
foreach ($images as $case => $pages) {
    $write($pages, $case);
    $observed = [];
    foreach (['open' => fn () => $store->open($n), 'stats' => fn () => $f->countingStatistics(), 'lookup' => fn () => $f->mightContain(1), 'verify' => fn () => $store->verify($n), 'mutation' => fn () => $f->add(2)] as $op => $call) {
        try {
            $call();
            $observed[$op] = 'deferred';
        } catch (CorruptFilter) {
            $observed[$op] = 'rejected';
        }
    }
    echo "SEMANTIC $driver $case ".json_encode($observed)."\n";
    expectCount($observed['verify'] === 'rejected' && $observed['lookup'] === 'rejected' && $observed['mutation'] === 'rejected');
    $write($good, 'restore');
    $store->verify($n);
    expectCount($f->mightContain(1) && $f->countingStatistics()->occurrences === 1);
}
if ($driver === 'file') {
    $dir = $disk->folder($n);
    $m = Manifest::load($disk, $dir);
    $file = $dir.'/'.$m->bank;
    $bank = file_get_contents($file);
    $original = file_get_contents($dir.'/head');
    $body = substr($original, 0, -32);
    foreach (['owner', 'generation', 'length', 'missing_directory', 'missing_data'] as $case) {
        try {
            if ($case === 'owner') {
                $other = substr_replace($body, pack('a64', 'foreign'), 136, 64);
                file_put_contents($dir.'/head', $other.hash('sha256', $other, true));
            } else {
                file_put_contents($file, match ($case) {
                    'generation' => ~$bank[0].substr($bank, 1),
                    'length' => substr($bank, 0, -1),
                    'missing_directory' => substr_replace($bank, '', 16 + 8192, 8192),
                    'missing_data' => substr($bank, 0, 16 + 16384),
                });
            }
            refused(CorruptFilter::class, fn () => $store->verify($n));
            refused(CorruptFilter::class, fn () => $f->mightContain(1));
            refused(CorruptFilter::class, fn () => $f->add(2));
            echo "SEMANTIC file $case ".json_encode(['lookup' => 'rejected', 'verify' => 'rejected', 'mutation' => 'rejected'])."\n";
        } finally {
            file_put_contents($file, $bank);
            file_put_contents($dir.'/head', $original);
        }
        $store->verify($n);
    }
}
$store->delete($n);
