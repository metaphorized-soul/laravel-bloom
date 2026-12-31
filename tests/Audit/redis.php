<?php

declare(strict_types=1);

require __DIR__.'/../Redis/bootstrap.php';

ensure(getenv('BLOOM_AUDIT_DISPOSABLE') === 'yes');
$r = redisClient('phpredis');
$key = 'bloom015:'.bin2hex(random_bytes(16));
$payload = str_repeat('p', 4136);
$script = <<<'LUA'
local count=tonumber(ARGV[1])
if redis.call('hlen',KEYS[1])~=count then return -1 end
for i=1,count do
 if redis.call('hstrlen',KEYS[1],'p:'..i)~=4136 then return -1 end
end
return count
LUA;
try {
    $old = 0;
    foreach ([128, 512, 1024, 2048, 4096, 8192, 16384, 32768] as $kb) {
        $count = intdiv($kb, 4);
        $start = hrtime(true);
        for ($i = $old + 1; $i <= $count; $i += 32) {
            $fields = [];
            for ($j = $i; $j < $i + 32; $j++) {
                $fields['p:'.$j] = $payload;
            }
            ensure($r->hMSet($key, $fields));
        }
        $write = hrtime(true) - $start;
        $old = $count;
        $times = [];
        for ($i = 0; $i < 30; $i++) {
            $start = hrtime(true);
            ensure($r->eval($script, [$key, $count], 1) === $count);
            $times[] = hrtime(true) - $start;
        }
        sort($times);
        echo implode(',', ['AUDIT scale', $argv[1], $kb, $r->rawCommand('MEMORY', 'USAGE', $key), $r->info('memory')['used_memory'], $write, ($times[14] + $times[15]) / 2, $times[28], max($times), memory_get_peak_usage()])."\n";
    }
    $r->hDel($key, 'p:1');
    ensure($r->eval($script, [$key, $count], 1) === -1);
} finally {
    $r->del($key);
}
