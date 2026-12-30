from tempfile import TemporaryDirectory
from pathlib import Path
import subprocess as sp
import os
import time

for driver in ['file','sqlite']+(['redis'] if os.getenv('BLOOM_UPGRADE_SCOPE') else []):
    with TemporaryDirectory() as root:
        cmd=['php','tests/Scalable/probe.php',driver,root]
        sp.run(cmd+['init'],check=True)
        with sp.Popen(cmd+['0']) as a, sp.Popen(cmd+['1']) as b:
            end=time.monotonic()+30
            while not all((Path(root)/f'start{i}').exists() for i in range(2)):
                assert time.monotonic()<end and a.poll() is None and b.poll() is None
                time.sleep(.01)
            (Path(root)/'go').touch()
            assert a.wait()==0 and b.wait()==0
        sp.run(cmd+['verify'],check=True)
