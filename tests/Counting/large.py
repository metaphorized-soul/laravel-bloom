from tempfile import TemporaryDirectory
from pathlib import Path
import subprocess

print('driver,width,operation,statement_executions,peak_bytes,extra_bytes,files_bytes')
for driver in ['file','sqlite']:
    for width in ['4','8','16']:
        with TemporaryDirectory() as root:
            for mode,limit in [('create','256M'),('read','14M')]:
                out=subprocess.check_output(['php','-d','memory_limit='+limit,'tests/Counting/large.php',driver,root,mode,width],text=True)
                size=sum(p.stat().st_size for p in Path(root).rglob('*') if p.is_file())
                for line in out.splitlines():
                    print(line,size,sep=',')
