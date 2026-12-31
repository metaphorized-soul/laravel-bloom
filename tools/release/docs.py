"""Check package links, exact casing, examples and production sizing from the root."""
import json,re,subprocess as sp,sys
from pathlib import Path
from decimal import Decimal as D,localcontext,ROUND_CEILING

def sizing():
    code=r'''require 'vendor/autoload.php';
    foreach([1000,10000,100000,1000000] as $n) foreach([0.01,0.001,0.0001] as $p){
        $opts=['capacity'=>$n,'error_rate'=>$p];
        $d=SunnyNath\Bloom\Core\Algorithms\FilterSizer::calculate(new SunnyNath\Bloom\Core\ValueObjects\FilterOptions($opts));
        $row=[$n,$p,$d->bitCount,$d->hashCount,$d->byteCount];
        foreach([4,8,16] as $w)$row[]=(new SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions($opts+['counter_bits'=>$w,'max_bytes'=>67108864]))->byteCount;
        echo implode(' | ',$row)."\n";
    }'''
    result=sp.check_output(['php','-n','-r',code],text=True)
    with localcontext() as ctx:
        ctx.prec=60
        for line in result.splitlines():
            n,p,m,k,b,c4,c8,c16=map(D,line.split('|'))
            assert (m,k)==min(((i/(1-(1-p**(1/D(i)))**(1/n))).to_integral_value(rounding=ROUND_CEILING),i) for i in range(1,65))
            assert [b,c4,c8,c16]==[(m*w/8).to_integral_value(rounding=ROUND_CEILING) for w in (1,4,8,16)]
    return result

def check():
    root=Path.cwd()
    pages=[*root.glob('*.md'),*(root/'docs').rglob('*.md')]
    links=examples=0
    for page in pages:
        text=page.read_text(encoding='utf8')
        for dest in re.findall(r'\]\(([^) ]+)\)',text):
            if '://' in dest or dest.startswith('mailto:'):continue
            file,_,anchor=dest.partition('#')
            path=(page.parent/file if file else page).resolve()
            assert path.is_relative_to(root) and path.exists(),(page.name,dest)
            here=root
            for part in path.relative_to(root).parts:
                assert part in {p.name for p in here.iterdir()},(page.name,dest)
                here/=part
            if anchor:
                titles=re.findall(r'^#+ (.+)$',path.read_text(encoding='utf8'),re.M)
                assert anchor in [re.sub(r'[^\w -]','',s.lower()).replace(' ','-') for s in titles],(page.name,dest)
            if '--inventory' in sys.argv:print(json.dumps(dict(path=page.relative_to(root).as_posix(),link=dest,valid=True)))
            links+=1
        for block in re.findall(r'^\x60{3}php\n(.*?)^\x60{3}',text,re.M|re.S):
            if block.startswith("'"):block='return [\n'+block+'];'
            code=block if block.startswith('<?php') else '<?php\n'+block
            result=sp.run(['php','-n','-l'],input=code,text=True,encoding='utf8',capture_output=True)
            assert not result.returncode,(page.name,result.stdout,code[:90])
            if '--inventory' in sys.argv:print(json.dumps(dict(path=page.relative_to(root).as_posix(),snippet=examples,lint=True)))
            examples+=1
    assert sizing() in Path('docs/capacity-planning.md').read_text(encoding='utf8')
    print('DOCS',len(pages),'links',links,'syntax',examples,'decimal sizing 12 PASS')

if __name__=='__main__':
    if '--table' in sys.argv:print(sizing(),end='')
    else:check()
