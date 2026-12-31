"""One append-only file per worker survives a peer failure or a truncated last line."""
import json,subprocess as sp,time,sys,os

def race(cmd,root,count,layer,trial=0,hold=0,readers=1):
    def run(task):
        sp.run(cmd+[task,str(layer)],check=True)
    run('mpPrepare')
    workers=[]
    failures=[]
    start=time.monotonic()
    try:
        for i in range(count+readers):
            env=os.environ.copy()
            if hold and i==1:
                env['BLOOM_TRACE_HOLD']=str(hold)
            workers.append(sp.Popen(cmd+['mpWrite' if 0<i<=count else 'mpReader',str(i)],stdout=sp.PIPE,stderr=sp.STDOUT,text=True,env=env))
        while not all((root/f'mp{i}').exists() for i in range(count+readers)):
            if any(p.poll() is not None for p in workers) or time.monotonic()-start>60:
                raise RuntimeError('multi-page barrier failed')
            time.sleep(.005)
        (root/'start').touch()
        deadline=time.monotonic()+90
        while any(p.poll() is None for p in workers):
            if time.monotonic()>deadline:
                raise RuntimeError('worker deadline')
            time.sleep(.005)
    except Exception as e:
        failures.append(str(e))
    finally:
        for p in workers:
            if p.poll() is None:
                p.kill()
            p.wait()
    elapsed=time.monotonic()-start
    acks=[];pending=set();events=[]
    for i,p in enumerate(workers):
        output=p.communicate()[0].splitlines()
        path=root/f'worker{i}.jsonl'
        own=[]
        if path.exists():
            for line in path.read_bytes().splitlines(keepends=True):
                if not line.endswith(b'\n'):
                    failures.append('torn last record')
                    continue
                _,action,e=json.loads(line)
                events.append([i,e])
                if 'begin' in e:pending.add(e['begin'])
                if 'ack' in e:
                    own.append(e['ack'])
                    pending.discard(e['ack'])
            path.unlink()
        if p.returncode or output!=own or len(own)!=(4 if 0<i<=count else 0):
            failures.append([i,p.returncode,output])
        acks.extend(own)
        (root/f'mp{i}').unlink(missing_ok=True)
    (root/'start').unlink(missing_ok=True)
    (root/'ackMP').write_text('\n'.join(acks))
    record=dict(readers=readers,exits=[p.returncode for p in workers],driver=cmd[2],trial=trial,count=count,layer=layer,elapsed=elapsed,acks=acks,pending=sorted(pending),failures=failures,events=events)
    print('MPledger '+json.dumps(record,separators=(',',':')),flush=True)
    rejected={e['op'] for _,e in events if e.get('result')=='unacquired'}
    if failures:
        run('mpInspect')
    # Determinate partial batches can use the same byte oracle as complete ones.
    if not failures or (cmd[2]=='file' and acks and pending<=rejected and all(isinstance(f,list) and 'LockTimeout' in '\n'.join(f[2]) for f in failures)):
        run('mpVerify')
    if failures:
        raise RuntimeError('worker failure recorded and storage inspected')
    print('MPack',cmd[2],count,layer,*acks,flush=True)
