"""Generate fixed Wilson fixtures using the roots of the score inequality."""
from math import sqrt
from pathlib import Path
import json
rows = []
for n, k in [(20, 0), (50, 1), (100000, 1050), (100000, 2000), (100000, 18000), (100, 100)]:
    # (k-np)^2 <= z^2 np(1-p)
    a, b, c = n*n + 20.25*n, -2*k*n - 20.25*n, k*k
    d = sqrt(b*b - 4*a*c)
    rows.append([n, k, (-b-d)/(2*a), (-b+d)/(2*a)])
path = Path(__file__).with_name('wilson.json')
if __name__ == '__main__':
    assert json.loads(path.read_text()) == rows
    print('Independent Wilson roots verified', len(rows))
