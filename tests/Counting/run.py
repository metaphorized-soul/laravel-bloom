import secrets, subprocess as sp, sys, time
from pathlib import Path
from tempfile import TemporaryDirectory

driver=sys.argv[1]
with TemporaryDirectory() as folder:
    root=Path(folder)
    base=['php','tests/Counting/persistent.php',driver,'c'+secrets.token_hex(6),folder]
    def run(task,i='0'):
        sp.run(base+[task,w,i],check=True)
    def wait(paths,workers):
        deadline=time.monotonic()+40
        while not all(p.exists() for p in paths):
            if time.monotonic()>deadline or any(p.poll() is not None for p in workers):
                raise RuntimeError("Barrier failed")
            time.sleep(.005)
    w='4'
    run('install')
    for w in ['4','8','16']:
        run('init')
        workers=[sp.Popen(base+['race',w,str(i)]) for i in range(7)]
        try:
            wait([root/f'r{i}' for i in range(7)],workers)
            (root/'go').touch()
            assert all(p.wait()==0 for p in workers)
        finally:
            for p in workers:
                if p.poll() is None:
                    p.kill()
                    p.wait()
        for p in [root/'go',*root.glob('r[0-6]')]:
            p.unlink()
        run('verify')
        if driver=='file':
            for fault in ['before','write1','write3','flush','pending']:
                run('fault',fault)
                run('recover','old')
            with sp.Popen(base+['fault',w,'killpending']) as p:
                try:
                    wait([root/'paused'],[p])
                finally:
                    p.kill()
            (root/'paused').unlink()
            run('recover','old')
            run('fault','published')
        elif driver in ('predis','phpredis'):
            run('fault','reply')
        else:
            for fault in ['group1','descriptor','updated']:
                run('fault',fault)
                run('recover','old')
            run('fault','commit')
        run('recover','new')
        sp.run(['php','-d','memory_limit=14M',*base[1:],'limited',w,'0'],check=True)
        run('drain')
        run('bench')
    run('finish')
