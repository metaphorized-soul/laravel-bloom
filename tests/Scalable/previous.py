"""Read a local BLOOM-012 review archive without importing its vendor or reports."""
import hashlib
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import zipfile

archive = Path(sys.argv[1])
assert hashlib.sha256(archive.read_bytes()).hexdigest() == '91d493bcd8b6439993fb08f37b1db89ab865f65480f164b8b34d79adc79779a1'
with tempfile.TemporaryDirectory() as folder, zipfile.ZipFile(archive) as z:
    hashes = json.loads(z.read('.build/reviews/BLOOM-012/source.json'))
    for name, digest in hashes.items():
        if name.startswith('src/'):
            data = z.read(name)
            assert hashlib.sha256(data).hexdigest() == digest
            target = Path(folder)/name
            assert target.resolve().is_relative_to(Path(folder).resolve())
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(data)
    for source, job in [(folder+'/src','produce'), ('src','read')]:
        subprocess.run(['php', 'tests/Scalable/previous.php',source,folder,job], check=True)
