<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\File\Disk;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Drivers\File\Manifest;
use SunnyNath\Bloom\Drivers\Memory\MemoryStore;

require __DIR__.'/bootstrap.php';
$name = new FilterName('diagnostic');
$fixtures = [];
foreach ([1 => 113, 10 => 232, 100 => 195, 1000 => null, 100000 => 202, 1000000 => null] as $n => $expected) {
    $count = min($n, 100000);
    $options = new FilterOptions(['capacity' => $n]);
    $standard = StandardBloomFilter::create($name, $options);
    $memory = new MemoryStore;
    $file = new FileStore(new FileStoreOptions(dirname(__DIR__, 2).'/.build', bin2hex(random_bytes(8))));
    $db = new PDO('sqlite::memory:');
    DatabaseSchema::install($db);
    $sql = new DatabaseStore($db);
    $redis = redisStore();
    $f = $redis->create($name, $options);
    $all = [$memory->create($name, $options), $file->create($name, $options), $sql->create($name, $options), $f];
    $values = range(0, $count - 1);
    $insert = $standard->addMany($values);
    $checks = $standard->checkMany($values);
    foreach ($all as $handle) {
        ensure($insert === $handle->addMany($values));
        ensure($standard->statistics() == $handle->statistics() && $checks === $handle->checkMany($values));
    }
    $image = $standard->snapshot();
    ensure($image === (new ReflectionProperty($all[0], 'generation'))->getValue($all[0])->get()->engine->snapshot());
    ensure($image === implode('', $db->query('SELECT payload FROM bloom_pages ORDER BY page_no')->fetchAll(PDO::FETCH_COLUMN)));
    $folder = (new Disk($file->options))->folder($name);
    $head = Manifest::load(new Disk($file->options), $folder);
    $data = file_get_contents($folder.'/'.$head->bank);
    $bytes = '';
    for ($i = 0; $i < $head->count(); $i++) {
        $len = min(4096, strlen($image) - $i * 4096);
        $bytes .= substr($data, 16 + 8192 * $i + ord($head->table[$i * 33]) * $len, $len);
    }
    ensure($image === $bytes);
    $key = $redis->options->key();
    $fields = redisClient()->hgetall($key);
    $bytes = '';
    for ($i = 0; isset($fields["p:diagnostic:$i"]); $i++) {
        $bytes .= substr($fields["p:diagnostic:$i"], 40);
    }
    ensure($bytes === $image);
    $redis->verify($name);
    if ($n <= 100) {
        $fixtures[] = [$key, $fields['m:diagnostic'], bin2hex($fields['p:diagnostic:0'])];
    }
    $fp = 0;
    ensure(! in_array(false, $f->mightContainMany($values), true));
    for ($i = $count; $i < $count + 200000; $i += 4000) {
        $probe = range($i, $i + 3999);
        $result = $f->mightContainMany($probe);
        ensure($result === $standard->mightContainMany($probe));
        $fp += array_sum($result);
    }
    ensure($expected === null || $expected === $fp);
    echo "$n count $count fp $fp fn 0 occupied ".$f->statistics()->occupiedBitCount.' bytes '.strlen($image)."\n";
    $redis->delete($name);
    $file->delete($name);
    if ($n === 100) {
        file_put_contents(dirname(__DIR__, 2).'/.build/redis-vectors.json', json_encode($fixtures, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
    }
}
