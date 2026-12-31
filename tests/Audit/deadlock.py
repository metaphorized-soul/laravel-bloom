import secrets
import subprocess as sp
import sys

args=['php','tests/Audit/deadlock.php','audit'+secrets.token_hex(8)]
sp.run(args+['create'],check=True)
workers=[sp.Popen(args+[i],stdout=sp.PIPE,stdin=sp.PIPE,text=True) for i in ['1','2']]
try:
    assert all(p.stdout.readline().strip()=='locked' for p in workers)
    for p in workers:
        p.stdin.write('go\n')
        p.stdin.flush()
    result=[p.communicate(timeout=25)[0].strip() for p in workers]
    assert not any(p.returncode for p in workers) and sorted(result)==['committed','deadlock'],result
finally:
    for p in workers:
        if p.poll() is None:
            p.kill()
            p.wait()
sp.run(args+['check'],check=True)
print('AUDIT deadlock',sys.argv[1],*result,'PASS')
