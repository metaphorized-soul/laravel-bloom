"""Compare identical instrumented calls with the prior commit on this host."""
import io
from pathlib import Path
import subprocess as sp
from tempfile import TemporaryDirectory
import zipfile

print('version,width,op,sample,total_ns,reads,writes,increment_bytes,lock,unlock,manifest,data,checksum,write,sync,publish,close',flush=True)
with TemporaryDirectory() as previous:
    with zipfile.ZipFile(io.BytesIO(sp.check_output(['git','archive','--format=zip','8b42e4cd6ecb0e1c1ecc644664c22a76bb3f0b5c','src']))) as z:
        z.extractall(previous)
    for version,source in [('baseline',Path(previous)/'src'),('current',Path('src'))]:
        with TemporaryDirectory() as folder:
            sp.run(['php','-n','tests/Audit/profile.php',str(source.resolve()),folder,version],check=True)
