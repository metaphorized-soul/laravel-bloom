import subprocess as sp
import sys
from tempfile import TemporaryDirectory

with TemporaryDirectory() as root:
    sp.run(['php','tests/Audit/probes.php',root,sys.argv[1]],check=True)
