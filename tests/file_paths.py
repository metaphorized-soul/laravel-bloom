"""Probe links and lock ownership in a fresh, private test directory."""
import os
from pathlib import Path
from subprocess import check_output
from tempfile import TemporaryDirectory

probe = r"""
require 'vendor/autoload.php';
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
try {
    $store = new FileStore(new FileStoreOptions($argv[1]));
    $store->getOrCreate(new FilterName('users'))->add('retained');
    $store->verify(new FilterName('users'));
    echo 'ok';
} catch (StorageFailure $e) {
    echo 'refused';
}
"""


def check(path, expected):
    result = check_output(["php", "-n", "-r", probe, str(path)], text=True)
    assert result == expected, result


Path(".build").mkdir(exist_ok=True)
with TemporaryDirectory(dir=".build") as directory:
    root = Path(directory).resolve()
    store = root / "private"
    check(store, "ok")
    scope, = store.iterdir()
    lock = scope / "scope.lock"
    identity = lock.stat().st_ino
    target = root / "sentinel"
    target.write_bytes(b"preserve")
    folder, = scope.glob("f*")
    if os.name != "nt":
        upper = root / "PRIVATE"
        if not upper.exists():
            check(upper, "ok")
            assert not upper.samefile(store)
            print("case-sensitive roots remain distinct")
        for item in (store, scope, folder, lock, folder / "head", folder / "0"):
            assert item.stat().st_mode & 0o077 == 0
    else:
        check(root / "PRIVATE", "ok")
        assert len(list(root.glob("private"))) == 1
    pending = folder / "pending"
    os.link(target, pending)
    check(store, "refused")
    pending.unlink()
    try:
        pending.symlink_to(target)
    except OSError as error:
        if os.name != "nt" or error.winerror != 1314:
            raise
        print("Symlink probe NOT RUN, privilege unavailable")
    else:
        check(store, "refused")
        pending.unlink()
        alias = root / "alias"
        alias.symlink_to(store, target_is_directory=True)
        check(alias, "refused")
        alias.unlink()
        print("file and directory links refused")
    check(store, "ok")
    assert lock.stat().st_ino == identity and target.read_bytes() == b"preserve"
    print("hard link refused, sentinel and lock preserved")
