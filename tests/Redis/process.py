"""Independent Redis workers. Use BLOOM_REDIS_PORT for a disposable loopback server only."""
from pathlib import Path
import secrets
from subprocess import Popen, PIPE
import sys
import os
from tempfile import TemporaryDirectory
from time import monotonic, sleep

php = sys.argv[1] if len(sys.argv) > 1 and sys.argv[1] != "--native" else "php"
command = [php]
if os.getenv("BLOOM_REDIS_EXT"):
    command.extend(["-d", "extension=" + os.environ["BLOOM_REDIS_EXT"]])
native = "--native" in sys.argv
start = monotonic()
children = []


def wait(marker):
    deadline = monotonic() + 20
    while not (root / marker).exists():
        for child in children:
            if child.poll() and child.returncode > 0 and child.stderr and not child.stderr.closed:
                raise RuntimeError(child.communicate())
        if monotonic() > deadline:
            raise RuntimeError("timeout " + marker)
        sleep(.003)


def launch(*jobs):
    for f in root.glob("*ready*"):
        f.unlink()
    procs = []
    for i, job in enumerate(jobs):
        client = mode
        if mode == "mixed":
            client = "phpredis" if (len(children) % 2) else "predis"
        child = Popen([*command, "tests/Redis/worker.php", str(root), prefix, job, str(i), client, "native" if native else "bitmap"],
                      stdout=PIPE, stderr=PIPE, text=True)
        children.append(child)
        procs.append(child)
    for i in range(len(procs)):
        wait(f"ready{i}")
    (root / "goready").touch()
    return procs


def finish(procs, expected=None):
    results = []
    for child in procs:
        out, err = child.communicate(timeout=120 if os.getenv("BLOOM_REDIS_EMULATED") else 30)
        assert child.returncode == 0 and not err, (out, err)
        results.append(out.strip())
    assert sorted(results) == sorted(expected or ["ok"] * len(procs)), results
    return results


def run(*jobs, expected=None):
    return finish(launch(*jobs), expected)



def setup(seed=True):
    global prefix
    prefix = "t" + secrets.token_hex(8)
    for marker in root.iterdir():
        marker.unlink()
    if seed:
        run("seed")


def suite():
    setup(False)
    run(*["create"]*4, expected=["ok"]+["FilterAlreadyExists"]*3)
    setup(False)
    run(*["compatible"]*4)
    run("check_compatible")
    setup(False)
    run(*["mixed"]*4, expected=["ok"]*2+["IncompatibleConfiguration"]*2)
    setup(False)
    run(*["quota"]*4, expected=["ok"]+["InvalidConfiguration"]*3)
    print("exclusive, compatible, mixed and quota OK")
    setup()
    start_group = monotonic()
    run(*["writer"]*4,"duplicate","duplicate","reader","reader","different")
    print("1600 distinct plus duplicate writers, readers and different filter",round(monotonic()-start_group,3))
    run("check_union")
    if native:
        assert len(list(root.glob("ack*"))) == 32
        print("32 acknowledged blocks, 1600 values, union verified", (root/"counters").read_text())
    for action,state in [("add","both"),("seed","old"),("clear","empty"),("delete","absent"),("recreate","empty")]:
        setup()
        held = launch("race" if action!="recreate" else "watch")
        wait("held0")
        run("check_old")
        run(action)
        (root/"goheld").touch()
        finish(held,["LifecycleConflict" if action!="recreate" else "StaleFilterHandle"])
        run("check_"+state)
    setup()
    if native:
        held = launch("race")
        wait("held0")
        run("contend", expected=["LifecycleConflict"])
        (root/"goheld").touch()
        finish(held)
    else:
        held=launch("race","race")
        wait("held0")
        wait("held1")
        (root/"goheld").touch()
        finish(held,["ok","LifecycleConflict"])
    run("check_new")
    print("retained union, stale writer and competing rebuilds OK")
    if mode != "predis":
        return
    cases = [("create","empty"),("add","both"),("replace","new"),("delete","absent")]
    if native:
        cases.extend([("begin","old"),("fill","old")])
    for op, committed in cases:
        for event in ["killBefore","killAfter","throwBefore","throwAfter"] + ([] if native else ["script"]):
            setup(op!="create")
            child,=launch(op+"_"+event)
            if event.startswith("kill"):
                wait("kill0")
                child.kill()
                assert child.wait(timeout=10)!=0
                child.communicate()
            else:
                finish([child])
            state=committed if event.endswith("After") else ("absent" if op=="create" else "old")
            run("check_"+state)
            run("extra")
            run("check_"+("empty" if state=="absent" else state)+"_extra")
            print(op,event,state,"OK")


Path(".build").mkdir(exist_ok=True)
with TemporaryDirectory(dir=".build") as tmp:
    root = Path(tmp).resolve()
    try:
        for mode in ("predis", "phpredis", "mixed"):
            tick, count = monotonic(), len(children)
            suite()
            print(mode, len(children)-count, "workers", round(monotonic()-tick, 3), "seconds")
    finally:
        for p in children:
            if p.poll() is None:
                p.kill()
            p.wait(timeout=5)
print(len(children), "workers", round(monotonic() - start, 3), "seconds")
