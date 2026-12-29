"""Independent file-v1 encoder and byte-for-byte verifier over frozen msb0 vectors."""
from hashlib import sha256
import json
from pathlib import Path
from struct import pack
import sys

fixtures = Path(__file__).parent / "Fixtures"
source = json.loads((fixtures / "binary-v1.json").read_text())
scope = sha256(b"fixtures\0").hexdigest().encode()
profile = b"standard:typed-v1:xxh64-floyd-v1:subset-bound-v1:msb0-v1:4096"
cases = []
for i, case in enumerate(source["cases"]):
    for n in (0, 1, len(case["rows"])):
        name = f"vector{i}_{n}"
        generation = sha256(name.encode()).digest()[:16]
        revision = sha256(generation).digest()[:16]
        payload = bytes.fromhex(case["rows"][n-1]["payload"]) if n else bytes(case["bytes"])
        assert len(payload) == case["bytes"]
        assert not payload[-1] & ((1 << (-case["bits"] % 8)) - 1)
        header = pack(">8s64s64s64s16s16sBQdIBI", b"BLMfile1", profile, scope, name.encode(),
                      generation, revision, 0, case["capacity"], case["target"],
                      case["bits"], case["hashes"], len(payload))
        assert len(header) == 258
        data = generation
        for j in range(0, len(payload), 4096):
            chunk = payload[j:j+4096]
            header += b"\1" + sha256(generation + pack(">I", j//4096) + chunk).digest()
            data += bytes(len(chunk)) + chunk
        cases.append(dict(name=name, source=i, count=n, occupied=int.from_bytes(payload, "big").bit_count(),
                          head=(header + sha256(header).digest()).hex(), data=data.hex()))

path = fixtures / "file-v1.json"
if "--write" in sys.argv:
    path.write_text(json.dumps(cases, indent=2) + "\n", encoding="ascii", newline="\n")
assert cases == json.loads(path.read_text())
print(len(cases), "verified file-v1 snapshots")
