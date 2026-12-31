"""One disposable localhost socket. Never log payloads or connection parameters."""
import os, socket, select, subprocess as sp, sys
from pathlib import Path
from tempfile import TemporaryDirectory

server=sys.argv[1]
assert os.getenv('BLOOM_AUDIT_DISPOSABLE')=='yes'
redis=server in ('phpredis','predis')
address={'mysql':('mysql',3306),'mariadb':('mariadb',3306),'postgres':('postgres',5432),
         'phpredis':('127.0.0.1',6379),'predis':('127.0.0.1',6379)}[server]
for mode in (['standard','scalable','add','remove','replay'] if redis else ['add','remove']):
    with TemporaryDirectory() as td, socket.socket() as listener:
        listener.bind(('127.0.0.1',0))
        listener.listen(1)
        listener.settimeout(20)
        flag=Path(td)/'armed'
        args=['php','tests/Audit/response.php',server,mode,str(listener.getsockname()[1]),str(flag)]
        with sp.Popen(args) as worker:
            try:
                peer,_=listener.accept()
                listener.close()
                with peer,socket.create_connection(address,timeout=15) as db:
                    data=b''
                    while True:
                        ready=select.select([peer,db],[],[],15)[0]
                        assert ready,'proxy idle'
                        if peer in ready:
                            buf=peer.recv(65536)
                            assert buf,'client closed before cut'
                            if flag.exists():
                                data=(data+buf)[-131072:]
                            db.sendall(buf)
                        if db in ready:
                            reply=db.recv(65536)
                            assert reply,'server closed before cut'
                            if redis:
                                op=b'add' if mode=='standard' else (b'snapshot' if mode=='replay' else b'writePages')
                                cut=b'\r\n'+op+b'\r\n' in data
                            else:
                                cut=b'COMMIT' in data.upper()
                            if cut:
                                if redis:
                                    assert reply.startswith(b'*') and b'ok' in reply
                                elif server=='postgres':
                                    assert b'COMMIT' in reply
                                else:
                                    assert len(reply)>4 and reply[4]==0
                                print('CUT',server,mode,'success bytes withheld',len(reply),flush=True)
                                break
                            peer.sendall(reply)
                            data=b''
                assert worker.wait(timeout=30)==0
            finally:
                if worker.poll() is None:
                    worker.kill()
