#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Enroll one authorized Claude workstation by the three public fingerprints received from its administrator."""
import json
from pathlib import Path
import re
import runpy
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]


def main():
    if len(sys.argv) != 2 or not re.fullmatch(r'[A-Za-z0-9 ._-]{1,70} Claude', sys.argv[1]) or sys.stdin.isatty():
        sys.exit('Usage: enroll-workstation.py "Session name Claude" < reviewed-enrollment.json')
    subprocess.run([sys.executable,'-IB','scripts/dev/authority.py','mobile'],cwd=ROOT,check=True)
    data = json.loads(sys.stdin.buffer.read(1024))
    if (set(data) != {'lease','host','session'} or not all(isinstance(v,str) and re.fullmatch('[0-9a-f]{64}',v)
            for v in data.values()) or len(set(data.values()))!=3):
        sys.exit('Expected three distinct public fingerprints.')
    cmd, env, _ = runpy.run_path(str(ROOT/'scripts/dev/links.py'))['runtime'](0)
    result = subprocess.run([*cmd,'php','scripts/workstation.php',sys.argv[1]],cwd=ROOT,env=env,
                            input=json.dumps(data).encode(),timeout=30)
    sys.exit(result.returncode)


if __name__ == '__main__':
    main()
