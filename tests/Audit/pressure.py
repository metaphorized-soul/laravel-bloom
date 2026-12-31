"""One log pair per child, including failures. No output pipes to fill."""
import json, subprocess as sp, sys, time
from pathlib import Path
from tempfile import TemporaryDirectory

def trial(driver, rate, delay, rep):
    with TemporaryDirectory() as tmp:
        root=Path(tmp)
        args=['php','tests/Audit/pressure.php',tmp]
        children=[]
        result=dict(driver=driver, rate=rate, delay=delay, rep=rep, busy_ms=3000 if driver=='sqlite' else None, verified=False)
        def launch(role, value):
            out=root/(role+'.out')
            err=root/(role+'.err')
            row=dict(role=role,start=time.time_ns())
            with out.open('wb') as stdout, err.open('wb') as stderr:
                p=sp.Popen(args+[role,str(rate),str(value),driver],stdin=sp.PIPE,stdout=stdout,stderr=stderr)
            children.append((p,out,err,row))
            row['pid']=p.pid
            return p,out
        def wait_for(predicate):
            until=time.monotonic()+35
            while True:
                for p,_,_,row in children:
                    if p.poll() is not None:
                        row.setdefault('end',time.time_ns())
                        if p.returncode:
                            raise RuntimeError(row['role'])
                if predicate():return
                if time.monotonic()>=until:raise TimeoutError
                time.sleep(.005)
        try:
            if rate==0:
                p,_=launch('boundary',0)
                wait_for(lambda:p.poll() is not None)
            else:
                for role in ['consumer','1','2']:
                    p,out=launch(role,delay)
                    wait_for(lambda:out.read_bytes().startswith(b'ready'))
                for p,*_ in children:
                    p.stdin.write(b'go\n')
                    p.stdin.close()
                wait_for(lambda:all(p.poll() is not None for p,*_ in children))
                _,_,before,outcomes,actual,elapsed=json.loads(children[0][1].read_text().splitlines()[1])
                times=sorted(int(t) for _,path,_,_ in children[1:] for t in path.read_text().splitlines()[1:])
                assert len(times)==64
                result.update(revision=before,outcomes=outcomes,delay_ms=actual,elapsed_ms=elapsed,achieved=64e9/times[-1],commit32_ms=times[31]/1e6)
                p,_=launch('verify',int(outcomes[-1]=='new'))
                wait_for(lambda:p.poll() is not None)
            result['verified']=True
        except Exception as e:
            result['failure']=type(e).__name__
        finally:
            result['workers']=[]
            for p,out,err,row in children:
                if p.poll() is None:p.kill()
                p.wait()
                row.setdefault('end',time.time_ns())
                row.update(exit=p.returncode,stdout=out.read_text(),stderr=err.read_text())
                result['workers'].append(row)
            print('PRESSURE '+json.dumps(result),flush=True)
        return result['verified']

driver=sys.argv[1] if len(sys.argv)>1 else 'sqlite'
failed=not trial(driver,0,0,0)
for rep in range(5 if driver=='sqlite' else 1):
    for rate in (20,200):
        for delay in (0,10,100,500,1000,5000):
            if not trial(driver,rate,delay,rep):failed=True
sys.exit(int(failed))
