import secrets, subprocess as sp, sys, time
from pathlib import Path
from tempfile import TemporaryDirectory

driver=sys.argv[1]
with TemporaryDirectory() as tmp:
    root=Path(tmp)
    cmd=[sys.argv[2] if len(sys.argv)>2 else 'php','tests/Scalable/worker.php',driver,'s'+secrets.token_hex(6),tmp]
    def run(task):
        sp.run(cmd+[task,'0'],check=True)
    def barrier(ids,workers):
        deadline=time.monotonic()+40
        while not all((root/f'ready{i}').exists() for i in ids):
            if any(p.poll() is not None for p in workers) or time.monotonic()>deadline:
                raise RuntimeError('Failed barrier')
            time.sleep(.005)
    run('init')
    def multi(task, arg=0):
        sp.run(cmd+[task,str(arg)],check=True)
    for job in ('mpInit','mpSequence','mpReopen'):
        multi(job)
    if driver=='file':
        for step in ['before','write1','write2','write4','flush','pending','published','retired']:
            for kind in ['caught','kill']:
                multi('mpPrepare')
                if kind=='kill':
                    with sp.Popen(cmd+['mpFault','kill-'+step]) as p:
                        try:
                            end=time.monotonic()+60
                            while not (root/'paused').exists():
                                assert p.poll() is None and time.monotonic()<end
                                time.sleep(.005)
                        finally:
                            p.kill()
                    (root/'paused').unlink()
                else:
                    multi('mpFault','caught-'+step)
                multi('mpFault','inspect-'+step)
                multi('mpFault','inspect-'+step)
                multi('mpFault','resume-'+step)
                print('MPcrash,file,'+step+','+kind+',PASS',flush=True)
    else:
        multi('mpFault')
    for count in (2,4,8):
        for layer in (0,1):
            multi('mpPrepare',layer)
            workers=[sp.Popen(cmd+['mpWrite' if i else 'mpReader',str(i)],stdout=sp.PIPE,text=True) for i in range(count+1)]
            ledger=[]
            try:
                deadline=time.monotonic()+60
                while not all((root/f'mp{i}').exists() for i in range(count+1)):
                    if any(p.poll() is not None for p in workers) or time.monotonic()>deadline:
                        raise RuntimeError('multi-page barrier failed')
                    time.sleep(.005)
                (root/'start').touch()
                for i,p in enumerate(workers):
                    values=p.communicate(timeout=90)[0].splitlines()
                    assert p.returncode==0 and len(values)==(4 if i else 0),values
                    ledger.extend(values)
            finally:
                for p in workers:
                    if p.poll() is None:
                        p.kill()
                        p.wait()
            for i in range(count+1):
                (root/f'mp{i}').unlink()
            (root/'start').unlink()
            print('MPack',driver,count,layer,*ledger,flush=True)
            (root/'ackMP').write_text('\n'.join(ledger))
            multi('mpVerify',layer)
    multi('mpCost')

    acks=[]
    for count in [2,4,8]:
        ids=list(range(len(acks),len(acks)+count))
        workers=[sp.Popen(cmd+['write',str(i)],stdout=sp.PIPE,text=True) for i in ids]
        try:
            barrier(ids,workers)
            (root/'go').touch()
            for p in workers:
                lines=p.communicate(timeout=90)[0].splitlines()
                assert p.returncode==0 and len(lines)==10,lines
                acks.extend(lines)
        finally:
            for p in workers:
                if p.poll() is None:
                    p.kill()
                    p.wait()
        (root/'go').unlink()
        (root/'acks').write_text('\n'.join(acks))
        run('verify')
        print(f'SBFrace,{driver},{count},{len(acks)},PASS',flush=True)
    with sp.Popen(cmd+['stage','999']) as p:
        try:
            barrier([999],[p])
        finally:
            p.kill()
    run('verify')
    run('verify')
    print(f'SBFfault,{driver},kill_rebuild,PASS',flush=True)
    run('damage')
    sp.run([cmd[0],'-d','memory_limit=12M',*cmd[1:],'limited','0'],check=True)
    run('bench')
    run('finish')
