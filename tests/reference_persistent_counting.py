"""Independent full-image and page-boundary digests. Run from tests with --emit to regenerate."""
import sys, json, hashlib
from pathlib import Path
from reference_counting import mask, packed, shape

out = {}
for w in (4,8,16):
    m,k,_=shape(10001,.001)
    a=[0]*m
    values=[1,1,0,'31','00ff','3031','e29883','610062']
    per=32768//w
    target={0,per-1,per,m-1}
    for v in range(100,500000):
        ids=mask(v,m,k)
        if target.intersection(ids):
            values.append(v)
            target.difference_update(ids)
        if not target:
            break
    assert not target
    for v in values:
        for p in mask(v,m,k):
            a[p]+=1
    def summary():
        return [hashlib.sha256(packed(a,w)).hexdigest(),sum(a),sum(x>0 for x in a),max(a)]
    start=summary()
    for v in [1,1,1,1,202,203,204,205,777]:
        for p in mask(v,m,k):
            a[p]+=1
    out[str(w)]=[values,start,summary()]
path=Path(__file__).parent/'Fixtures/persistent-counting.json'
if '--emit' in sys.argv:
    print(json.dumps(out))
else:
    assert out==json.loads(path.read_bytes())
    print("Counting page boundaries and multiset images verified",m,k)
