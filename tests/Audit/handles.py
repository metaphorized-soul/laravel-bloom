import subprocess as sp
from pathlib import Path
from tempfile import TemporaryDirectory

with TemporaryDirectory() as root:
    def run(mode):
        sp.run(['php','-n','tests/Audit/handles.php',root,mode],check=True)
    run('create')
    with next(Path(root).glob('s*/f*/head')).open('rb') as head:
        run('hold')
    run('release')
    run('replay')
