import json
from audit import classify

known = {'pkg': ['old']}
clean = '{"advisories":[],"abandoned":[]}'
old = json.dumps({'advisories': {'pkg': [{'packageName': 'pkg', 'advisoryId': 'old'}]}, 'abandoned': []})
assert classify(0, clean, '', {}) == 'clean'
assert classify(1, old, '', known) == 'known legacy advisories'
assert classify(1, old, '', {}) == 'unexpected advisory'
assert classify(1, old.replace('old', 'new'), '', known) == 'unexpected advisory'
assert classify(1, '', '', known) == 'execution failure'
assert classify(2, old, '', known) == 'execution failure'
assert classify(0, clean, 'curl error', {}) == 'network/repository failure'
print('Audit classification OK')
