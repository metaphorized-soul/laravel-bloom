import subprocess as sp
import time
from pathlib import Path
from tempfile import TemporaryDirectory

for task in ['evict','rebuild']:
    for boundary in ['pending','published']:
        with TemporaryDirectory() as root:
            def cmd(mode):
                return ['php','tests/Counting/interrupt.php',root,mode,task,boundary]
            sp.run(cmd('init'),check=True)
            with sp.Popen(cmd('kill')) as worker:
                try:
                    deadline=time.monotonic()+30
                    while not (Path(root)/'paused').exists():
                        if worker.poll() is not None or time.monotonic()>deadline:
                            raise RuntimeError('Worker missed publication barrier')
                        time.sleep(.005)
                finally:
                    worker.kill()
                    worker.wait()
            for _ in range(3):
                sp.run(cmd('verify'),check=True)
            print(task,boundary,'three fresh inspections PASS')
