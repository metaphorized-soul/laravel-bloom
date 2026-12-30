"""Independent high-precision plans and per-layer known answers."""
import json
from decimal import Decimal as D
from itertools import product
from math import comb
from pathlib import Path
from reference_r1 import shape, sample

rows = []
for n, p, g, r in product([1, 2, 10, 50, 100, 1000, 100000, 1000000],
                           [.1, .01, .001, .0001, .000001], [2, 3, 4], [.25, .5, .75, .9]):
    total = D(0)
    bits = size = 0
    for i in range(4):
        budget = D.from_float(p) * (1-D.from_float(r)) * D.from_float(r)**i
        if budget < D.from_float(1e-9):
            break
        total += budget
        assert abs(total-D.from_float(p)*(1-D.from_float(r)**(i+1))) < D('1e-80')
        assert total <= D.from_float(p)
        capacity = n*g**i
        m, k, estimate = shape(capacity, float(budget))
        bits += m
        size += (m+7)//8
        rows.append([n, p, g, r, i, capacity, float(budget), float(total), m, k, estimate, bits, size])

vectors = []
occupied = []
aggregate = D(0)
for i, frame in enumerate([b'i\0\0\0\1' + b'1', b's\0\0\0\1' + b'1', b's\0\0\0\3\0\xffx']):
    domain = b'SBF\x01'+i.to_bytes(4, 'big')
    m, k, _ = shape(10*2**i, .001/2**(i+1))
    positions, _ = sample(domain + frame, m, k)
    vectors.append([frame.hex(), positions])
    mask = set()
    for value in range(10*(2**i-1), 10*(2**(i+1)-1)):
        raw = str(value).encode()
        typed = b'i'+len(raw).to_bytes(4, 'big')+raw
        mask.update(sample(domain+typed, m, k)[0])
    occupied.append(len(mask))
    aggregate += D(comb(len(mask), k))/comb(m, k)
assert 2**46*2 > 2**47-1 and 2**64 > 2**63-1
assert float(D('1e-300')**2) == 0 and D('0.001')*D('0.5')**20 < D('1e-9')
data = [rows, vectors, occupied, float(aggregate)]
path = Path(__file__).parent/'Fixtures'/'scalable.json'
if '--emit' in __import__('sys').argv:
    print(json.dumps(data, separators=(',', ':')))
else:
    assert json.loads(path.read_bytes()) == data
    print('Scalable Decimal plans', len(rows), 'vectors', len(vectors), 'occupancy', occupied)
