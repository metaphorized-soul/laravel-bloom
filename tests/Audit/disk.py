from tempfile import TemporaryDirectory
import subprocess as sp

for test in ['disk','snapshot']:
    with TemporaryDirectory() as root:
        sp.run(['php','-n','tests/Audit/'+test+'.php',root],check=True)
