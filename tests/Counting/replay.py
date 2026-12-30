"""Independent occupancy and false-positive replay of study.php CSV; no PHP invocation."""
from contextlib import redirect_stdout
import io, sys, csv, math
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
with redirect_stdout(io.StringIO()):
    from reference_counting import shape,mask

for row in csv.DictReader(sys.stdin):
    seed,n = int(row['seed']),int(row['capacity'])
    m,k,_=shape(n,float(row['target']))
    assert (m,k)==(int(row['positions']),int(row['hashes']))
    phase=row['phase']
    if phase=='empty':
        bag={}
        positions=lambda x:mask(x.encode().hex(),m,k)
        key=lambda i:f'{seed}/{n}/{i}'
    size={'partial':n//2,'near':95*n//100,'full':n,'over':125*n//100}.get(phase,0)
    for i in range(len(bag),size):
        bag[key(i)]=1
    if phase=='duplicates':
        for v in list(bag)[:n//2]:
            bag[v]+=2
    if phase=='remove':
        bag={v:bag[v] for v in list(bag)[1::2]}
    if phase=='churn':
        for i,v in enumerate(list(bag)[:n//4]):
            bag[v]-=1
            if not bag[v]:
                del bag[v]
            bag[key(i+2*n)]=1
    if phase=='drain':
        bag.clear()
    a=[0]*m
    for v,count in bag.items():
        for p in positions(v):
            a[p]+=count
    nonzero=sum(x>0 for x in a)
    assert nonzero==int(row['nonzero']) and sum(a)==int(row['sum']) and max(a)==int(row['maximum'])
    assert abs(math.comb(nonzero,k)/math.comb(m,k)-float(row['estimate']))<1e-12
    hits=sum(all(a[p] for p in positions(f'probe/{seed}/{n}/{phase}/{i}')) for i in range(int(row['probes'])))
    assert hits==int(row['hits']) and int(row['fn'])==0
    print(seed,n,phase,row['probes'],hits,'PASS',flush=True)
