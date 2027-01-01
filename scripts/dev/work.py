#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Prepare, audit or check one approved plan. Never integrate or publish."""
import argparse
import json
import os
from pathlib import Path
import re
import runpy
import stat
import subprocess as sp
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[2]
DEV = ROOT / 'scripts/dev'
METER = runpy.run_path(str(DEV/'effort.py'))
HEADER = b'@author Florent HAZARD <f.hazard@sowapps.com>'
DENIED = {'.git', '.codex', 'local', 'share', 'vendor', 'node_modules', '.gradle'}
SUITE = re.compile(r'[a-z][a-z0-9-]*')


def git(root, *args):
    return sp.check_output(['git', *args], cwd=root, stderr=sp.PIPE, timeout=90)


def pinned(root, revision):
    return (git(root, 'rev-parse', 'HEAD').decode().strip() == revision
            and not git(root, 'status', '--porcelain'))


def prepare(root, record):
    """Use only the active scope. Never copy other supervisor or service data."""
    base, key = record['base'], record['plan'].lower()
    if not METER['KEY'].fullmatch(record['plan']):
        raise ValueError()
    target = root/'local'/('plan-'+key)/'work'
    if (not pinned(root, base) or target.resolve() != target or os.path.lexists(target)):
        raise ValueError('Unsafe destination or changed baseline')
    target.parent.mkdir(exist_ok=True, mode=0o700)
    target.mkdir(mode=0o700)
    git(root, 'clone', '--quiet', '--no-local', '--single-branch', str(root), str(target))
    for name in ('user.name', 'user.email', 'core.hooksPath'):
        value = git(root, 'config', '--get', name).decode().strip()
        if name == 'core.hooksPath' and value != 'scripts/dev/hooks':
            raise ValueError('Wrong hooks')
        git(target, 'config', '--local', name, value)
    git(target, 'config', '--local', 'sohub.supervisorRoot', str(root))
    git(target, 'switch', '-qc', 'dev/'+key)
    if not pinned(target, base) or not pinned(root, base):
        raise ValueError('Baseline changed')
    for path in ('supervisor', 'assignments', 'checks'):
        (target/'local'/path).mkdir(mode=0o700, parents=True)
    source = METER['private'](root/'local/supervisor/active.json')
    if json.loads(source.read_text()) != record:
        raise ValueError('Changed scope')
    with (target/'local/supervisor/active.json').open('x') as out:
        json.dump(record, out)
    runtime = root/'local/runtime'
    if runtime.is_dir() and runtime.resolve() == runtime:
        (target/'local/runtime').symlink_to(runtime)
    return 'Isolated checkout ready at '+str(target.relative_to(root))


def audit(root, base):
    """Check committed, staged and unstaged paths. Leave deletions for review."""
    if not re.fullmatch('[a-f0-9]{40}', base):
        raise ValueError()
    git(root, 'merge-base', '--is-ancestor', base, 'HEAD')
    git(root, 'diff', '--check', base)
    names = set()
    for args in [('diff','--no-renames','--name-only','-z',base), ('diff','--cached','--no-renames','--name-only','-z',base),
                 ('ls-files','--others','--exclude-standard','-z')]:
        names.update(os.fsdecode(path) for path in git(root, *args).split(b'\0') if path)
    deleted = 0
    for name in sorted(names):
        path = root/name
        if (path.resolve()!=path or not path.is_relative_to(root) or DENIED.intersection(Path(name).parts)
                or path.name.startswith('.env') or path.suffix.lower() in {'.apk','.p12','.pfx','.jks','.key','.pem','.enc','.log'}):
            raise ValueError('Unsafe path')
        if not path.exists():
            deleted += 1
            continue
        if not stat.S_ISREG(path.stat().st_mode):
            raise ValueError('Unexpected file type')
        if path.suffix in {'.php','.py','.sh','.java','.kt','.gradle','.sql','.js','.mjs','.tsx','.jsx','.cjs','.ts','.css','.html'}:
            with path.open('rb') as stream:
                if HEADER not in stream.read(600):
                    raise ValueError('Missing source header')
    return f'{len(names)} paths checked, {deleted} removals to review'


def summary(text, code):
    """Parse only the fixed matrix vocabulary. Never relay arbitrary tool output."""
    lines = text.splitlines()
    if not lines:
        return None
    parts = lines[0].split(' · ')
    names = parts[-1].split()
    if len(parts) != 3 or parts[0] != f'{len(names)} suites' or len(names) != len(set(names)):
        return None
    if not names or not all(SUITE.fullmatch(name) for name in names):
        return None
    done = {}
    repeats = set()
    extra = {}
    attempted = 0
    records = lines[1:-1]
    if records and records[-1].startswith('Proofs '):
        proof = re.fullmatch(r'Proofs (\d+) · inputs (stable|changed|unavailable) · inventory (\d+) ms',records.pop())
        if not proof:
            return None
        extra.update(proofs=int(proof[1]), inputs=proof[2], inventory_ms=int(proof[3]))
    for line in records:
        if line.startswith('Reused '):
            if done or 'reused' in extra:
                return None
            match = re.fullmatch(r'Reused ([0-9a-f]{64})((?: [a-z0-9-]+=[0-9a-f]{64})+)', line)
            if not match:
                return None
            pairs = match[2].split()
            reused = dict(item.split('=') for item in pairs)
            if not reused.keys() <= set(names) or len(pairs) != len(reused):
                return None
            extra.update(context=match[1], reused=reused, selected=names)
            continue
        found = re.fullmatch(r'\d\d:\d\d:\d\d End ([a-z0-9-]+) (\d+)s exit (-?\d+)', line)
        if not found:
            return None
        key, seconds, result = found.groups()
        if key in done:
            if key in repeats or not done[key][1] or set(done)!=set(names):
                return None
            repeats.add(key)
        done[key] = (int(seconds),int(result))
        attempted += int(seconds)
    finish = re.fullmatch(r'Finished in (\d+) s · failed (.+) · passed only alone (.+)',lines[-1])
    if not finish or set(names) != set(done):
        return None
    failed = sorted(name for name, row in done.items() if row[1])
    unstable = sorted(repeats.difference(failed))
    for group, actual in ((2,failed),(3,unstable)):
        if sorted(finish[group].split()) != (actual or ['none']):
            return None
    reused = set(extra.get('reused', {}))
    if bool(code) != bool(failed) or reused & (set(failed) | repeats):
        return None
    direct = set(names) - reused - set(failed) - repeats
    if extra.get('proofs',0) > len(direct) or (extra.get('inputs','stable')!='stable' and (reused or extra['proofs'])):
        return None
    retained = sum(done[name][0] for name in reused)
    return dict(seconds=int(finish[1]), failed=failed, retried=unstable,
                attempts=len(names)+len(repeats)-len(reused), suite_seconds=attempted-retained, retained_seconds=retained,
                checks={name: row[0] for name,row in done.items()}, **extra)


def run(root, record, mode):
    revision = git(root,'rev-parse','HEAD').decode().strip()
    if not pinned(root,revision):
        raise ValueError('Commit before acceptance')
    if mode != 'stable':
        matrix = runpy.run_path(str(DEV/'matrix.py'))
        primary = runpy.run_path(str(DEV/'adp.py'))['home']()
        selected, impact_digest = matrix['selection'](root,primary,record,revision)
        if impact_digest:
            memory = runpy.run_path(str(DEV/'memory.py'))
            intake = memory['history'](primary,record)
            if not intake or list(memory['gaps'](root,intake,revision)):
                raise ValueError('Missing decision intake before reviewed execution')
        if not selected:
            if not pinned(root,revision) or METER['record_for'](root) != record:
                raise ValueError('Changed checkout or scope')
            print(revision[:10], 'documentation only. Review the diff and evidence. No suites or receipt.')
            return 0
    if mode == 'stable' or (mode == 'release' and 'endurance' in selected):
        # Fail before any long client checks if a cached plugin would identify
        # this candidate as an earlier release. The archive checks it again.
        sp.run([sys.executable,'-IB',DEV/'check_time.py','run','manifest'],cwd=root,check=True)
    checks = root/'local/checks'
    if checks.resolve()!=checks:
        raise ValueError()
    checks.mkdir(mode=0o700,parents=True,exist_ok=True)
    cmd = [sys.executable,'-IB','scripts/dev/matrix.py',mode]
    if mode=='work':
        cmd.append(record['base'])
    expected = sp.check_output([*cmd[:3], 'plan', *cmd[3:]],cwd=root,stdin=sp.DEVNULL,
                               stderr=sp.PIPE,text=True,timeout=60).strip()
    with tempfile.NamedTemporaryFile(mode='w+',dir=checks,prefix=revision[:10]+'-matrix-',suffix='.txt',
                                     delete=False) as out:
        status = sp.run(cmd,cwd=root,stdin=sp.DEVNULL,stdout=out).returncode
        out.seek(0)
        trace = out.read()
        data = summary(trace, status) if trace.startswith(expected+'\n') else None
        log = Path(out.name)
    if not data or not pinned(root,revision) or METER['record_for'](root)!=record:
        raise SystemExit('Incomplete, stale or empty run. Inspect local/checks/'+log.name)
    if mode!='stable' and impact_digest:
        if expected.split(' · ')[1] != 'reviewed impacts '+impact_digest or set(data['checks'])!=selected:
            raise ValueError('Impact selection changed or incomplete')
        data['impact_digest'] = impact_digest
    data.update(revision=revision, mode=mode, base=record['base'], baseline=record.get('baseline'))
    with log.with_suffix('.json').open('x') as receipt:
        json.dump(data,receipt)
    print(revision[:10], mode, len(data['checks']), 'suites', data['seconds'], 's',
          'attempts',data['attempts'],'suite-seconds',data['suite_seconds'],'retained',data['retained_seconds'],
          'proofs',data.get('proofs',0),'inputs',data.get('inputs','n/a'),'inventory-ms',data.get('inventory_ms',0),
          'failed', ','.join(data['failed']) or 'none', 'retried', ','.join(data['retried']) or 'none',
          'reused', ','.join(data.get('reused', {})) or 'none',
          'evidence',log.name)
    return status


def browser_cases(root, names):
    """Run focused cases without manufacturing release evidence."""
    if not 1 <= len(names) <= 12 or len(set(names)) != len(names) or any(
            not SUITE.fullmatch(name) or name=='launch-live' for name in names):
        raise ValueError('Choose distinct browser cases. For launch-live use the offers fixture.')
    env = {k:v for k,v in os.environ.items() if k not in ('SOHUB_BROWSER_PART','SOHUB_REMOTE_CYCLES')}
    for name in names:
        print('Browser case',name,flush=True)
        result = sp.run(['bash','scripts/dev/checks.sh','browser'],cwd=root,stdin=sp.DEVNULL,
                        env=dict(env,SOHUB_BROWSER_ONLY=name))
        if result.returncode:
            return result.returncode
    return 0


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action',choices=['prepare','audit','work','release','stable','browser'])
    parser.add_argument('cases',nargs='*')
    args = parser.parse_args()
    action = args.action
    if (action=='browser') != bool(args.cases):
        parser.error('Only browser requires case names')
    os.umask(0o077)
    sp.run([sys.executable,'-IB',DEV/'authority.py','edit' if action=='prepare' else 'verify'],
           cwd=ROOT,check=True,stdout=sp.DEVNULL)
    record = METER['record_for'](ROOT)
    if action=='browser':
        return browser_cases(ROOT,args.cases)
    if action=='prepare':
        print(prepare(ROOT, record))
    else:
        print(audit(ROOT, record['base']),flush=True)
        if action!='audit':
            return run(ROOT, record, action)
    return 0


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (OSError, KeyError, TypeError, ValueError, sp.SubprocessError) as error:
        raise SystemExit('Work check refused. '+(str(error) if type(error) is ValueError else 'Check scope, Git and evidence.'))
