#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Inspect one untrusted request or enroll one independently verified workstation."""
import json
from pathlib import Path
import re
import runpy
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]


def command(args, stream):
    if len(args) == 2 and args[0] == '--inspect' and re.fullmatch('[0-9a-f]{32}', args[1]):
        return args, b''
    if ((len(args) != 1 and not (len(args) == 2 and args[0] == '--verified-request'))
            or not re.fullmatch(r'[A-Za-z0-9 ._-]{1,70} Claude', args[-1]) or stream.isatty()):
        sys.exit('Use --inspect RECEIPT or [--verified-request] "Session name Claude" < verified.json')
    raw = stream.read(1025)
    try:
        data = json.loads(raw)
    except ValueError:
        sys.exit('Invalid enrollment document.')
    fields = {'receipt':32, 'sha256':64} if len(args) == 2 else {'lease':64, 'host':64, 'session':64}
    if (len(raw) > 1024 or not isinstance(data, dict) or data.keys() != fields.keys()
            or not all(isinstance(v, str) and re.fullmatch('[0-9a-f]{%d}' % fields[k], v) for k,v in data.items())
            or len(set(data.values())) != len(fields)):
        sys.exit('Invalid enrollment document.')
    return args, json.dumps(data).encode()


def main():
    args, payload = command(sys.argv[1:], sys.stdin.buffer)
    subprocess.run([sys.executable,'-IB','scripts/dev/authority.py','mobile'],cwd=ROOT,check=True)
    cmd, env, _ = runpy.run_path(str(ROOT/'scripts/dev/links.py'))['runtime'](0)
    result = subprocess.run([*cmd,'php','scripts/workstation.php',*args],cwd=ROOT,env=env,
                            input=payload,timeout=30)
    sys.exit(result.returncode)


if __name__ == '__main__':
    main()
