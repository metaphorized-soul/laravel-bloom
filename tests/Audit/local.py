import subprocess as sp
from tempfile import TemporaryDirectory

with TemporaryDirectory() as tmp:
    sp.run(['php','-n','tests/Audit/snapshot.php',tmp],check=True)
for driver in ['file','sqlite']:
    for limit in [16,32,64,128,256]:
        with TemporaryDirectory() as folder:
            args=['php']+(['-n'] if driver=='file' else [])
            args+=['-d','disable_functions=exec,shell_exec,system,proc_open,popen,pcntl_fork','-d',f'memory_limit={limit}M','tests/Audit/local.php',folder,driver]
            sp.run(args+['cycle'],check=True)
    with TemporaryDirectory() as folder:
        sp.run(['php','tests/Audit/local.php',folder,driver,'issue'],check=True)
