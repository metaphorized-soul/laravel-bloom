"""Validate binary framing independently using the frozen BLOOM-011 dimensions."""
import hashlib
import json
from pathlib import Path
import struct
import subprocess

rows, _, occupied, _ = json.loads(Path('tests/Fixtures/scalable.json').read_bytes())
plans = [r for r in rows if r[:4] == [10, .001, 2, .5] and r[4] < 3]
assert len(plans) == 3
profile = b'sbf-pages-v1:typed-v1:xxh64-floyd-v1:subset-bound-v1:sbf-layer-v1:msb0-v1:4096'
config = struct.pack('>QdQdBQQ', 10, .001, 2, .5, 3, 8388608, 8388608).hex().encode()
shape = b''.join(struct.pack('>QdIB', r[5], r[6], r[8], r[9]) for r in plans)
expected = hashlib.sha256(profile + config + shape).digest() + b'\x03'
expected += b''.join(struct.pack('>QI', r[5], bits) for r, bits in zip(plans, occupied))
php = r"""
require 'vendor/autoload.php';
$l=new SunnyNath\Bloom\Core\Storage\ScalableLayout(
    new SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions(['capacity'=>10,'max_layers'=>3]),8388608
);
echo bin2hex($l->image(range(0,69)));
"""
image = bytes.fromhex(subprocess.check_output(['php', '-n', '-r', php]).decode())
assert image[:4096] == expected.ljust(4096, b'\0')
assert len(image) == 4096 + plans[-1][-1]
offset = 4096
for r, bits in zip(plans, occupied):
    end = offset + (r[8] + 7) // 8
    assert sum(x.bit_count() for x in image[offset:end]) == bits
    assert not image[end-1] & ((1 << (-r[8] % 8)) - 1)
    offset = end
print('sbf-pages-v1 known plan, counters, padding and occupancy OK', hashlib.sha256(image).hexdigest())
