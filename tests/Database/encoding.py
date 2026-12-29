"""Verify database-v1 records and SQLite storage widths using only Python's stdlib."""
from contextlib import closing
from hashlib import sha256
import json
from pathlib import Path
import sqlite3
from tempfile import TemporaryDirectory


def projection(field, limit):
    return (f"CASE WHEN typeof({field})='text' AND "
            f"length(CAST({field} AS BLOB)) <= {limit} THEN {field} END")


vectors = json.loads(Path(__file__).with_name("vectors.json").read_text())
assert len(vectors) == 3
with TemporaryDirectory() as tmp:
    for enc in ("UTF-8", "UTF-16le", "UTF-16be"):
        path = Path(tmp) / enc
        width = 1 if enc == "UTF-8" else 2
        with closing(sqlite3.connect(path)) as db:
            db.execute(f"PRAGMA encoding='{enc}'")
            db.execute("CREATE TABLE records(body TEXT, digest TEXT, id TEXT, scope TEXT, payload BLOB, page TEXT)")
            for body, digest, key, scope, data, page in vectors:
                db.execute("INSERT INTO records VALUES (?,?,?,?,?,?)",
                           (body, digest, key, scope, bytes.fromhex(data), page))
            db.commit()
        with closing(sqlite3.connect(path)) as db:
            assert db.execute("PRAGMA encoding").fetchone()[0] == enc
            fields = ["body", "digest", "id", "scope", "page"]
            old = [projection(f, 64) for f in fields[1:]]
            new = [projection(f, 2048 if f == "body" else 128) for f in fields]
            sql = "SELECT length(digest),length(CAST(digest AS BLOB)),payload," + ",".join(old + new)
            rows = db.execute(sql + " FROM records ORDER BY rowid").fetchall()
            for vector, row in zip(vectors, rows, strict=True):
                body, digest, key, scope, data, page = vector
                expected = [digest, key, scope, page]
                assert row[:3] == (64, 64 * width, bytes.fromhex(data))
                assert list(row[3:7]) == (expected if width == 1 else [None] * 4)
                assert list(row[7:]) == [body, *expected]
                ns, name, generation = body.split("|")[1:4]
                assert sha256(body.encode()).hexdigest() == digest
                assert sha256(ns.encode()).hexdigest() == scope
                assert sha256((ns + chr(0) + name).encode()).hexdigest() == key
                assert sha256((key + generation).encode() + bytes(4) + row[2]).hexdigest() == page
            for length in (128 // width, 128 // width + 1):
                db.execute("UPDATE records SET digest=?", ("a" * length,))
                value = db.execute("SELECT " + projection("digest", 128) + " FROM records").fetchone()[0]
                assert value == ("a" * length if length * width <= 128 else None)
            print(enc, 64 * width, "storage bytes, 3 reopened fixtures and SQL bounds verified")
