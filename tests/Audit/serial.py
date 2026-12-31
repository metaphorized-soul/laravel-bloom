"""Check completed operations and subsequent snapshots against all allowed small histories."""
from tempfile import TemporaryDirectory
import json
import subprocess as sp

def serial(rows,final):
    events=[]
    for worker,(mode,start,end,read,gen,rev,count) in enumerate(rows):
        events.extend([(start,end,mode,None,worker),(end,read,'read',(rev,count),worker)])
    def visit(todo,rev,count,seen):
        if not todo:
            return count==final
        deadline=min(e[1] for e in todo)
        for i,(a,b,op,value,worker) in enumerate(todo):
            if value is not None and any(e[4]==worker and e[3] is None for e in todo):
                continue
            if a>deadline or (value is not None and value!=(rev,count)):
                continue
            commit=op in ('add','remove') or (op=='shared' and not seen)
            delta=(-1 if op=='remove' else 1) if commit else 0
            if visit(todo[:i]+todo[i+1:],rev+commit,count+delta,seen or op=='shared'):
                return True
        return False
    return visit(events,1,1,False)

assert not serial([['shared',1,2,3,'g',1,1]],2)
for driver in ['file','sqlite']:
    for count in [2,4,6]*2:
        with TemporaryDirectory() as root:
            args=['php','tests/Audit/serial.php',root,driver]
            sp.run(args+['setup'],check=True)
            ps=[sp.Popen(args+[mode],stdin=sp.PIPE,stdout=sp.PIPE,text=True) for mode in ['shared','shared','remove','add','read','add'][:count]]
            try:
                assert all(p.stdout.readline().strip()=='ready' for p in ps)
                for p in ps:
                    p.stdin.write('go\n')
                    p.stdin.flush()
                rows=[json.loads(p.communicate(timeout=30)[0]) for p in ps]
                assert not any(p.returncode for p in ps)
            finally:
                for p in ps:
                    if p.poll() is None:
                        p.kill()
                        p.wait()
            final=int(sp.check_output(args+['end']))
            assert len({r[4] for r in rows})==1 and serial(rows,final),(rows,final)
            print(json.dumps(dict(driver=driver,rows=rows,final=final,allowed=True)))
