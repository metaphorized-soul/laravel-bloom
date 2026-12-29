"""Independent fixture builder. Run with --write only when reviewing a format change."""
import json
import sys
from decimal import Decimal as D, getcontext
from math import gcd
from pathlib import Path
from xxhash import xxh64

getcontext().prec = 90
limit = 2**47 - 1
moduli = [1, 2, 3, 7, 8, 31, 64, 255, 256, 257, 1009, 65536, limit-1, limit]
digests = [0, 1, 2**63-1, 2**63, 2**64-1]
data = dict(reduction=[], vectors=[], sizing=[])
for d in digests:
    for m in moduli:
        data["reduction"].append([d.to_bytes(8, "big").hex(), m, d % m])


def choose(d, m):
    if m == 1:
        return 0, 0
    for attempt in range(256):
        raw = d if not attempt else xxh64(b"\x02"+d+bytes([attempt])).digest()
        step = int.from_bytes(raw, "big") % m
        if gcd(step, m) == 1:
            return step, attempt
    return (m-1 if d[-1] & 1 else 1), 256


values = [b"", b"demo@example.org", b"1", 1, b"01", -1, 0, b"a\0b", b"\x80\xff",
          b"\xc3\x28\xff", "東京🌱".encode(), b"550e8400-e29b-41d4-a716-446655440000",
          -2**63, 2**63-1, b"0", b"-1", b" A ", b"a"*80]
for i, value in enumerate(values):
    m = [1, 1009, 8, 8, 31, 64, 3, 255, 256, 257, 210, 65536, limit, limit-1, 2, 7, 30, 1437764][i]
    k = min(m, 10)
    integer = isinstance(value, int)
    payload = str(value).encode() if integer else value
    frame = (b"i" if integer else b"s")+len(payload).to_bytes(4, "big")+payload
    domains = [bytes([j])+frame for j in range(2)]
    first, second = map(xxh64, domains)
    start = first.intdigest() % m
    step, retries = choose(second.digest(), m)
    data["vectors"].append(dict(kind="int" if integer else "hex", value=str(value) if integer else value.hex(),
        encoder="typed-v1", encoded=frame.hex(), profile="xxh64-double-v1",
        domains=[x.hex() for x in domains], digests=[first.hexdigest(), second.hexdigest()],
        bits=m, hashes=k, start=start, step=step, retries=retries,
        positions=[(start+j*step) % m for j in range(k)]))

for n, p in [(1,.1),(10,.01),(100000,.001),(1000000,.001),(10000000,.0001),
             (1,1e-50),(12345,.9999999999999999),(1000,1e-12),(limit,.9)]:
    # Exhaust every permitted k instead of using the PHP optimum shortcut.
    prob = D.from_float(p)
    def required(k):
        root = (prob.ln()/k).exp()
        return max(k, int((-D(k*n)/(1-root).ln()).to_integral_value(rounding="ROUND_CEILING")))
    bits, k = min((required(k), k) for k in range(1,65))
    rate = (1-(-D(n*k)/bits).exp())**k
    data["sizing"].append([n, p, bits, k, float(rate)])

path = Path(__file__).parent/"Fixtures"/"portable-v1.json"
if "--write" in sys.argv:
    path.parent.mkdir(exist_ok=True)
    path.write_bytes((json.dumps(data, indent=2)+"\n").encode())
if json.loads(path.read_bytes()) != data:
    raise SystemExit("Fixture mismatch")
print({key: len(rows) for key, rows in data.items()})
print(data["sizing"])

if "--study" in sys.argv:
    from collections import Counter
    for m in (257, 1009, 1024, 2310, 30030):
        hits, steps, retries = Counter(), Counter(), Counter()
        duplicates = 0
        for i in range(5000):
            digits = str(i).encode()
            for tag, payload in [(b"i", digits), (b"s", digits), (b"s", b"user"+digits+b"@example.org"),
                                 (b"s", i.to_bytes(4, "big")), (b"s", b"A"*64+digits)]:
                frame = tag + len(payload).to_bytes(4, "big") + payload
                start = xxh64(b"\x00"+frame).intdigest() % m
                step, tries = choose(xxh64(b"\x01"+frame).digest(), m)
                positions = [(start+j*step) % m for j in range(10)]
                hits.update(positions)
                steps[step] += 1
                retries[tries] += 1
                duplicates += 10-len(set(positions))
        print(m, len(hits), min(hits.values()), max(hits.values()), duplicates, len(steps),
              round(sum(k*v for k,v in retries.items())/25000, 3), max(retries))
