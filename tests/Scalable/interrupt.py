from pathlib import Path
from tempfile import TemporaryDirectory
import subprocess as sp
import time

for driver in ['file','sqlite']:
    with TemporaryDirectory() as root:
        def launch(job):
            limit='12M' if job in ('limited','corrupt') else '192M'
            return ['php','-d','memory_limit='+limit,'tests/Scalable/interrupt.php',root,driver,job]
        def run(job):
            sp.run(launch(job),check=True)
        run('init')
        run('limited')
        run('fail')
        with sp.Popen(launch('kill')) as p:
            try:
                until=time.monotonic()+20
                while not (Path(root)/'paused').exists():
                    assert p.poll() is None and time.monotonic()<until
                    time.sleep(.005)
            finally:
                p.kill()
        run('reopen')
        run('reopen')
        run('recover')
        if driver=='sqlite':
            run('corrupt')
