"""Only tolerate reviewed advisories in byte-identical legacy fixtures."""
import hashlib
import json
from pathlib import Path
import re
import shutil
import subprocess
import sys


def classify(code, output, errors, allowed):
    if re.search(r'network|repository|repo\.|packagist|timeout|curl|download|cached|http|ssl|dns', errors, re.I):
        return 'network/repository failure'
    if code not in (0, 1) or errors.strip():
        return 'execution failure'
    try:
        result = json.loads(output)
        rows = result['advisories']
        if result['abandoned'] or result.get('filter') or result.get('cooldown'):
            return 'unexpected policy finding'
        if rows in ([], {}):
            return 'clean' if code == 0 else 'execution failure'
        if not isinstance(rows, dict) or code != 1:
            return 'execution failure'
        for package, findings in rows.items():
            if not isinstance(findings, list) or not findings:
                return 'execution failure'
            for finding in findings:
                if finding['packageName'] != package or finding['advisoryId'] not in allowed.get(package, []):
                    return 'unexpected advisory'
        return 'known legacy advisories'
    except (ValueError, KeyError, TypeError):
        return 'execution failure'


if __name__ == '__main__':
    directory, fixture = sys.argv[1:]
    reference = json.loads(Path(__file__).with_name('legacy.json').read_bytes()).get(fixture, {})
    digest = hashlib.sha256((Path(directory) / 'composer.lock').read_bytes()).hexdigest()
    allowed = reference['advisories'] if digest == reference.get('sha256') else {}
    run = subprocess.run([shutil.which('composer') or 'composer', 'audit', '--locked', '--format=json', '--no-interaction'],
                         cwd=directory, capture_output=True, encoding='utf-8')
    status = classify(run.returncode, run.stdout, run.stderr, allowed)
    print('Composer audit', fixture, status)
    sys.exit(0 if status in ('clean', 'known legacy advisories') else 1)
