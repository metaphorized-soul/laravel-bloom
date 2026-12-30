"""Run with the previous release commit available locally, without changing the worktree."""
from pathlib import Path
import io
import subprocess as sp
from tempfile import TemporaryDirectory

ref = '0dc98e0'
files = sp.check_output(['git', 'ls-tree', '-r', '--name-only', ref, 'src']).decode().splitlines()
stream = io.BytesIO(sp.check_output(['git', 'cat-file', '--batch'],
                    input=''.join(ref+':'+p+'\n' for p in files).encode()))
with TemporaryDirectory() as root:
    for file in files:
        target = Path(root) / file
        assert target.resolve().is_relative_to(Path(root).resolve())
        target.parent.mkdir(parents=True, exist_ok=True)
        size = int(stream.readline().split()[2])
        target.write_bytes(stream.read(size))
        assert stream.read(1) == b'\n'
    for mode in ['produce', 'upgrade']:
        sp.run(['php', 'tests/Scalable/upgrade.php', root, mode], check=True)
