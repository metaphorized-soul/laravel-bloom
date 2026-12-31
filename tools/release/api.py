"""Public surface candidates. Include inherited contracts separately and flag internal declarations."""
from pathlib import Path
import json,re
def collect():
    inventory={}
    for path in sorted(Path('src').rglob('*.php')):
        text=path.read_text(encoding='utf8')
        ns=re.search(r'^namespace (.+);',text,re.M)[1]
        name=ns+'\\'+path.stem
        assert name=='SunnyNath\\Bloom\\'+'\\'.join(path.relative_to('src').with_suffix('').parts)
        inventory[name]=dict(internal='@internal' in text.split('{',1)[0],
            declaration=re.search(r'(?m)^.*\b(?:class|interface|enum|trait) '+path.stem+r'\b[^{]*',text)[0].strip(),
            members=[' '.join(m.split()) for m in re.findall(r'(?m)^    (?:final )?(?:public |case )[^;{]+',text)])
    return inventory
command=Path('src/Laravel/Console/BloomCommand.php').read_text()
print(json.dumps(dict(command_names=re.findall(r"^        '([a-z]+)' => '",command,re.M)[:8],types=collect(),config=Path('config/bloom.php').read_text(encoding='utf8').splitlines(),commands=Path('src/Laravel/Console/BloomCommand.php').read_text().split('$this->signature = ')[1].split(';')[0]),indent=2))
