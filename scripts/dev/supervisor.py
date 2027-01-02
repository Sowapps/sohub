#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Project tracking only. No command starts or joins a client."""
import os
from pathlib import Path
import runpy
import subprocess as sp
import sys


def main(args):
    os.umask(0o077)
    policy = runpy.run_path(str(Path(__file__).with_name('adp.py')))
    directory = policy['home']()
    if directory != policy['ROOT']/'local/supervisor':
        raise ValueError('Select the primary checkout')
    match args:
        case ['status']:
            print('Holder:', policy['holder'](directory), '| Binding configured. Liveness and phone access checked separately.')
        case ['open', plan]:
            policy['activate'](directory, plan)
        case ['resume', plan, checkout]:
            service = runpy.run_path(str(Path(__file__).with_name('resumption.py')))
            service['resume'](policy, directory, plan, Path(checkout))
        case ['snapshot', plan]:
            policy['snapshot'](directory, plan)
        case ['transfer', old, new, plan]:
            policy['transfer'](directory, old, new, plan)
        case _:
            raise SystemExit('Expected status, open PLAN, resume PLAN CHECKOUT, snapshot PLAN or transfer FROM TO PLAN.')


if __name__ == '__main__':
    try:
        main(sys.argv[1:])
    except (OSError, ValueError, KeyError, TypeError, IndexError, AttributeError, sp.SubprocessError):
        sys.exit('Cannot verify supervisor, binding or transfer. See scripts/dev/README.md.')
