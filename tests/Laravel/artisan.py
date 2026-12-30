"""Run only inside a disposable integration consumer."""
import json
import os
from pathlib import Path
import secrets
import select
import subprocess as sp
import sys

major = sys.argv[1]
assert major in ('10', '11', '12', '13')
client = sys.argv[2] if len(sys.argv) > 2 else ''
os.environ.update(CLI_SCOPE='c' + secrets.token_hex(5), CLI_CLIENT=client)
root = Path(__file__).resolve().parents[2]
os.chdir(root / '.build' / ('consumer-' + major))
bootstrap = Path('bootstrap/app.php')
original = bootstrap.read_text()
config = Path('config/bloom.php')
assert not config.exists()
launch = ['php', 'artisan']
count = 0


def run(*args, code=0, content=b'', install=''):
    global count
    p = sp.run(launch + list(args), input=content, capture_output=True, timeout=45,
               env=dict(os.environ, CLI_INSTALL=install))
    count += 1
    assert b'secret-canary' not in p.stdout + p.stderr
    if p.returncode != code:
        raise RuntimeError((args[0], driver, count, p.returncode, code, 'JSON' if b'"schema"' in p.stdout else 'no JSON'))
    assert b'\x1b' not in p.stdout or '--json' not in args
    return p.stdout


def call(action, *args, code=0, content=b''):
    command = 'bloom:' + action
    reply = json.loads(run(command, '--json', *(['--driver=' + driver] if driver else []),
                           *args, code=code, content=content))
    assert reply['schema'] == 1 and reply['command'] == command
    assert reply['success'] == (code in (0, 3)) == (reply['error'] is None)
    return reply


def prompt(action, mutation):
    global count
    with sp.Popen(launch + ['bloom:' + action, 'users', '--driver=' + driver],
                  stdin=sp.PIPE, stdout=sp.PIPE, stderr=sp.STDOUT) as p:
        count += 1
        try:
            assert select.select([p.stdout], [], [], 20)[0]
            assert (driver + '/users').encode() in os.read(p.stdout.fileno(), 4096)
            mutation()
            out = p.communicate(b'yes\n', timeout=30)[0]
            assert p.returncode == 1 and b'secret-canary' not in out
            return out
        finally:
            if p.poll() is None:
                p.kill()


def damage():
    if driver == 'file':
        head, = directory.glob('s*/f*/head')
        head.write_bytes(b'corrupt')
    else:
        os.environ['CLI_DAMAGE'] = driver
        try:
            run('list')
        finally:
            del os.environ['CLI_DAMAGE']


def races():
    def replace():
        call('delete', 'users', '--force')
        call('create', 'users')
        call('add', 'users', 'winner')

    call('create', 'users')
    for action in ['clear', 'delete']:
        assert b'generation changed' in prompt(action, replace)
        call('check', 'users', 'winner')
        assert b'generation changed' in prompt(action, lambda: call('delete', 'users', '--force'))
        call('create', 'users')
    prompt('delete', damage)
    call('check', 'users', 'winner', code=1)
    call('clear', 'users', '--force', code=1)
    print('Conditional prompt and corruption OK', major, driver, client, flush=True)


def lifecycle():
    checks = call('doctor')['data']['checks']
    assert 'FAIL' not in checks
    if client:
        assert checks['noeviction'] == 'PASS'
    if driver != 'redisbloom':
        assert checks['portable_scalable'] == 'PASS'
        assert checks['portable_counting'] == 'PASS'
        call('create','counted','--counter-bits=3',code=2)
        call('create','counted','--counter-bits=4','--scalable',code=2)
        call('create','counted','--counter-bits=4','--capacity=100')
        for _ in range(2):
            call('add','counted','alice')
        info=call('info','counted')['data']
        assert info['type']=='counting' and info['occurrences']==2 and info['revision']==2
        call('clear','counted','--force')
        assert call('info','counted')['data']['occurrences']==0
        call('delete','counted','--force')
        call('create','scaled','--growth-factor=2',code=2)
        call('create','scaled','--scalable','--capacity=1','--growth-factor=2','--tightening-ratio=0.5','--max-layers=4')
        for v in ['a','b','c','d']:
            call('add','scaled',v)
        detail=call('info','scaled','--layers')['data']
        assert detail['type']=='scalable' and detail['layer_count']==len(detail['layers'])==3
        assert detail['reserved_layer_count']==4 and detail['remaining_reserved_layers']==1
        assert detail['reservation_bytes']==4096+detail['reserved_bitmap_bytes']
        assert detail['can_expand'] and detail['logical_remaining_bytes']==detail['remaining_bytes']
        assert call('list')['data']['names']==['scaled']
        assert call('create','single','--scalable','--capacity=1','--max-layers=1')['warnings']
        limited=call('info','single')
        assert limited['warnings'] and not limited['data']['can_expand'] and not limited['data']['rollover_required']
        call('add','single','value')
        assert call('info','single')['data']['rollover_required']
        call('delete','single','--force')
        call('create','sat','--scalable','--capacity=2','--error-rate=0.9','--tightening-ratio=0.1','--max-layers=2')
        for value in ['0','3']:
            call('add','sat',value,'--type=int')
        saturated=call('info','sat')
        assert saturated['data']['saturated'] and not saturated['data']['can_expand'] and saturated['warnings']
        call('delete','sat','--force')
        call('check','scaled','a')
        call('clear','scaled','--force')
        call('check','scaled','a',code=3)
        call('delete','scaled','--force')
    call('check', 'users', 'secret-canary', code=1)
    assert call('list')['data']['names'] == []
    call('create', 'users', '--capacity=10000', '--error-rate=1e-3')
    call('check', 'users', '1', code=3)
    assert call('add', 'users', '1')['data']['result'] == 'Changed'
    assert call('add', 'users', '1')['data']['result'] == 'Unchanged'
    call('create', 'users', code=1)
    call('check', 'users', '1')
    assert call('list')['data']['names'] == ['users']
    data = call('info', 'users')['data']
    assert data['requested_capacity'] == 10000 and data['requested_error_rate'] == .001
    assert ('native_items' in data and 'bits' not in data) if driver == 'redisbloom' else data['occupied_bits'] > 0
    call('clear', 'users', code=1)
    call('check', 'users', '1')
    call('clear', 'users', '--force')
    call('check', 'users', '1', code=3)
    call('delete', 'users', '--force')
    call('delete', 'users', '--force', code=1)
    call('create', 'users')
    call('check', 'users', '1', code=3)
    call('delete', 'users', '--force')
    if major == '12':
        races()
    print('Artisan lifecycle OK', major, driver, client, flush=True)


driver = ''
try:
    bootstrap.write_text(original.replace('return $app;', "require __DIR__.'/../../../tests/Laravel/consoleFixture.php';\nreturn $app;"))
    config.write_text("""<?php
$c=require __DIR__.'/../../../config/bloom.php';
$c['drivers']['file']['path']=storage_path(getenv('CLI_SCOPE'));
foreach (['rediss','Test_1-X','test_1-X','legacy','race'] as $key) {
    $c['drivers'][$key]=['driver'=>$key];
}
$c['drivers']['invalid']=['driver'=>'bad!'];
$c['drivers']['broken']=['driver'=>'broken'];
$c['drivers']['example']=['driver'=>'example'];
$c['filters']['routed']=['driver'=>'file','capacity'=>123];
return $c;
""")
    run('config:cache')
    if client:
        for driver in ['redis', 'redisbloom']:
            lifecycle()
    else:
        directory = Path('storage') / os.environ['CLI_SCOPE']
        assert b'bloom:doctor' in run('list')
        assert b'--type' in run('bloom:add', '--help')
        assert call('create', 'a')['warnings']
        call('info', 'a', code=1)
        call('create', 'a', '--driver=example')
        call('check', 'a', 'secret-canary', '--driver=broken', code=1)
        for key in ['broken', 'Test_1-X']:
            checks = call('doctor', '--driver=' + key)['data']['checks']
            assert checks['registration'] == 'PASS' and checks['custom_store'] == 'UNKNOWN'
        assert not Path('invoked').exists()
        for key in ['rediss', 'test_1-X']:
            bad = call('doctor', '--driver=' + key, code=1)
            assert bad['error']['code'] == 'diagnostic_failed'
            assert bad['data']['checks']['configuration'] == 'FAIL'
        for key in ['invalid', 'missing']:
            call('doctor', '--driver=' + key, code=2)
        call('list', '--driver=missing', code=2)
        call('delete', '*', '--force', code=2)
        call('info', b'\xff', code=2)
        call('add', 'a', '--unknown=secret-canary', code=2)
        for arg in ['--capacity=', '--capacity', '--capacity=0', '--capacity=12a', '--capacity=9223372036854775808',
                    '--error-rate=NaN', '--error-rate=1e999', '--error-rate=', '--error-rate=1', '--error-rate=-1']:
            call('create', 'bad', arg, code=2)
        call('doctor', '--driver=file')
        assert not directory.exists()
        call('create', 'legacy', '--driver=legacy')
        call('add', 'legacy', 'winner', '--driver=legacy')
        for action in ['clear', 'delete']:
            assert call(action, 'legacy', '--driver=legacy', '--force', code=1)['error']['code'] == 'unsupported'
            call('check', 'legacy', 'winner', '--driver=legacy')
            assert call(action, 'legacy', '--driver=race', '--force', code=1)['error']['code'] == 'stale'
            call('check', 'legacy', 'winner', '--driver=legacy')
        call('delete', 'legacy', '--driver=file', '--force')
        call('create', 'routed')
        assert call('info', 'routed')['data']['requested_capacity'] == 123
        for v in ['1', '0', '', '   ', '🌱', '001', b'\xff']:
            call('add', 'routed', v)
            call('check', 'routed', v)
        for v in ['1', '0']:
            call('add', 'routed', v, '--type=int')
            call('check', 'routed', v, '--type=int')
        for arg in ['--type=float', '--type=int', '--stdin']:
            call('add', 'routed', '01', arg, code=2)
        for action in ('add', 'check'):
            call(action, 'routed', '--stdin', content=b'secret-canary\x00\xff\n')
        for action in ['add', 'check']:
            for v in ['-1', '-9223372036854775808', '9223372036854775807']:
                call(action, '--type=int', '--', 'routed', v)
            for value in [b'', b'x' * 1048576]:
                call(action, 'routed', '--stdin', content=value)
        before = call('info', 'routed')['data']
        for v in ['-9223372036854775809', '9223372036854775808']:
            call('add', '--type=int', '--', 'routed', v, code=2)
        call('add', 'routed', '--stdin', content=b'x' * 1048577, code=2)
        call('add', 'routed', code=2)
        call('add', 'routed', 'secret-canary', '--type', code=2)
        assert before == call('info', 'routed')['data']
        run('bloom:clear', 'routed', '-n', code=1)
        run('bloom:delete', 'routed', content=b'\n', code=1)
        with sp.Popen(launch + ['bloom:delete', 'routed'], stdin=sp.PIPE, stdout=sp.PIPE, stderr=sp.STDOUT) as p:
            assert select.select([p.stdout], [], [], 15)[0]
            assert b'file/routed' in os.read(p.stdout.fileno(), 4096)
            call('clear', 'routed', '--force')
            call('add', 'routed', 'retained')
            out = p.communicate(b'yes\n', timeout=15)[0]
            assert p.returncode == 1 and b'generation changed' in out
        call('check', 'routed', 'retained')
        run('bloom:delete', 'routed', content=b'yes\n')
        driver = 'file'
        lifecycle()
        assert not Path('cli.sqlite').exists()
        assert call('doctor', '--driver=sqlite', code=1)['data']['checks']['sqlite_path'] == 'FAIL'
        assert not Path('cli.sqlite').exists()
        Path('cli.sqlite').touch()
        for driver in ['sqlite'] + (['postgres', 'mysql', 'mariadb'] if os.getenv('BLOOM_TEST_USER') else []):
            call('doctor', code=1)
            run('list', install=driver)
            lifecycle()
    print('Artisan processes OK', major, client or 'local', count + 1)
finally:
    bootstrap.write_text(original)
    config.unlink(missing_ok=True)
    Path('bootstrap/cache/config.php').unlink(missing_ok=True)
