#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Compare synthetic frames under a second independent terminal load. No user data or network."""
from concurrent.futures import ThreadPoolExecutor
from math import ceil
from pathlib import Path
import hashlib
import resource
import subprocess
import time


def cpu():
    usage = resource.getrusage(resource.RUSAGE_CHILDREN)
    return usage.ru_utime + usage.ru_stime


def io_bytes():
    fields = dict(line.split(': ') for line in Path('/proc/self/io').read_text().splitlines())
    return tuple(int(fields[key]) for key in ('read_bytes', 'write_bytes'))


def render(grid):
    start = time.monotonic()
    result = subprocess.run(['python3', '-IB', 'scripts/snapshot.py'], input=grid,
                            capture_output=True, timeout=15, check=True)
    assert result.stdout.startswith(b'\x89PNG')
    return time.monotonic() - start, hashlib.sha256(result.stdout).hexdigest()[:16], len(result.stdout)


for columns, lines in [(100, 30), (180, 55), (240, 80), (400, 150)]:
    sample = 'Session 1234567890 finished. Example PR, check files, test runtime and network. '
    row = '\x1b[34m' + (sample * 8)[:columns] + '\x1b[0m\n'
    grid = (str(columns) + '\n' + row * lines).encode()
    before = io_bytes()
    start = cpu()
    with ThreadPoolExecutor(max_workers=2) as workers:
        rows = list(workers.map(render, [grid] * 10))
    average = (cpu() - start) * 1000 / len(rows)
    times = sorted(elapsed * 1000 for elapsed, _, _ in rows)
    assert len(set(digest for _, digest, _ in rows)) == 1
    read, written = (a - b for a, b in zip(io_bytes(), before))
    print(f'{columns}x{lines} n=10 workers=2 ms p50={times[4]:.1f} p95={times[ceil(.95*len(rows))-1]:.1f} '
          f'cpu/frame={average:.1f} io_bytes={read}/{written} png={rows[0][1]} '
          f'bytes={rows[0][2]} over_limit={rows[0][2]>1048576}', flush=True)
