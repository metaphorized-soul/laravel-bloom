"""Barrier schedules. The single initial occurrence has one real authorization.
The competing decrement is a deliberate invalid-operation probe on an isolated filter."""
import subprocess as sp, sys, secrets, time
from pathlib import Path
from tempfile import TemporaryDirectory

driver=sys.argv[1]
with TemporaryDirectory() as tmp:
    root=Path(tmp)
    base=['php','tests/Counting/persistent.php',driver,'c'+secrets.token_hex(6),tmp]
    def run(task, name='0'):
        sp.run(base+[task,'4',name],check=True)
    run('install')
    run('Xsetup')
    for name in ['overflow','underflow','conflict','pages','clear','rebuild','recreate']:
        run('Xprep',name)
        workers=[sp.Popen(base+['X'+name,'4',str(i)]) for i in range(3 if name=='pages' else 2)]
        try:
            until=time.monotonic()+40
            while len(list(root.glob('ready*')))<len(workers):
                if time.monotonic()>until or any(p.poll() is not None for p in workers):
                    raise RuntimeError('Barrier failure')
                time.sleep(.005)
            if name in ('clear','rebuild','recreate'):
                run('Xreplace',name)
            (root/'go').touch()
            assert all(p.wait()==0 for p in workers)
            run('Xverify',name)
        finally:
            for p in workers:
                if p.poll() is None:
                    p.kill()
                    p.wait()
        for p in [root/'go',*root.glob('out*'),*root.glob('ready*')]:
            p.unlink()
    run('Xend')
    run('finish')
