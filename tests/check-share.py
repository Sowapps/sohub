# @author Florent HAZARD <f.hazard@sowapps.com>
from pathlib import Path
import runpy
import tempfile

check = runpy.run_path('scripts/dev/check-share.py')['check']
with tempfile.TemporaryDirectory() as work:
    directory = Path(work)/'share'
    directory.mkdir()
    directory.chmod(0o755)
    name = 'example.html'
    target = directory / name
    target.write_bytes(b'checked')
    target.chmod(0o600)
    assert not check(directory, name, b'checked')
    target.chmod(0o644)
    assert check(directory, name, b'checked')
    assert not check(directory, name, b'different')
    assert not check(directory, '../example.html', b'checked')
    (directory/'link.html').symlink_to(target)
    try:
        check(directory, 'link.html', b'checked')
        raise RuntimeError('Accepted a symlink')
    except OSError:
        pass
    directory.chmod(0o700)
    assert not check(directory, name, b'checked')
print('Shared page permissions, bytes and path checks passed.')
