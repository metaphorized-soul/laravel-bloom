"""Check the actual SQLite page images using independent Python integer masks."""
from pathlib import Path
from hashlib import sha256
import json
import sqlite3
import sys
from xxhash import xxh64

vectors = json.loads(Path(__file__).with_name("vectors.json").read_text())
assert len(vectors) == 3
for n, m, k in [(1, 13, 6), (10, 149, 9), (100, 1443, 10), (100000, 1437769, 10)]:
    raw = bytearray((m+7)//8)
    for value in range(n):
        digits = str(value).encode("ascii")
        frame = b'i' + len(digits).to_bytes(4, "big") + digits
        chosen = set()
        for i in range(k):
            j = m-k+i
            pos = xxh64(b'\x03'+i.to_bytes(4,"big")+frame).intdigest() % (j+1)
            chosen.add(j if pos in chosen else pos)
        for p in chosen:
            raw[p//8] |= 128 >> (p%8)
    if n <= 100:
        body, checksum, key, scope, data, digest = vectors.pop(0)
        fields = body.split("|")
        assert fields[1:3] == ["default", "diagnostic"]
        assert [int(fields[i]) for i in [5, 7, 8, 9]] == [n, m, k, len(raw)]
        assert checksum == sha256(body.encode()).hexdigest()
        assert key == sha256(b"default\0diagnostic").hexdigest()
        assert scope == sha256(b"default").hexdigest()
        assert raw == bytes.fromhex(data)
        assert digest == sha256((key + fields[3]).encode() + bytes(4) + raw).hexdigest()
        print(n, "fixture verified")
    if len(sys.argv) == 1:
        continue
    path = Path(".build/dbaccuracy") / f"{sys.argv[1]}-{n}.sqlite"
    with sqlite3.connect(path.resolve().as_uri()+"?mode=ro", uri=True) as con:
        assert raw == b''.join(row[0] for row in con.execute("SELECT payload FROM bloom_pages ORDER BY page_no"))
    print(n, len(raw), "bytes verified")
