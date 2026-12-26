#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Read-only check of a reviewed workshop page. Never change modes on unreviewed content."""
import os
from pathlib import Path
import re
import stat
import sys


def check(directory, name, reviewed):
    if not re.fullmatch(r'[a-z0-9][a-z0-9-]*\.html', name):
        return False
    info = directory.lstat()
    if not stat.S_ISDIR(info.st_mode) or not info.st_mode & stat.S_IXOTH:
        return False
    with os.fdopen(os.open(directory / name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb') as page:
        info = os.fstat(page.fileno())
        return (stat.S_ISREG(info.st_mode) and info.st_uid == os.getuid() and info.st_nlink == 1
                and stat.S_IMODE(info.st_mode) == 0o644 and reviewed and page.read() == reviewed)


if __name__ == '__main__':
    if len(sys.argv) != 3:
        sys.exit('Usage: python3 -IB scripts/dev/check-share.py NAME.html REVIEWED_FILE')
    try:
        if check(Path('share'), sys.argv[1], Path(sys.argv[2]).read_bytes()):
            print('Content and local workshop permissions verified. Check signed-in access separately.')
            sys.exit(0)
    except OSError:
        pass
    sys.exit('Cannot verify shared page. Check the reviewed bytes, path, owner and mode 0644.')
