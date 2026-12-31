"""Alternate the exact reviewed snapshots, never switch the repository branch."""
from pathlib import Path
import itertools,shutil,io,subprocess as sp,zipfile,hashlib,json,sys
from tempfile import TemporaryDirectory

base=Path('.build/reviews/BLOOM-015')
if '--parallel' not in sys.argv:print('round,version,type,op,i,total_ns,peak,timeout,wait,hold,flush,publish,read,write',flush=True)
with TemporaryDirectory() as tmp:
    for version in ('014','015'):
        files=json.loads((base/('baseline.json' if version=='014' else 'source.json')).read_text())
        blob=io.BytesIO(sp.check_output(['git','archive','--format=zip','8b42e4cd6ecb0e1c1ecc644664c22a76bb3f0b5c','src'])) if version=='014' else base/'BLOOM-015-review.zip'
        with zipfile.ZipFile(blob) as z:
            for name,h in files.items():
                if name.startswith('src/'):
                    assert hashlib.sha256(z.read(name)).hexdigest()==h
                    z.extract(name,Path(tmp)/version)
    reviewed=base.parent/'BLOOM-015-R1'
    with zipfile.ZipFile(reviewed/'BLOOM-015-R1-review.zip') as z:
        for name,h in json.loads((reviewed/'source.json').read_text()).items():
            if name.startswith('src/'):
                assert hashlib.sha256(z.read(name)).hexdigest()==h
                z.extract(name,Path(tmp)/'R1')
    shutil.copytree('src',Path(tmp)/'R2'/'src')
    parallel="--parallel" in sys.argv
    if parallel:
        import time
        print("trial,version,width,seconds,per_second,ack,indeterminate,timeout",flush=True)
    versions=['014','R1','R2'] if '--final' in sys.argv else ['014','015']
    orders=list(itertools.permutations(versions))
    for i in range(6):
        for version in orders[i%len(orders)]:
            if parallel:
                for width in (4,8,16):
                    with TemporaryDirectory() as db:
                        args=['php','-n','tests/Audit/paired.php',str(Path(tmp)/version/'src'),db,str(width),version]
                        sp.run(args+['setup'],check=True)
                        workers=[sp.Popen(args+[str(j)],stdin=sp.PIPE,stdout=sp.PIPE) for j in range(4)]
                        try:
                            assert all(p.stdout.readline().strip()==b'ready' for p in workers)
                            start=time.monotonic()
                            for p in workers:
                                p.stdin.write(b'go\n')
                                p.stdin.flush()
                            results=b''
                            for p in workers:
                                out=p.communicate(timeout=60)[0]
                                assert not p.returncode and len(out)==16,out
                                results+=out
                            elapsed=time.monotonic()-start
                            ack=results.count(b'a')
                            sp.run(args+['verify',str(ack)],check=True)
                            print(i,version,width,elapsed,ack/elapsed,ack,results.count(b"i"),results.count(b"t"),sep=',',flush=True)
                        finally:
                            for p in workers:
                                if p.poll() is None:
                                    p.kill()
                                    p.wait()
                continue
            with TemporaryDirectory() as db:
                sp.run(['php','-n','tests/Audit/paired.php',str(Path(tmp)/version/'src'),db,str(i),version],check=True)
