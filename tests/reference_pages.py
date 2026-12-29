"""Reconstruct exact multi-page file-v1 bank images without PHP or third-party modules."""
from hashlib import sha256
from pathlib import Path
from struct import pack
import json
import sys

scope = sha256(b"fixtures\0").hexdigest().encode()
profile = b"standard:typed-v1:xxh64-floyd-v1:subset-bound-v1:msb0-v1:4096"
cases = []
for index, (size, slots) in enumerate([(4095, "0"), (4096, "1"), (4097, "01"),
                                       (4097, "10"), (8192, "01"), (9001, "101")]):
    bits = size * 8 - (3 if size % 4096 else 0)
    name = f"pages{index}"
    bank = index % 2
    generation = sha256(name.encode()).digest()[:16]
    revision = sha256(generation).digest()[:16]
    header = pack(">8s64s64s64s16s16sBQdIBI", b"BLMfile1", profile, scope, name.encode(),
                  generation, revision, bank, 100, .001, bits, 10, size)
    positions = sorted({0, 7, 8, bits - 1} | {p for p in (32767, 32768, 32769, 65536) if p < bits})
    payload = bytearray(size)
    for p in positions:
        payload[p // 8] |= 128 >> (p % 8)
    data = generation
    offsets = []
    for i, slot in enumerate(map(int, slots)):
        page = payload[i * 4096:(i + 1) * 4096]
        inactive = b"\x55" * len(page)
        offsets.append(len(data) + slot * len(page))
        data += inactive + page if slot else page + inactive
        header += bytes([slot]) + sha256(generation + pack(">I", i) + page).digest()
    cases.append(dict(name=name, bank=bank, bits=bits, positions=positions, offsets=offsets,
                      head=(header + sha256(header).digest()).hex(), data=data.hex()))

path = Path(__file__).parent / "Fixtures/file-pages-v1.json"
if "--write" in sys.argv:
    path.write_text(json.dumps(cases, indent=2) + "\n", encoding="ascii", newline="\n")
assert cases == json.loads(path.read_text())
print(len(cases), "verified pages fixtures")
