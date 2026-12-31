"""Export the working tree without touching its index, branches or tags."""
import hashlib,json,os,shutil,subprocess as sp,sys,tempfile,zipfile
from pathlib import Path,PurePosixPath

out=Path(sys.argv[1]).resolve()
out.mkdir(parents=True,exist_ok=True)
files=sp.check_output(['git','ls-files','-z','--cached','--others','--exclude-standard']).decode().strip('\0').split('\0')
def digest(data):return hashlib.sha256(data).hexdigest()
def verify(kind,path):
    target=out/('sunnynath-laravel-bloom-'+kind+'-dist.zip')
    shutil.copyfile(path,target)
    with zipfile.ZipFile(target) as z:
        assert not z.testzip()
        names=z.namelist()
        assert len(names)==len(set(n.casefold() for n in names))
        manifest={}
        for name in names:
            mode=z.getinfo(name).external_attr >> 16
            assert mode & 0o170000 in (0,0o100000,0o040000)
            if not name.endswith('/'):assert not mode & 0o111
            p=PurePosixPath(name)
            assert not p.is_absolute() and '..' not in p.parts and ':' not in name and '\\' not in name
            if name.endswith('/'):continue
            assert name in files and (name.startswith(('src/','config/','database/','docs/')) or name in ['README.md','composer.json','CHANGELOG.md','CONTRIBUTING.md','SECURITY.md','LICENSE']),name
            assert not name.startswith('docs/development/')
            assert z.read(name)==Path(name).read_bytes(),name
            manifest[name]=digest(z.read(name))
        expected={n for n in files if n.startswith(('src/','config/','database/','docs/')) and not n.startswith('docs/development/')}
        assert expected.issubset(manifest),expected-set(manifest)
        assert {'LICENSE','composer.json','README.md','CHANGELOG.md','SECURITY.md','CONTRIBUTING.md'}.issubset(manifest)
        (out/(kind+'-dist.json')).write_text(json.dumps(manifest,sort_keys=True,indent=2))
        print(kind,len(names),len(manifest),target.stat().st_size,digest(target.read_bytes()))
        return manifest

with tempfile.TemporaryDirectory() as tmp:
    work=Path(tmp)/'source'
    for name in files:
        p=Path(name)
        assert p.is_file() and not p.is_symlink() and p.resolve().is_relative_to(Path.cwd().resolve())
        assert not set(p.parts)&{'.git','.build','vendor','node_modules'} and not p.name.startswith('.env')
        dest=work/p
        dest.parent.mkdir(parents=True,exist_ok=True)
        shutil.copyfile(p,dest)
    def git(*args,data=None):
        return sp.check_output(['git',*args],cwd=work,input=data).strip()
    git('init','--quiet')
    blobs=iter(git('hash-object','-w','--stdin-paths',data=('\n'.join(files)+'\n').encode()).splitlines())
    tree={}
    for f in files:
        node=tree
        for part in Path(f).parts[:-1]:node=node.setdefault(part,{})
        node[Path(f).name]=next(blobs)
    def build(tree):
        lines=[]
        for k,v in tree.items():
            lines.append((b'040000 tree '+build(v) if isinstance(v,dict) else b'100644 blob '+v)+b'\t'+k.encode()+b'\0')
        return git('mktree','-z',data=b''.join(lines))
    tree_id=build(tree).decode()
    a=Path(tmp)/'git.zip'
    if sp.check_output(['git','status','--porcelain']):
        git('archive','--format=zip','--output='+str(a),tree_id)
    else:
        sp.run(['git','archive','--format=zip','--output='+str(a),'HEAD'],check=True)
    g=verify('git',a)
    # Composer should see a plain library directory without repository metadata.
    (work/'.git').rename(Path(tmp)/'snapshot.git')
    sp.run([shutil.which('composer'),'archive','--no-plugins','--no-scripts','--format=zip','--file=composer','--dir='+tmp],cwd=work,check=True,env=dict(os.environ,COMPOSER_ROOT_VERSION='dev-local'))
    assert g==verify('composer',Path(tmp)/'composer.zip')
