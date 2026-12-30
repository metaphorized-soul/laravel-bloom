"""Independent PDO workers. Only point BLOOM_TEST_DSN at a disposable test database."""
import os
from pathlib import Path
import secrets
from subprocess import Popen, PIPE
import sys
from tempfile import TemporaryDirectory
from time import monotonic, sleep

php = sys.argv[1] if len(sys.argv) > 1 else "php"
start = monotonic()
children = []


def wait(marker):
    deadline = monotonic() + 20
    while not (root / marker).exists():
        if monotonic() > deadline:
            raise RuntimeError("timeout " + marker)
        sleep(.003)


def launch(*jobs):
    for f in root.glob("*ready*"):
        f.unlink()
    procs = []
    for i, job in enumerate(jobs):
        child = Popen([php, "tests/Database/worker.php", str(root), prefix, job, str(i)],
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
        out, err = child.communicate(timeout=30)
        assert child.returncode == 0, (out, err)
        for line in err.splitlines():
            if line.startswith('{"worker":'):
                print(line, flush=True)
        results.append(out.strip())
    assert sorted(results) == sorted(expected or ["ok"] * len(procs)), results
    return results


def run(*jobs, expected=None):
    return finish(launch(*jobs), expected)


def setup(seed=False):
    global prefix
    prefix = "t" + secrets.token_hex(6) + "_"
    for marker in ["held0", "goheld", "kill0", "retry0", "goretry"]:
        (root / marker).unlink(missing_ok=True)
    run("install")
    if seed:
        run("seed")


def suite():
    setup()
    run(*["create"] * 4, expected=["ok"] + ["FilterAlreadyExists"] * 3)
    setup()
    run(*["compatible"] * 4)
    run("check_compatible")
    setup()
    outcome = run(*["mixed"] * 4, expected=["ok"] * 2 + ["IncompatibleConfiguration"] * 2)
    assert outcome[0] == outcome[2]
    setup()
    run(*["limit"] * 4, expected=["ok"] + ["InvalidConfiguration"] * 3)
    setup(True)
    run(*["writer"] * 4, "duplicate", "duplicate", "reader", "reader")
    run("check_union")
    print("creation, count, duplicate and 4 x 400 writers with two readers and exact union OK")
    for job, action, state in [("race", "add", "both"), ("race", "clear", "empty"),
                               ("watch", "recreate", "empty"), ("race", "dup", "old")]:
        setup(True)
        held = launch(job)
        wait("held0")
        run("check_old")
        if action == "add":
            run("update")
        elif action == "dup":
            run("seed")
        else:
            run(action)
        (root / "goheld").touch()
        finish(held, ["LifecycleConflict" if job == "race" else "ok"])
        run("check_" + state)
    if not os.getenv("BLOOM_TEST_DSN"):
        setup(True)
        held = launch("hold")
        wait("held0")
        blocked = launch("timeout")
        wait("retry0")
        (root / "goheld").touch()
        finish(held)
        (root / "goretry").touch()
        finish(blocked)
        print("SQLite busy exhausted 3 starts, 2 retries, same connection recovered")
    print("rebuild reads, conflicts and stale writer OK")
    contention(3 if not os.getenv('BLOOM_TEST_DSN') else 1)
    faults()


def contention(rounds):
    for mode in ['benchSame'] + ['benchDifferent'] * rounds + ['benchSeparate']:
        setup()
        run("prepareBench")
        for marker in root.glob("*timed*"):
            marker.unlink()
        group = launch(*[mode]*4)
        for i in range(4):
            wait(f"timed{i}")
        (root / "gotimed").touch()
        finish(group)
        if mode == 'benchDifferent':
            run('verifyDifferent')
        print(mode, "4x50 inserts ms", [round(float((root / f"ms{i}").read_text()),2) for i in range(4)])


def faults():
    for op, committed in [("create", "empty"), ("add", "both"), ("clear", "empty"),
                          ("rebuild", "new"), ("delete", "absent")]:
        for event in ["before", "after", "throw"] + (["page", "abortPage", "abortMeta", "abortSelect", "abort", "start", "startThrow", "startFalse", "guard"] if op == "add" else []):
            setup(op != "create")
            child, = launch(op + "_" + event)
            if event in ("before", "after", "page"):
                wait("kill0")
                child.kill()
                assert child.wait(timeout=10) != 0
            else:
                finish([child])
            state = committed if event in ("after", "throw") else ("absent" if op == "create" else "old")
            run("check_" + state)
            run("extra")
            run("check_" + ("empty" if state == "absent" else state) + "_extra")
            print(op, event, state, "OK")


Path(".build").mkdir(exist_ok=True)
with TemporaryDirectory(dir=".build") as tmp:
    root = Path(tmp).resolve()
    try:
        if '--contention' in sys.argv:
            assert not os.getenv('BLOOM_TEST_DSN')
            contention(5)
        else:
            suite()
    finally:
        for p in children:
            if p.poll() is None:
                p.kill()
            p.wait(timeout=5)
print(len(children), "workers", round(monotonic() - start, 3), "seconds")
