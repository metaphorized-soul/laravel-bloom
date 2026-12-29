"""Independent subset reference. Run after tests/reference.py verifies historical frames."""
import json
import sys
from decimal import Decimal as D, getcontext, ROUND_CEILING
from math import comb, gcd
from pathlib import Path
from xxhash import xxh64

getcontext().prec = 90
root = Path(__file__).parent / "Fixtures"
old = json.loads((root / "portable-v1.json").read_bytes())


def shape(n, target):
    p = D.from_float(target)
    if p < D.from_float(1e-9):
        raise ValueError("outside subset-bound-v1")
    if n == 1:
        for m in range(2, 129):
            k = m // 2
            rate = D(1) / comb(m, k)
            if rate <= p:
                return m, k, float(rate)
        raise ValueError("no single mask")
    def required(k):
        empty = (1 - p ** (D(1)/k)) ** (D(1)/n)
        return int((k/(1-empty)).to_integral_value(rounding=ROUND_CEILING))
    m, k = min((required(k), k) for k in range(1, 65))
    return m, k, float((1-(1-D(k)/m)**n)**k)


def sample(frame, m, k):
    selected = []
    hashes = []
    for i, upper in enumerate(range(m-k, m)):
        h = xxh64(b"\x03"+i.to_bytes(4, "big")+frame)
        hashes.append(h.hexdigest())
        draw = h.intdigest() % (upper+1)
        selected.append(upper if draw in selected else draw)
    return selected, hashes


data = dict(profile="xxh64-floyd-v1", policy="subset-bound-v1", vectors=[], sizing=[])
for v in old["vectors"]:
    frame = bytes.fromhex(v["encoded"])
    m, k = v["bits"], v["hashes"]
    indexes, digests = sample(frame, m, k)
    data["vectors"].append([frame.hex(), m, k, indexes, digests])
for n, p in [(1, .001), (1, 1e-9), (2, .001), (5, .01), (10, .001), (100, .001),
             (1000, 1e-9), (100000, .001), (1000000, .001), (10000000, .0001),
             (12345, .9999999999999999), (2**47-1, .9)]:
    data["sizing"].append([n, p, *shape(n, p)])
path = root / "floyd-v1.json"
if "--write" in sys.argv:
    path.write_bytes((json.dumps(data, indent=2)+"\n").encode())
if json.loads(path.read_bytes()) != data:
    raise SystemExit("R1 fixture mismatch")
print(data["sizing"])
for m, k in [(15, 9), (144, 10), (354, 64)]:
    steps = [s for s in range(m) if gcd(s, m) == 1]
    masks = {tuple(sorted((x+i*s) % m for i in range(k))) for x in range(m) for s in steps}
    print(m, k, len(steps), m*len(steps), len(masks), comb(m, k))

if "--probe" in sys.argv:
    for n in (1, 10, 100, 100000):
        m, k, _ = shape(n, .001)
        seen = set()
        fp = 0
        for i in range(n+200000):
            raw = str(i).encode()
            indexes, _ = sample(b"i"+len(raw).to_bytes(4, "big")+raw, m, k)
            if i < n:
                seen.update(indexes)
            else:
                fp += seen.issuperset(indexes)
        print(n, len(seen), fp, comb(len(seen), k)/comb(m, k))

    # Follow up the ten-item occupancy residual with independent prefixes.
    m, k, _ = shape(10, .001)
    for trial in range(20):
        seen = set()
        fp = 0
        inserted = []
        for i in range(20010):
            raw = f"trial-{trial}/{i}".encode()
            indexes, _ = sample(b"s"+len(raw).to_bytes(4, "big")+raw, m, k)
            if i < 10:
                inserted.append(indexes)
                seen.update(indexes)
            else:
                fp += seen.issuperset(indexes)
        if not all(seen.issuperset(x) for x in inserted):
            raise SystemExit("false negative")
        print("trial", trial, len(seen), fp, comb(len(seen), k)/comb(m, k))

if "--cost" in sys.argv:
    import reference
    for row in sys.stdin:
        version, n, p, bits, hashes, *_ = row.split()
        retries = 0
        for i in range(5000):
            raw = str(i).encode()
            frame = b"i"+len(raw).to_bytes(4, "big")+raw
            if version == "old":
                retries += reference.choose(xxh64(b"\x01"+frame).digest(), int(bits))[1]
        print(version, n, p, retries, int(hashes) if version == "new" else 2+retries/5000)
