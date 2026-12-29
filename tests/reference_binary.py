"""Independent integer bit packing against the accepted Python subset model."""
import json
import sys
from math import comb
from pathlib import Path

# The R1 script has its own --write mode. Never forward our flag to it.
write = "--write" in sys.argv
sys.argv = sys.argv[:1]
from reference_r1 import sample, shape

path = Path(__file__).parent / "Fixtures" / "binary-v1.json"
cases = []
for n, p in [(1, .0001), (1, .001), (10, .001)]:
    m, k, _ = shape(n, p)
    width = (m+7)//8
    mask = 0
    rows = []
    for value in [1, b"1", 1, b"", b"a\0\xff", b"\x80", -1, "🌱".encode(), -2**63, 2**63-1]:
        integer = isinstance(value, int)
        raw = str(value).encode() if integer else value
        frame = (b"i" if integer else b"s")+len(raw).to_bytes(4, "big")+raw
        positions, _ = sample(frame, m, k)
        previous = mask
        for index in positions:
            mask |= 1 << (width*8-index-1)
        occupied = mask.bit_count()
        rows.append(dict(kind="int" if integer else "hex", value=str(value) if integer else value.hex(),
                         encoded=frame.hex(), positions=positions, payload=mask.to_bytes(width, "big").hex(),
                         occupied=occupied, conditional=comb(occupied,k)/comb(m,k),
                         result="Changed" if mask != previous else "Unchanged",
                         membership="PossiblyPresent" if all(mask & (1 << (width*8-j-1)) for j in positions) else "DefinitelyAbsent"))
    cases.append(dict(capacity=n, target=p, bits=m, hashes=k, bytes=width, rows=rows))
data = dict(encoder="typed-v1", profile="xxh64-floyd-v1", policy="subset-bound-v1", order="msb0-v1", cases=cases)
if write:
    path.write_bytes((json.dumps(data, indent=2)+"\n").encode())
if json.loads(path.read_bytes()) != data:
    raise SystemExit("Binary fixture mismatch")
print("Verified", [(x["bits"], len(x["rows"])) for x in cases])
