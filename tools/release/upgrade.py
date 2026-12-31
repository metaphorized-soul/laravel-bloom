"""Use the approved source object to create a prior-generation fixture outside the consumer."""
from pathlib import Path
from tempfile import TemporaryDirectory
import io,zipfile,shutil,subprocess as sp,sys
with TemporaryDirectory() as tmp:
    root=Path(tmp)
    old=root/'prior'
    with zipfile.ZipFile(io.BytesIO(sp.check_output(['git','archive','--format=zip','c0adcc2f91847d35d370e45c2ff2273834a57a79','src']))) as z:
        z.extractall(old)
    data=root/'state'
    data.mkdir()
    code=r"""use SunnyNath\Bloom\Drivers\File\FileStore;
    use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
    use SunnyNath\Bloom\Core\ValueObjects\FilterName;
    use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
    $s=new FileStore(new FileStoreOptions(getenv('FIXTURE')));
    $n=new FilterName('legacy');"""
    import os
    env=dict(os.environ,FIXTURE=str(data))
    sp.run(['php','-n','-r',r"""spl_autoload_register(function($c){require 'src/'.str_replace(chr(92),'/',substr($c,16)).'.php';});"""+code+r"""
    $f=$s->createCounting($n,new CountingFilterOptions(['capacity'=>1000]));
    $f->add(7);$id=$f->operationId();$f->addOnce(7,$id);file_put_contents('receipt',$id);"""],check=True,cwd=old,env=env)
    app=root/'app'
    app.mkdir()
    (old/'receipt').rename(app/'receipt')
    shutil.rmtree(old)
    # Only the fixture and ZIP are available to the installed probe.
    env['BLOOM_UPGRADE_FIXTURE']=str(data)
    env['BLOOM_UPGRADE_TOKEN']=str(app/'receipt')
    sp.run([sys.executable,'tools/release/consumer.py',sys.argv[1]],check=True,env=env)
