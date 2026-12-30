<?php

declare(strict_types=1);

use Predis\Client;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStore;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;

require __DIR__.'/../Redis/bootstrap.php';

// Inject inside the actual Lua script. Require proof the selected point ran.
final class Boundary extends Client
{
    public array $keys = [];

    public bool $hit = false;

    public string $op = '';

    public string $line = '';

    public bool $after = false;

    public function executeRaw(array $arguments, &$error = null)
    {
        if ($arguments[10] !== $this->op || ($this->op === 'delete' && $arguments[12] === '')) {
            return parent::executeRaw($arguments, $error);
        }
        $this->keys = array_slice($arguments, 3, 7);
        $script = file_get_contents(__DIR__.'/../../src/Drivers/RedisBloom/native.lua');
        ensure(substr_count($script, $this->line) === 1);
        $fail = " error('injected') ";
        $arguments[0] = 'EVAL';
        $first = explode("\n", $this->line)[0];
        $arguments[1] = str_replace($this->line, $this->after ? substr_replace($this->line, $fail, strlen($first), 0) : $fail.$this->line, $script);
        $arguments[1] = str_replace('local message=tostring(result):lower()', "if tostring(result):find('injected') then return {'injected'} end; local message=tostring(result):lower()", $arguments[1]);
        $result = parent::executeRaw($arguments, $error);
        $this->hit = $result === ['injected'];

        return $result;
    }
}

$n = new FilterName('users');
foreach ([
    'create' => ['claim(a,new)', "reserve(destination,new)\n            local reply=inspect(destination,new)", 'local reply=inspect(destination,new)', "publish(new)\n            return reply"],
    'begin' => ["call('SET',lease,nextBody,'PX',300000)", 'reserve(stage,new)', "valid(call('PEXPIRE',stage,300000)==1)"],
    'fill' => ["values=redis.pcall('BF.INSERT',key,'NOCREATE','ITEMS',unpack(ARGV,8))"],
    'add' => ["call('HSET',cat,'m:'..name,record(h))", "values=redis.pcall('BF.INSERT',key,'NOCREATE','ITEMS',unpack(ARGV,8))"],
    'clear' => ["claim(spare,new)\n        reserve(destination,new)", "reserve(destination,new)\n    else", "publish(new)\n    call('DEL',active,payload)", "call('DEL',active,payload)\n    if op=='commit' then call('DEL',lease) end"],
    'commit' => ["claim(spare,new)\n        valid(call('RENAMENX',stage,destination)==1)", "valid(call('RENAMENX',stage,destination)==1)", "valid(call('PERSIST',destination)==1)", "publish(new)\n    call('DEL',active,payload)", "call('DEL',active,payload)\n    if op=='commit' then call('DEL',lease) end", "if op=='commit' then call('DEL',lease) end"],
    'delete' => ["call('HDEL',cat,'m:'..name,'s:'..h.slot)", "call('DEL',active,payload)\n        return {'ok'}"],
] as $op => $lines) {
    foreach ($lines as $line) {
        foreach ([false, true] as $after) {
            $o = new RedisBloomStoreOptions(bin2hex(random_bytes(10)));
            $c = new Boundary(redisClient('predis')->getConnection());
            $s = new RedisBloomStore($c, $o);
            $f = null;
            if ($op !== 'create') {
                $f = $s->create($n);
                $f->add('old');
                $previous = $f->nativeInfo();
            }
            $c->op = $op;
            $c->line = $line;
            $c->after = $after;
            rejects(StorageFailure::class, fn () => match ($op) {
                'create' => $s->create($n),
                'add' => $f->add('new'),
                'delete' => $s->delete($n),
                'clear' => $s->clear($n),
                default => $s->rebuild($n, ['new'])
            });
            ensure($c->hit);
            $fresh = new RedisBloomStore(redisClient('phpredis'), $o);
            [$cat,$a,$b,$stage,$lease,$old,$dest] = $c->keys;
            $r = redisClient();
            $state = array_map(fn ($k) => $r->pttl($k), $c->keys);
            echo json_encode([$op, strtok($line, "\n"), $after, $state, $r->hlen($cat)])."\n";
            if ($op === 'begin') {
                ensure(! $r->exists($stage, $lease));
            }
            if (($op === 'delete' && ($after || str_starts_with($line, "call('DEL'"))) ||
                ($op === 'create' && ! ($after && str_starts_with($line, 'publish')))) {
                ensure(! $r->exists(...$c->keys) && ! $fresh->exists($n));
                $fresh->create($n)->add('reused');
                ensure($fresh->open($n)->mightContain('reused'));

                continue;
            }
            ensure($r->exists($a, $b) === 1 && $r->hlen($cat) === 2);
            $live = $fresh->open($n);
            if ($op !== 'create') {
                $changed = in_array($op, ['commit', 'clear'], true) && (($after && str_starts_with($line, 'publish')) || str_starts_with($line, 'if') || str_starts_with($line, "call('DEL'"));
                if (in_array($op, ['commit', 'clear'], true)) {
                    ensure($r->pttl($changed ? $old : $dest) === -2);
                    ensure($r->pttl($changed ? $dest : $old) === -1);
                }
                ensure(($live->nativeInfo()->generation !== $previous->generation) === $changed);
                ensure($changed && $op === 'clear' ? $live->nativeInfo()->items === 0 : $live->mightContain($changed ? 'new' : 'old'));
                if ($op === 'add' && ($after || str_starts_with($line, 'values'))) {
                    ensure($live->nativeInfo()->revision !== $previous->revision);
                }
                if ($op === 'add' && $after && str_starts_with($line, 'values')) {
                    ensure($live->mightContain('new'));
                }
            }
            $live->add('recovery');
            ensure((new RedisBloomStore(redisClient(), $o))->open($n)->mightContain('recovery'));
        }
    }
    echo "$op boundary faults OK\n";
}
