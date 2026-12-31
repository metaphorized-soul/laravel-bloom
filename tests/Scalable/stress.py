import sys,subprocess as sp
from pathlib import Path
from tempfile import TemporaryDirectory
from race import race

failed=0
for family in ['standard','counting']:
    for workers in (1,2,4,8,16,'readers'):
        with TemporaryDirectory() as tmp:
            try:
                race(['php','tests/Scalable/family.php','file',family,tmp],Path(tmp),2 if workers=='readers' else workers,0,family,readers=8 if workers=='readers' else 1)
            except RuntimeError:
                failed+=1
with TemporaryDirectory() as tmp:
    cmd=['php','tests/Scalable/worker.php','file','stress',tmp]
    sp.run(cmd+['mpInit','0'],check=True)
    for i in range(int(sys.argv[1])):
        for count in ([1,2,4,8,16] if i==0 else ([8,16] if i<5 else [8])):
            try:
                race(cmd,Path(tmp),count,0,i)
            except RuntimeError:
                failed+=1
    if '--overload' in sys.argv:
        try:
            race(cmd,Path(tmp),8,0,'overload',5500000)
        except RuntimeError:
            print('Controlled lock deadline reached')
print('isolated failures',failed)
sys.exit(int(bool(failed)))
