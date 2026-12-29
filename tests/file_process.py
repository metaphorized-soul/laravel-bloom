"""Real PHP workers. Run from the package root with python tests/file_process.py."""
from pathlib import Path
from subprocess import Popen, PIPE
from tempfile import TemporaryDirectory
from time import monotonic, sleep
import sys

php = sys.argv[1] if len(sys.argv) > 1 else "php"
workers = []
start = monotonic()


def wait(names):
    deadline = monotonic() + 12
    while not all((root / name).exists() for name in names):
        if monotonic() > deadline:
            raise RuntimeError(f"barrier timeout {names}")
        sleep(.005)


def launch(group, jobs):
    result = []
    for i, job in enumerate(jobs):
        proc = Popen([php, "-n", "tests/File/worker.php", str(root), job, str(i), group],
                     stdout=PIPE, stderr=PIPE, text=True)
        workers.append(proc)
        result.append(proc)
    wait(["start" + str(i) for i in range(len(jobs))])
    (root / "gostart").touch()
    return result


def finish(procs, expected=None):
    results = []
    for proc in procs:
        out, err = proc.communicate(timeout=18)
        assert proc.returncode == 0, (out, err)
        results.append(out.strip())
    if expected is None:
        expected = ["ok"] * len(procs)
    assert sorted(results) == sorted(expected), (results, expected)
    return results


def run(group, jobs, expected=None):
    for marker in root.iterdir():
        if marker.is_file() and marker.name.startswith(("start", "gostart")):
            marker.unlink()
    return finish(launch(group, jobs), expected)


def reset():
    for marker in root.iterdir():
        if marker.is_file():
            marker.unlink()


def interrupt(group, job):
    proc, = launch(group, [job])
    wait(["commit0"])
    proc.kill()
    proc.wait(timeout=5)
    assert proc.returncode != 0


def recovery():
    kills = {
        "partial": "old", "between": "old", "dataSync": "old", "dataDone": "old",
        "pendingPartial": "old", "pendingSync": "old", "before": "old", "after": "both",
        "replaceBefore": "old", "replaceAfter": "new", "clearBefore": "old",
        "clearAfter": "empty", "createBefore": "absent", "createAfter": "empty",
        "deleteBefore": "old", "deleteAfter": "absent", "stageRecovery": "absent"
    }
    faults = {
        "ambiguous": "new", "insertThrow": "both", "clearThrow": "empty",
        "createThrow": "empty", "deleteThrow": "absent", "retireFail": "new",
        "pendingFail": "old", "stageFail": "absent", "acquireFail": "old",
        "unlockFail": "both", "closeFail": "both", "shortRead": "both", "seekFail": "old",
        "laterFail": "old", "zero": "old", "flushFail": "old", "syncFail": "old"
    }
    for job, state in {**kills, **faults}.items():
        group = "r1" + job
        reset()
        if job == "stageRecovery":
            interrupt(group, "createBefore")
        elif not job.startswith("create"):
            run(group, ["prepare"])
        reset()
        watch = job in {"replaceAfter", "ambiguous", "retireFail", "clearAfter", "clearThrow",
                        "deleteAfter", "deleteThrow", "stageFail"}
        if watch:
            held = launch(group, ["watch"])
            wait(["watch0"])
            reset()
        if job in kills:
            interrupt(group, job)
        else:
            run(group, [job], ["ok" if job == "shortRead" else "StorageFailure"])
        if watch:
            (root / "gowatch").touch()
            finish(held)
        check = "absent" if state == "absent" else "check_" + state
        run(group, [check] * 2)
        run(group, ["extra"])
        run(group, ["check_" + ("empty" if state == "absent" else state) + "_extra"])
        print("killed" if job in kills else "injected", job, state, "verified twice + write + reopen")


def suite():
    run("create", ["create"] * 4, ["ok"] + ["FilterAlreadyExists"] * 3)
    run("compatible", ["compatible"] * 4)
    run("compatible", ["all"])
    winners = run("mixed", ["incompatible"] * 4, ["ok"] * 2 + ["IncompatibleConfiguration"] * 2)
    assert winners[0] == winners[2]
    print("creators OK", winners)
    run("writes", ["seed"])
    run("writes", ["writer"] * 4 + ["reader"])
    run("writes", ["union"])
    print("4 writers x 400 plus duplicates, live reader, union OK")
    for job, other, expected in [
        ("stale", "clear", "ok"), ("stale", "recreate", "ok"),
        ("stale", "rebuild", "ok"), ("race", "seed", "LifecycleConflict"),
        ("race", "recreate", "LifecycleConflict"), ("lock", "timeout", "ok")
    ]:
        reset()
        held = launch("writes", [job])
        wait(["held0"])
        run("writes", [other], ["LockTimeout" if other == "timeout" else "ok"])
        (root / "goheld").touch()
        finish(held, [expected])
        if job == "race" and other == "seed":
            run("writes", ["both"])
    reset()
    readers = launch("writes", ["shared", "shared"])
    wait(["held0", "held1"])
    run("writes", ["blockedWrite", "otherName"], ["LockTimeout"] * 2)
    run("independent", ["seed"])
    (root / "goheld").touch()
    finish(readers)
    run("writes", ["blockedWrite", "otherName"])
    for i in range(2):
        reset()
        stale = launch("writes", ["stale"])
        wait(["held0"])
        run("writes", ["recreate"])
        (root / "goheld").touch()
        finish(stale)
    run("writes", ["seed"])
    reset()
    racers = launch("writes", ["race"] * 2)
    wait(["held0", "held1"])
    (root / "goheld").touch()
    finish(racers, ["ok", "LifecycleConflict"])
    print("lifecycle, fencing and timeout OK")
    for job, expected in [("partial", "old"), ("before", "old"), ("after", "both"),
                          ("replaceBefore", "old"), ("replaceAfter", "new")]:
        run(job, ["seed"])
        reset()
        proc, = launch(job, [job])
        wait(["commit0"])
        proc.kill()
        proc.wait(timeout=5)
        run(job, [expected] * 2)
        run(job, ["seed"])
        print("killed", job, expected, "reopened twice OK")
    for job in ["fail", "replaceFail", "flushFail", "syncFail", "zero", "short"]:
        run(job, ["seed"])
        run(job, [job], ["ok" if job == "short" else "StorageFailure"])
        run(job, ["both" if job == "short" else "old"])
    print("insert and rebuild rename failures, flush/sync failures, zero and short writes OK")


Path(".build").mkdir(exist_ok=True)
with TemporaryDirectory(dir=".build") as tmp:
    root = Path(tmp).resolve()
    try:
        suite()
        recovery()
    finally:
        for p in workers:
            if p.poll() is None:
                p.kill()
            p.wait(timeout=5)
print(len(workers), "PHP processes", round(monotonic() - start, 3), "seconds")
