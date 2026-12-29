"""Verify exported redis-v1 pages with Python xxhash, without any server."""
from hashlib import sha1, sha256
import json
from pathlib import Path
from xxhash import xxh64

fixtures = json.loads(Path(__file__).with_name("vectors.json").read_text())
assert len(fixtures) == 3
physical, fields = json.loads(Path(__file__).with_name("multipage.json").read_text())
fixtures.append((physical, fields["m:diagnostic"], None))
for (key, sealed, page), (n, bits, hashes) in zip(fixtures, [(1, 13, 6), (10, 149, 9), (100, 1443, 10), (5000, 71894, 10)]):
    value = sealed[40:]
    assert sealed[:40] == sha1((key+"\0m:diagnostic\0"+value).encode()).hexdigest()
    body, revision, slot = value.rsplit("|", 2)
    profile, scope, name, generation, capacity, rate, m, k, length = body.split("|")
    assert key == "bloom:{" + sha256(("bloom\0"+scope).encode()).hexdigest() + "}:filters"
    assert profile == "redis-v1:standard:typed-v1:xxh64-floyd-v1:subset-bound-v1:msb0-v1:4096"
    assert len(bytes.fromhex(generation)) == len(bytes.fromhex(revision)) == 16
    assert slot == "0" and name == "diagnostic" and rate == "3f50624dd2f1a9fc"
    assert (int(capacity), int(m), int(k), int(length)) == (n, bits, hashes, (bits+7)//8)
    data = bytearray(int(length))
    for item in range(n):
        digits = str(item).encode()
        frame = b"i" + len(digits).to_bytes(4, "big") + digits
        positions = set()
        for i in range(hashes):
            j = bits-hashes+i
            candidate = xxh64(b"\x03"+i.to_bytes(4, "big")+frame).intdigest() % (j+1)
            positions.add(j if candidate in positions else candidate)
        for pos in positions:
            data[pos//8] |= 128 >> (pos%8)
    checksum = sha1(body.encode()+b"\x000\x00"+data).hexdigest().encode()
    if page is not None:
        assert bytes.fromhex(page) == checksum + data
    else:
        assert fields["s:0"] == sha1((key+"\0s:0\0"+name).encode()).hexdigest()+name
        assert len(fields) == 5
        for i in range(3):
            part = data[i*4096:(i+1)*4096]
            digest = sha1(f"{body}\0{i}\0".encode()+part).hexdigest().encode()
            assert fields[f"p:{name}:{i}"] == sha256(digest+part).hexdigest()
    print(n, len(data), "redis-v1 bytes and digests verified")
