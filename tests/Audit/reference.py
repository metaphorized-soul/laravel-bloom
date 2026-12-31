"""Audit full-load probe results independently. Pipe probes.php CSV rows on stdin."""
import csv
import io
import math
import sys
from contextlib import redirect_stdout
from pathlib import Path

sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
with redirect_stdout(io.StringIO()):
    from reference_counting import shape, mask

if __name__ == '__main__' and '--replay' in sys.argv:
    for driver,seed,cap,target,probes,hits,used,estimate,fn in csv.reader(sys.stdin):
        m,k,_=shape(int(cap),float(target))
        def sample(text):
            return mask(text.encode().hex(),m,k)
        occupied=set()
        for i in range(1,int(cap)+1):
            occupied.update(sample(f'audit/{seed}/{i}'))
        assert len(occupied)==int(used) and int(fn)==0
        assert abs(math.comb(len(occupied),k)/math.comb(m,k)-float(estimate))<1e-12
        actual=sum(all(p in occupied for p in sample(f'negative/{seed}/{i}')) for i in range(int(probes)))
        assert actual==int(hits)
        print(driver,seed,cap,target,probes,hits,'PASS',flush=True)
