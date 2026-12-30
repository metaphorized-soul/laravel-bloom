<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File {
    function fread($stream, int $size): string|false
    {
        global $read;
        if (preg_match('~/[01]$~', stream_get_meta_data($stream)['uri']) && $size > 16) {
            $read++;
        }

        return \fread($stream, $size);
    }
    function fwrite($stream, string $bytes): int|false
    {
        global $dirty;
        if (preg_match('~/[01]$~', stream_get_meta_data($stream)['uri'])) {
            $dirty++;
        }

        return \fwrite($stream, $bytes);
    }
}

namespace {
    use SunnyNath\Bloom\Core\Algorithms\ScalableBloomFilter;
    use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
    use SunnyNath\Bloom\Core\Enums\Insertion;
    use SunnyNath\Bloom\Core\ValueObjects\FilterName;
    use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
    use SunnyNath\Bloom\Core\ValueObjects\ScalableReservation;
    use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
    use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
    use SunnyNath\Bloom\Drivers\File\FileStore;
    use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
    use SunnyNath\Bloom\Drivers\Redis\RedisStore;
    use SunnyNath\Bloom\Drivers\Redis\RedisStoreOptions;

    require __DIR__.'/../../vendor/autoload.php';
    require __DIR__.'/conformance.php';
    final class PageMonitor extends PDOStatement
    {
        public function execute(?array $params = null): bool
        {
            global $read,$dirty,$sql;
            $sql++;
            if (str_contains($this->queryString, 'page_no IN')) {
                $count = substr_count(explode('page_no IN', $this->queryString)[1], '?');
                if (str_starts_with($this->queryString, 'UPDATE')) {
                    $dirty += $count;
                } else {
                    $read += $count;
                }
            }

            return parent::execute($params);
        }
    }
    [, $driver,$root,$task] = $argv;
    $read = $dirty = $sql = 0;
    if ($driver === 'file') {
        $store = new FileStore(new FileStoreOptions($root));
    } elseif ($driver === 'sqlite') {
        $db = new PDO("sqlite:$root/db");
        $db->exec('PRAGMA busy_timeout=3000');
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PageMonitor::class]);
        if ($task === 'init') {
            DatabaseSchema::install($db);
        }
        $store = new DatabaseStore($db);
    } else {
        $c = new Redis;
        $c->connect('127.0.0.1');
        $c->auth(getenv('BLOOM_UPGRADE_KEY'));
        $c->setOption(Redis::OPT_MAX_RETRIES, 0);
        $store = new RedisStore($c, new RedisStoreOptions(getenv('BLOOM_UPGRADE_SCOPE')));
    }
    $n = new FilterName('parallel');
    $o = new ScalableFilterOptions(['capacity' => 100000, 'error_rate' => 0.01, 'max_layers' => 2]);
    $d = ScalableReservation::plan($o, 2097152)->layers[0];
    $pages = static fn ($i) => array_unique(array_map(static fn ($p) => 1 + intdiv($p, 32768), ScalableBloomFilter::positions((new TypedValueEncoder)->encode($i), 0, $d)));
    $selected = [];
    for ($i = 1; count($selected) < 2; $i++) {
        ensureScaled($i < 1000);
        if (! array_intersect($pages($i), $pages(0))) {
            $selected[$i] = $pages($i);
        }
    }
    $values = [0, array_key_first($selected)];
    if ($task === 'init') {
        $store->createScalable($n, $o);
        echo "Disjoint $driver ".json_encode([$pages(0), $pages($values[1])])."\n";
    } elseif ($task === 'verify') {
        $f = $store->open($n);
        ensureScaled($f->mightContainMany($values) === [true, true]);
        $store->verify($n);
        $store->delete($n);
        $store->createScalable($n, new ScalableFilterOptions(['capacity' => 2701, 'error_rate' => 0.000001, 'max_layers' => 3]));
        $store->rebuild($n, range(1, 8103));
        $f = $store->open($n);
        foreach (['rollover' => fn () => $f->add(8104), 'hit' => fn () => $f->check(1), 'miss' => fn () => $f->check(-1), 'verify' => fn () => $store->verify($n)] as $op => $fn) {
            $sql = $read = $dirty = 0;
            if (isset($c)) {
                $before = $c->info('commandstats');
            }
            $fn();
            if (isset($c)) {
                $after = $c->info('commandstats');
                $delta = static function (string $cmd, string $field = 'calls') use ($before, $after) {
                    $extract = static function ($info) use ($cmd, $field) {
                        preg_match('/\b'.$field.'=(\d+)/', $info['cmdstat_'.$cmd] ?? '', $match);

                        return (int) ($match[1] ?? 0);
                    };

                    return $extract($after) - $extract($before);
                };
                echo "MPredis,$op,".$delta('evalsha').','.$delta('evalsha', 'usec').','.$delta('hset')."\n";
            } else {
                echo "MPio,$driver,$op,$read,$dirty,$sql\n";
            }
        }
        $store->delete($n);
    } else {
        $f = $store->open($n);
        touch("$root/start$task");
        $deadline = time() + 30;
        while (! is_file("$root/go")) {
            ensureScaled(time() < $deadline);
            usleep(1000);
        }
        ensureScaled($f->add($values[(int) $task]) === Insertion::Changed);
        echo "ack $driver ".$values[(int) $task]."\n";
    }
}
