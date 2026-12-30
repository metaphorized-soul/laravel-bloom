<?php

declare(strict_types=1);
require __DIR__.'/../Redis/bootstrap.php';
$r = redisClient('predis');
$source = file_get_contents(__DIR__.'/../../src/Drivers/RedisBloom/native.lua');
$helper = substr($source, 0, strpos($source, 'local function run()'));
foreach (["{err='ERR non scaling filter is full'}", "{ok='filter full'}", "'Filter is full'", "'ERR filter full'", "{err='allocation failed'}", "'disk full'", "'fulltext'", 'false', 'nil', '0', '1'] as $i => $item) {
    $got = $r->executeRaw(['EVAL', $helper." local ok,res=pcall(normalize,{1,$item},true,2); if ok then return res end return {'corrupt'}", 0]);
    ensure($got[0] === match (true) {
        $i < 4 => 'full',$i < 7 => 'partial',$i < 9 => 'corrupt',default => 'ok'
    });
    echo json_encode([$item, $got])."\n";
}
foreach (['predis', 'phpredis'] as $driver) {
    $c = redisClient($driver);
    foreach (['direct', 'call', 'pcall'] as $mode) {
        $key = 'responses:'.bin2hex(random_bytes(16));
        $raw = function (...$a) use ($c, $driver) {
            if ($driver === 'predis') {
                return $c->executeRaw($a);
            }
            $c->clearLastError();

            return $c->rawCommand(...$a);
        };
        $insert = function (...$args) use ($mode, $raw, $key, $c, $driver) {
            $cmd = ['BF.INSERT', $key, 'NOCREATE', 'ITEMS', ...$args];
            $res = $mode === 'direct' ? $raw(...$cmd) : $raw('EVAL', "local t=redis.$mode('BF.INSERT',KEYS[1],'NOCREATE','ITEMS',unpack(ARGV)); return cjson.encode(t)", 1, $key, ...$args);
            if (is_array($res)) {
                $res = array_map(fn ($v) => is_object($v) ? [$v::class, (string) $v] : $v, $res);
            }
            echo json_encode([$driver, $mode, $args, $res, $driver === 'phpredis' ? $c->getLastError() : null], JSON_THROW_ON_ERROR)."\n";
        };
        $insert('missing');
        ensure($r->executeRaw(['SET', $key, 'wrong', 'NX']) === 'OK');
        $insert('wrong');
        $r->del($key);
        ensure($r->executeRaw(['BF.RESERVE', $key, '0.000001', 3, 'NONSCALING']) === 'OK');
        try {
            $insert('a');
            $insert('a');
            $insert('b', 'a', 'b', 'c', 'd', 'e');
            $insert('e');
            $insert('a');
            $bits = $raw('BF.MEXISTS', $key, 'a', 'b', 'c', 'd', 'e');
            $info = $r->executeRaw(['BF.INFO', $key]);
            $card = $raw('BF.CARD', $key);
            ensure($bits === [1, 1, 1, 0, 0] && $card === 3 && $info[7] === 3);
            echo json_encode([$bits, $card, array_map(fn ($v) => is_object($v) ? (string) $v : $v, $info)])."\n";
        } finally {
            $r->del($key);
        }
    }
}
