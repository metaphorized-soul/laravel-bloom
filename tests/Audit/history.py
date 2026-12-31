"""Run in a checkout with the BLOOM-014 commit and Composer dependencies."""
import subprocess as sp
from pathlib import Path
from tempfile import TemporaryDirectory
import zipfile
import io

with TemporaryDirectory() as tmp:
    root=Path(tmp)
    rev='8b42e4cd6ecb0e1c1ecc644664c22a76bb3f0b5c'
    with zipfile.ZipFile(io.BytesIO(sp.check_output(['git','archive','--format=zip',rev,'src']))) as z:
        z.extractall(root)
    preload=root/'history.php'
    preload.write_text("""<?php
    $loader=require 'vendor/autoload.php';
    $loader->setPsr4('SunnyNath\\\\Bloom\\\\',__DIR__.'/src');
    if (!str_starts_with(realpath((new ReflectionClass(SunnyNath\\Bloom\\Drivers\\File\\FileStore::class))->getFileName()),__DIR__)) throw new RuntimeException;
    """)
    for driver in ['file','sqlite']:
        with TemporaryDirectory() as db:
            args=['tests/Audit/local.php',db,driver]
            sp.run(['php','-d',f'auto_prepend_file={preload}',*args,'save'],check=True)
            sp.run(['php',*args,'open'],check=True)
            print(rev,driver,'PASS')
