"""Install an actual ZIP in a fresh consumer. Framework mode runs inside the disposable integration runner."""
import hashlib,json,os,re,shutil,subprocess as sp,sys,tempfile,zipfile
from pathlib import Path

archive=Path(sys.argv[1]).resolve()
major=sys.argv[2] if len(sys.argv)>2 else 'standalone'
name='sunnynath/laravel-bloom'
with zipfile.ZipFile(archive) as z:
    meta=json.loads(z.read('composer.json'))
assert meta['name']==name and 'version' not in meta
meta.update(version='dev-local',dist=dict(type='zip',url=archive.as_uri(),shasum=hashlib.sha1(archive.read_bytes()).hexdigest()))
fresh=sys.argv[3:]==['--fresh']
if fresh:
    assert major in ('standalone','12','13')
    meta['version']='1.0.0'
composer=shutil.which('composer')
def run(*cmd,env=None):
    return sp.run(cmd,cwd=app,env=env,check=True)
def php(code,*flags):
    run('php',*flags,'-r',code)
def examples(page,kind='php',section=None):
    text=(pkg/page).read_text(encoding='utf8')
    if section:
        _,heading,text=text.partition('## '+section+'\n')
        assert heading,section
        text=text.split('\n## ',1)[0]
    return re.findall(r'^\x60{3}'+kind+r'\n(.*?)^\x60{3}',text,re.M|re.S)
with tempfile.TemporaryDirectory() as tmp:
    app=Path(tmp)
    if fresh:
        root={'name':'local/release-check','repositories':[{'type':'package','package':meta}],'require':{name:'^1.0'}}
        if major!='standalone':
            root['require']['laravel/framework']='^'+major+'.0'
            root['autoload']={'psr-4':{'App\\':'app/'}}
            for folder in ['app','bootstrap/cache','config','storage/framework/views','storage/logs','routes']:
                (app/folder).mkdir(parents=True)
            for src,dest in [('app.php','bootstrap/app.php'),('config.php','config/app.php'),('artisan.php','artisan')]:
                shutil.copyfile(Path('tests/Laravel')/src,app/dest)
        (app/'composer.json').write_text(json.dumps(root))
        assert not (app/'composer.lock').exists()
    elif len(sys.argv)==2:
        root={'name':'local/release-check','repositories':[{'type':'package','package':meta},{'packagist.org':False}],'require':{name:'dev-local'}}
        (app/'composer.json').write_text(json.dumps(root))
    else:
        assert Path.cwd()==Path('/work') and major in ('standalone','10','11','12','13')
        app=Path('.build/consumer-'+major).resolve()
        previous=app.with_name('source-'+major)
        app.rename(previous)
        shutil.copytree(previous,app,ignore=shutil.ignore_patterns('vendor'))
        (app/'app').mkdir(exist_ok=True)
        manifest=app/'composer.json'
        root=json.loads(manifest.read_bytes())
        root['autoload']={'psr-4':{'App\\':'app/'}}
        manifest.write_text(json.dumps(root))
        lock=json.loads((app/'composer.lock').read_bytes())
        # Preserve the audited dependency graph. Replace only the local distribution.
        local,=[i for i,p in enumerate(lock['packages']) if p['name']==name]
        lock['packages'][local]=meta
        (app/'composer.lock').write_text(json.dumps(lock))
    run(composer,'install','--no-dev','--no-scripts','--no-plugins','--prefer-dist','--no-progress','--no-interaction')
    if fresh:
        versions={p['name']:p['version'] for p in json.loads((app/'composer.lock').read_bytes())['packages']}
        assert versions[name]=='1.0.0' and 'phpunit/phpunit' not in versions
        if major=='standalone':assert len(versions)==1
        run(composer,'audit','--locked','--no-interaction')
        print('RESOLVED',json.dumps(dict(root=root,versions=versions)),flush=True)
    pkg=app/'vendor'/name
    assert pkg.resolve()==pkg and not (pkg/'tests').exists()
    with zipfile.ZipFile(archive) as z:
        for f in z.namelist():
            if not f.endswith('/'):assert (pkg/f).read_bytes()==z.read(f),f
    run(composer,'check-platform-reqs','--no-dev')
    probe=r'''$loader=require 'vendor/autoload.php';
    $path=(new ReflectionClass(\SunnyNath\Bloom\Core\Algorithms\FilterSizer::class))->getFileName();
    if(!str_starts_with(realpath($path),realpath('vendor/sunnynath/laravel-bloom').DIRECTORY_SEPARATOR))throw new Exception;
    if(class_exists('SunnyNath\Bloom\Tests\TestCase'))throw new Exception;'''
    php(probe)
    run(composer,'dump-autoload','--no-dev','--classmap-authoritative','--no-scripts','--no-plugins')
    php(probe+'if(!$loader->isClassMapAuthoritative())throw new Exception;')
    if major=='standalone':
        php(probe+r"""if(class_exists('Illuminate\Foundation\Application')||class_exists('PHPUnit\Framework\TestCase'))throw new Exception;""",'-n')
        if os.getenv('BLOOM_UPGRADE_FIXTURE'):
            php(probe+r'''$s=new SunnyNath\Bloom\Drivers\File\FileStore(new SunnyNath\Bloom\Drivers\File\FileStoreOptions(getenv('BLOOM_UPGRADE_FIXTURE')));
            $n=new SunnyNath\Bloom\Core\ValueObjects\FilterName('legacy');
            $f=$s->open($n);$f->addOnce(7,file_get_contents(getenv('BLOOM_UPGRADE_TOKEN')));
            if($f->countingStatistics()->occurrences!==2)throw new Exception;
            $f->removeKnownPresent(7);$s->verify($n);
            if(!$s->open($n)->mightContain(7)||$f->countingStatistics()->occurrences!==1)throw new Exception;''','-n')
            print('UPGRADE generation receipt multiplicity PASS')
        for page in ['README.md','docs/standalone-php.md','docs/counting-bloom.md']:
            for i,block in enumerate(examples(page)):
                if not block.startswith('<?php'):continue
                check={'README.md':"if(!$filter->mightContain('post-12'))throw new Exception;",'docs/standalone-php.md':'if(!$possible)throw new Exception;', 'docs/counting-bloom.md':'if($remaining!==1)throw new Exception;'}[page]
                (app/'example.php').write_text(block+check)
                run('php',*([] if 'PDO' in block else ['-n']),'example.php')
                print('EXAMPLE',page,i,'PASS')
        php(probe+r"""$s=new SunnyNath\Bloom\Drivers\File\FileStore(new SunnyNath\Bloom\Drivers\File\FileStoreOptions(__DIR__.'/private-index'));
        $n=new SunnyNath\Bloom\Core\ValueObjects\FilterName('books');$s->verify($n);if(!$s->open($n)->mightContain(65))throw new Exception;""".replace('__DIR__','getcwd()'),'-n')
    else:
        run('php','artisan','package:discover')
        laravel,=examples('README.md',section='Laravel')
        boot=r"""require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();"""
        php(boot+laravel+'if(!$possible)throw new Exception;')
        run('php','artisan','list','bloom')
        if fresh:
            run('php','artisan','vendor:publish','--tag=bloom-config')
            assert (app/'config/bloom.php').read_bytes()==(pkg/'config/bloom.php').read_bytes()
            run('php','artisan','config:cache')
            php(boot+laravel+'if(!$possible)throw new Exception;')
            run('php','artisan','config:clear')
        run('php','artisan','vendor:publish','--tag=bloom-migrations')
        migration,=(app/'database/migrations').glob('*bloom*.php')
        assert migration.read_bytes()==(pkg/'database/migrations'/migration.name).read_bytes()
        demo,=examples('README.md','sh','Artisan commands')
        for cmd in demo.splitlines():run(*cmd.split())
        for cmd in examples('docs/artisan.md','sh')[0].splitlines():run(*cmd.split())
        (app/'resources/views').mkdir(parents=True,exist_ok=True)
        if major=='10':
            (app/'storage/framework/views').mkdir(parents=True,exist_ok=True)
            (app/'config/view.php').write_text("<?php return ['paths'=>[resource_path('views')],'compiled'=>storage_path('framework/views')];")
        os.environ.update(CACHE_STORE='array',CACHE_DRIVER='array')
        run('php','artisan','optimize')
        run('php','artisan','optimize:clear')
        manifest=app/'composer.json'
        original=manifest.read_bytes()
        try:
            root=json.loads(original)
            root['extra']={'laravel':{'dont-discover':[name]}}
            manifest.write_text(json.dumps(root))
            run('php','artisan','package:discover')
            php(boot+r"""$p=SunnyNath\Bloom\Laravel\Providers\BloomServiceProvider::class;
            if($app->getProvider($p))throw new Exception;
            $app->register($p);"""+laravel+'if(!$possible)throw new Exception;')
        finally:
            manifest.write_bytes(original)
            run('php','artisan','package:discover')
        print('EXAMPLE facade manual discovery optimize migration artisan PASS')
    print('DIST',major,'ZIP authoritative verified',flush=True)
