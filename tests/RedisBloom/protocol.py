"""Supplementary direct RESP3 observations with redis-py 6.4."""
import os
import secrets
import redis

c = redis.Redis(host='127.0.0.1', port=int(os.environ['BLOOM_REDIS_PORT']),
                password=os.getenv('BLOOM_REDIS_TEST_PASSWORD'), protocol=3)
key = 'resp3:' + secrets.token_hex(16)
cmd = c.execute_command
assert cmd('HELLO', 3)[b'proto'] == 3
for state in ('missing', 'wrong'):
    if state == 'wrong':
        assert c.set(key, 'wrong', nx=True)
    try:
        cmd('BF.INSERT', key, 'NOCREATE', 'ITEMS', 'a')
        raise AssertionError(state)
    except redis.ResponseError as exc:
        print(state, repr(exc))
    if state == 'wrong':
        c.delete(key)
assert cmd('BF.RESERVE', key, '0.000001', 3, 'NONSCALING')
try:
    for values in ('a', 'a', 'babcde', 'e', 'a'):
        print(values, repr(cmd('BF.INSERT', key, 'NOCREATE', 'ITEMS', *values)))
    bits = cmd('BF.MEXISTS', key, *'abcde')
    print(bits, cmd('BF.INFO', key), cmd('BF.CARD', key))
    assert bits == [True, True, True, False, False]
finally:
    c.delete(key)
