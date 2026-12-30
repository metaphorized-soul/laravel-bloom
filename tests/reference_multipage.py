"""Independent page map for the fixed worker inputs, including shared-page offsets."""
from reference_r1 import shape, sample
import json

plans = []
offset = 4096
for layer in range(3):
    n = 2701 * 2**layer
    bits, hashes, _ = shape(n, 1e-6 / 2**(layer+1))
    end = offset + (bits+7)//8
    plans.append((bits, hashes, offset, end))
    offset = end
assert plans == [(81576,21,4096,14293), (170934,22,14293,35660), (357445,23,35660,80341)]
for n, size in [(6213,12288),(8284,16383)]:
    assert (shape(n,.0005)[0]+7)//8 == size
for target, value in enumerate([2702,8104],1):
    raw = str(value).encode()
    masks = []
    for layer, (bits,k,start,end) in enumerate(plans[:target+1]):
        frame = b'SBF\x01'+layer.to_bytes(4,'big')+b'i'+len(raw).to_bytes(4,'big')+raw
        positions, _ = sample(frame,bits,k)
        masks.append(list(dict.fromkeys((start+p//8)//4096 for p in positions)))
    dirty = [0]+sorted(masks[-1])
    assert dirty == [0]+list(range(3,9) if target==1 else range(9,20))
    print('ReferencePages',json.dumps(dict(value=value,masks=masks,dirty=dirty)))
