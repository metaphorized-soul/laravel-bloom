"""Standalone oracle. Run with --generate to print canonical JSON."""
from contextlib import redirect_stdout
from io import StringIO
import json
from math import comb
from pathlib import Path
import sys
with redirect_stdout(StringIO()):
    from reference_r1 import shape, sample


def mask(v, m, k):
    raw = str(v).encode() if isinstance(v, int) else bytes.fromhex(v)
    frame = (b'i' if isinstance(v, int) else b's') + len(raw).to_bytes(4, 'big') + raw
    indexes = sample(frame, m, k)[0]
    assert len(set(indexes)) == k
    return indexes


def packed(a, w):
    if w == 4:
        return bytes((x << 4) | y for x, y in zip(a[::2], a[1::2]+[0]))
    return b''.join(x.to_bytes(w//8, 'big') for x in a)


plans = []
steps = []
for w in (4, 8, 16):
    for n, p in [(1,.001), (1,1e-9), (2,.01), (10,.01), (1000000,.001), (2**47-1,.9)]:
        m,k,rate = shape(n,p)
        plans.append([n,p,w,m,k,rate,(m*w+7)//8,2**w-1])
    m,k,_ = shape(10,.01)
    a = [0]*m
    for op, v in [('+',v) for v in [1,'31',0,'30','','00ff','e29883','3031',1]] + [('-',1),('-',1),('-',-1)]:
        ids = mask(v,m,k)
        before = a.copy()
        delta = 1 if op == '+' else -1
        ok = all(0 <= a[i]+delta < 2**w for i in ids)
        if ok:
            for i in ids:
                a[i] += delta
        else:
            assert before == a
        b = sum(x>0 for x in a)
        steps.append([w,op,v,ids,ok,packed(a,w).hex(),b,sum(a),comb(b,k)/comb(m,k)])
    full = [2**w-1]*3
    assert any(x+1 >= 2**w for x in full)
    assert packed(full,w).hex() == 'f'*(3*w//4)+('0' if w==4 else '')
m,k,_ = shape(1,.1)
real = mask(1,m,k)
fake = next(v for v in range(2,10000) if set(mask(v,m,k)) == set(real))
a = [int(i in real) for i in range(m)]
for i in mask(fake,m,k):
    a[i] -= 1
assert not any(a)
fixture = json.dumps([plans,steps,[m,k,real,fake]], separators=(',',':'))
if '--generate' in sys.argv:
    print(fixture)
else:
    assert (Path(__file__).parent/'Fixtures/counting.json').read_text().strip() == fixture
    print('Counting Decimal plans',len(plans),'images',len(steps),'intentional misuse',real,fake)
