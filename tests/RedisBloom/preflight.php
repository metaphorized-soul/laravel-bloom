<?php

declare(strict_types=1);
use Predis\Client;

require __DIR__.'/../Redis/bootstrap.php';

$r = redisClient('predis');
foreach (['server', 'modules'] as $section) {
    foreach (explode("\r\n", $r->executeRaw(['INFO', $section])) as $line) {
        if (preg_match('/^(redis_version:|os:|module:name=bf,)/i', $line)) {
            echo explode(',path=', $line)[0]."\n";
        }
    }
}
echo 'PHP '.PHP_VERSION.' Redis '.phpversion('redis').' Predis '.Client::VERSION." RESP2\n";
foreach (['BF.RESERVE', 'BF.INSERT', 'BF.MEXISTS', 'BF.INFO', 'BF.CARD'] as $cmd) {
    $meta = $r->executeRaw(['COMMAND', 'INFO', $cmd]);
    ensure(is_array($meta) && isset($meta[0]));
    echo "$cmd available\n";
}
foreach (['predis', 'phpredis'] as $driver) {
    $c = redisClient($driver);
    $raw = static fn (...$args) => $driver === 'predis' ? $c->executeRaw($args) : $c->rawCommand(...$args);
    foreach ([false, true] as $lua) {
        $k = 'bloom:preflight:'.bin2hex(random_bytes(16));
        $run = static fn ($cmd, ...$args) => $lua ? $raw('EVAL', "return redis.call('$cmd',KEYS[1],unpack(ARGV))", 1, $k, ...$args) : $raw($cmd, $k, ...$args);
        $frame = hex2bin('730000000200ff');
        $reserve = $run('BF.RESERVE', '0.001', 100, 'EXPANSION', 2);
        ensure($reserve === true || $reserve === 'OK');
        try {
            $insert = $run('BF.INSERT', 'NOCREATE', 'ITEMS', $frame);
            $check = $run('BF.MEXISTS', $frame);
            $info = $run('BF.INFO');
            $type = $run('TYPE');
            ensure($insert === [1] && $check === [1] && $run('BF.CARD') === 1 && is_array($info) && $info[7] === 1);
            $info = array_map(fn ($v) => is_object($v) ? (string) $v : $v, $info);
            echo json_encode(compact('driver', 'lua', 'reserve', 'insert', 'check', 'type', 'info'), JSON_THROW_ON_ERROR)."\n";
        } finally {
            ensure($raw('DEL', $k) === 1);
        }
    }
}
