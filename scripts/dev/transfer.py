#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Dry run of a Codex <-> Claude handover. It never transfers anything.

  transfer.py --simulate [--scenario NAME]
      Practice in a disposable sandbox with fixtures.
  transfer.py --check --project SoHub --owner THREAD --from CLIENT --to CLIENT
              --revision COMMIT --plan PLAN --session-name "... Client"
              [--quota-from PERCENT] [--quota-to PERCENT]
      Read-only preflight of this primary checkout.

A passing result authorizes nothing. See docs/design/handover.md for the limits.
"""
import argparse
import contextlib
import io
import hashlib
import json
import os
from pathlib import Path
import re
import runpy
import stat
import subprocess as sp
import sys
import tempfile
import uuid

DEV = Path(__file__).resolve().parent
ROOT = DEV.parents[1]
ADP = runpy.run_path(str(DEV/'adp.py'))

PROJECT = 'SoHub'
SUFFIX = {'codex': 'Codex', 'claude': 'Claude'}
JOURNAL = 'local/docs/suivi.md'
JOURNAL_HEAD = 4000
QUOTA_WARNING = 90
FAILURES = (OSError, ValueError, KeyError, TypeError, AttributeError, IndexError, sp.SubprocessError)
NOTICE = 'DRY RUN. No holder, access or link was changed. This result authorizes no transfer.'
SCENARIOS = ('ok', 'unapproved', 'conflict', 'stale-revision', 'journal-gap', 'quota-low', 'quota-depleted',
             'duplicate', 'concurrent', 'no-answer', 'wrong-answer')


def environment():
    # An inherited GIT_DIR or index would silently redirect the inspection.
    return {key: value for key, value in os.environ.items() if not key.startswith('GIT_')}


def git(root, *args, env=None):
    # No optional lock: a status must not even refresh the index.
    return sp.run(['git', '--no-optional-locks', '-c', 'core.fsmonitor=false', *args], cwd=root,
                  env=environment() if env is None else env, capture_output=True, text=True,
                  check=True, timeout=30).stdout


def filled(value):
    return isinstance(value, str) and bool(value.strip())


def records(root, directory):
    """Digest of the private state, to notice a change made while it was being checked."""
    found = {}
    for path in [*sorted(directory.iterdir()), root/JOURNAL]:
        if os.path.lexists(path) and stat.S_ISREG(path.lstat().st_mode):
            found[str(path)] = hashlib.sha256(path.read_bytes()).hexdigest()
    return found


def locked(directory):
    """Look for a running role change without taking its lock, which would make it fail."""
    path = directory/'handover.lock'
    if not os.path.lexists(path):
        return False
    inode = str(path.lstat().st_ino)
    for line in Path('/proc/locks').read_text().splitlines():
        if any(field.count(':') == 2 and field.rpartition(':')[2] == inode for field in line.split()):
            return True
    return False


def quota(request):
    problems, warnings = [], []
    for side in ('from', 'to'):
        used = request.get('quota_'+side)
        label = 'Source' if side == 'from' else 'Destination'
        if used is None:
            warnings.append(label+' quota not observed.')
        elif not 0 <= used <= 100:
            problems.append(label+' quota observation is invalid.')
        elif used >= QUOTA_WARNING:
            warnings.append('%s quota nearly or fully used: %d%%.' % (label, used))
            if side == 'to' and used >= 100:
                problems.append('Destination cannot answer: quota depleted.')
    return problems, warnings


def preflight(root, directory, request):
    """Read only. Return (problems, warnings). Any doubt is a problem."""
    problems, warnings = quota(request)

    def verify(label, test):
        try:
            if not test():
                problems.append(label)
        except FAILURES:
            problems.append(label)

    old, new, plan, revision = (request[key] for key in ('from', 'to', 'plan', 'revision'))
    # These values select paths and clients below. Refuse them before any use.
    if (old not in SUFFIX or new not in SUFFIX or old == new or not re.fullmatch('[A-Z]+', plan)
            or not re.fullmatch('[a-f0-9]{40}', revision)):
        return [*problems, 'Invalid clients, plan or full revision.'], warnings
    try:
        if (directory != root/'local/supervisor' or directory.resolve() != directory
                or directory.stat().st_uid != os.getuid() or directory.stat().st_mode & 0o077):
            raise ValueError()
        before = records(root, directory)
    except FAILURES:
        return [*problems, 'Private supervision directory is missing, indirect or exposed.'], warnings

    tracked = 'notes/handover/'+plan+'.md'
    journal = root/JOURNAL

    def closed():
        return json.loads(ADP['private'](directory/(plan+'.closed.json')))

    def owner():
        return (ADP['holder'](directory) == old
                and request['owner'] == ADP['binding'](directory, old))

    def committed(name):
        return git(root, 'show', revision+':'+name)

    def approval():
        record = closed()
        return (record['plan'] == plan and record['approval'] == 'GO' and filled(record['evidence'])
                and record['holder'] == old and record['transferTo'] == new
                and isinstance(record['scope'], list) and 'handover' in record['scope'])

    def review():
        record = closed()
        return (record['verified'] == revision and record['review']['revision'] == revision
                and all(filled(record['review'][key]) for key in
                        ('alternative', 'observation', 'independent', 'counterexample')))

    def destination():
        record = closed()
        return filled(record['readiness']) and record['targetThread'] == ADP['binding'](directory, new)

    def continuity():
        ADP['private'](journal)
        if journal.resolve() != journal:
            return False
        head = journal.read_text()[:JOURNAL_HEAD]
        return revision[:10] in head and re.search(r'\b'+plan+r'\b', head) is not None

    verify('Project is not exactly '+PROJECT+'.', lambda: request['project'] == PROJECT
           and committed('AGENTS.md').startswith('# '+PROJECT+' '))
    verify('Owner is not the exact thread of the current holder.', owner)
    verify('Session name lacks the destination client suffix.',
           lambda: request['session_name'].endswith(' '+SUFFIX[new]))
    verify('Revision is not the checked out HEAD.', lambda: git(root, 'rev-parse', 'HEAD').strip() == revision)
    verify('Branch is not main.', lambda: git(root, 'symbolic-ref', '--short', 'HEAD').strip() == 'main')
    verify('Revision differs from the last known origin/main.',
           lambda: git(root, 'rev-parse', 'refs/remotes/origin/main').strip() == revision)
    verify('Conflicting local changes.',
           lambda: not git(root, 'status', '--porcelain', '--untracked-files=all'))
    verify('Tracked handover is missing or differs from the revision.',
           lambda: (root/tracked).resolve() == root/tracked
           and (root/tracked).read_bytes() == committed(tracked).encode())
    verify('Private journal does not continue to this revision and plan.', continuity)
    verify('Approval record is absent or unverified.', approval)
    verify('Independent review does not cover this revision.', review)
    verify('Destination readiness or thread is unverified.', destination)
    verify('Protected inventory is absent or not empty.',
           lambda: json.loads(ADP['private'](directory/(plan+'.files')/'manifest.json')) == {})
    verify('A plan is still active or awaiting opening.', lambda: not os.path.lexists(directory/'active.json')
           and not list(directory.glob('*.pending.json')))
    verify('This plan was already transferred.', lambda: not os.path.lexists(directory/(plan+'.transferred')))
    verify('Another role change holds the handover lock.', lambda: not locked(directory))
    verify('Private state changed during the check.', lambda: records(root, directory) == before)
    return problems, warnings


def write(path, value):
    path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
    with os.fdopen(os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW, 0o600), 'w') as out:
        out.write(value if isinstance(value, str) else json.dumps(value))


def sandbox(base, old='codex', new='claude', extra=None):
    """Build a consistent fixture project under an empty disposable folder."""
    root = Path(base).resolve()/'project'
    root.mkdir()
    env = {**environment(), 'HOME': str(root.parent), 'XDG_CONFIG_HOME': str(root.parent),
           'GIT_CONFIG_NOSYSTEM': '1', 'GIT_CONFIG_GLOBAL': os.devnull}

    def run(*args):
        return git(root, *args, env=env)

    files = {'AGENTS.md': '# SoHub project supervision\n', '.gitignore': '/local/\n',
             'notes/handover/AF.md': 'Fixture checkpoint\n', **(extra or {})}
    for name, text in files.items():
        (root/name).parent.mkdir(parents=True, exist_ok=True)
        (root/name).write_text(text)
    run('init', '-q', '--template=')
    run('symbolic-ref', 'HEAD', 'refs/heads/main')
    run('add', '-A')
    run('-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid', '-c', 'commit.gpgsign=false',
        '-c', 'core.hooksPath='+os.devnull, 'commit', '-qm', 'Fixture')
    revision = run('rev-parse', 'HEAD').strip()
    run('remote', 'add', 'origin', str(root))
    run('update-ref', 'refs/remotes/origin/main', revision)
    run('config', 'sohub.supervisorRoot', str(root))

    directory = root/'local/supervisor'
    directory.mkdir(mode=0o700, parents=True)
    threads = {client: str(uuid.uuid4()) for client in SUFFIX}
    write(directory/'holder', old+' '+threads[old])
    write(directory/'thread', threads['codex'])
    write(directory/'claude-thread', threads['claude'])
    write(directory/'AF.closed.json', dict(
        plan='AF', approval='GO', evidence='fixture only', holder=old, transferTo=new, scope=['handover'],
        verified=revision, targetThread=threads[new], readiness='fixture client ready',
        review=dict(revision=revision, alternative='a', observation='b', independent='c', counterexample='d')))
    write(directory/'AF.files/manifest.json', {})
    write(root/JOURNAL, '# Fixture journal\n\nHandover AF at %s.\n' % revision[:10])
    request = {'project': PROJECT, 'owner': threads[old], 'from': old, 'to': new, 'revision': revision,
               'plan': 'AF', 'session_name': 'ADP SoHub '+SUFFIX[new], 'quota_from': 40, 'quota_to': 10}
    return root, directory, request


def deliver(box, message):
    """One message in flight at a time, and each identifier only once. Fixture mailbox only."""
    box.mkdir(mode=0o700, exist_ok=True)
    seen = box/(str(uuid.UUID(message['id']))+'.json')
    if os.path.lexists(seen):
        raise ValueError('Duplicate message.')
    try:
        (box/'in-flight').mkdir()
    except FileExistsError:
        raise ValueError('Concurrent message.') from None
    with seen.open('x') as out:
        json.dump(message, out)


def answer(scenario, message, thread):
    """A simulated destination. No client is started and nothing leaves the sandbox."""
    if scenario == 'no-answer':
        return []
    reply = dict(replyTo=message['id'], thread=thread, revision=message['revision'],
                 name='ADP SoHub '+SUFFIX[message['to']])
    if scenario == 'wrong-answer':
        reply['revision'] = '0'*40
    return [reply]


def simulate(scenario):
    """Practice one handover. Return (outcome, problems, warnings), the fixture holder always restored."""
    if scenario not in SCENARIOS:
        raise ValueError('Unknown scenario')
    with tempfile.TemporaryDirectory(prefix='sohub-handover-') as base:
        root, directory, request = sandbox(base)
        if scenario == 'unapproved':
            record = json.loads((directory/'AF.closed.json').read_text())
            write(directory/'AF.closed.json', {**record, 'approval': 'NO'})
        elif scenario == 'conflict':
            (root/'notes/handover/AF.md').write_text('Rival edit\n')
        elif scenario == 'stale-revision':
            request['revision'] = 'a'*40
        elif scenario == 'journal-gap':
            write(root/JOURNAL, '# Fixture journal\n\nNo entry for this handover.\n')
        elif scenario == 'quota-low':
            request['quota_from'] = 100
        elif scenario == 'quota-depleted':
            request['quota_to'] = 100
        problems, warnings = preflight(root, directory, request)
        if problems:
            return 'blocked', problems, warnings

        holder = directory/'holder'
        original = holder.read_bytes()
        target = ADP['binding'](directory, request['to'])
        message = dict(id=str(uuid.uuid4()), to=request['to'], revision=request['revision'], plan=request['plan'])
        try:
            deliver(root/'local/mailbox', message)
            if scenario == 'duplicate':
                deliver(root/'local/mailbox', message)
            if scenario == 'concurrent':
                deliver(root/'local/mailbox', {**message, 'id': str(uuid.uuid4())})
        except ValueError as error:
            return 'blocked', [str(error)], warnings

        # Provisional switch of the FIXTURE holder, undone whatever happens next.
        try:
            # Exercise the actual transfer and one-use receipt with a local-only fixture remote.
            # Only the native process identity is simulated. Never change the live module's globals.
            transfer = runpy.run_path(str(DEV/'adp.py'))['transfer']
            def fixture_caller(folder, client):
                if (folder != directory or folder.resolve() != root/'local/supervisor'
                        or root.parent != Path(base).resolve() or client != request['from']
                        or git(root, 'remote', 'get-url', 'origin').strip() != str(root)):
                    raise ValueError('Unexpected fixture scope.')
            transfer.__globals__.update(ROOT=root, caller=fixture_caller)
            with contextlib.redirect_stdout(io.StringIO()):
                transfer(directory, request['from'], request['to'], request['plan'])
            if ADP['holder'](directory) != request['to'] or not (directory/'AF.transferred').is_file():
                raise ValueError('No verified fixture handover.')
            expected = [dict(replyTo=message['id'], thread=target, revision=request['revision'],
                             name=request['session_name'])]
            accepted = answer(scenario, message, target) == expected
        finally:
            write(holder, original.decode())
        if holder.read_bytes() != original:
            return 'failed', ['Fixture rollback could not be verified.'], warnings
        if not accepted:
            return 'rolled-back', ['Destination answer is missing or does not match.'], warnings
        return 'rehearsed', [], warnings


def arguments(argv):
    parser = argparse.ArgumentParser(description=__doc__, allow_abbrev=False,
                                     formatter_class=argparse.RawDescriptionHelpFormatter)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument('--check', action='store_true')
    mode.add_argument('--simulate', action='store_true')
    parser.add_argument('--scenario', choices=SCENARIOS)
    required = ('project', 'owner', 'from', 'to', 'revision', 'plan', 'session-name')
    for name in required:
        parser.add_argument('--'+name)
    for name in ('quota-from', 'quota-to'):
        parser.add_argument('--'+name, type=int)
    args = vars(parser.parse_args(argv))
    given = [name for name in (*required, 'quota-from', 'quota-to') if args[name.replace('-', '_')] is not None]
    if args['simulate'] and given:
        parser.error('--simulate uses fixtures only and takes no real values')
    if args['check']:
        missing = [name for name in required if name not in given]
        if missing or args['scenario']:
            parser.error('--check requires --'+', --'.join(required)+' and no scenario')
    return args


def main(argv):
    os.umask(0o077)
    args = arguments(argv)
    if args['simulate']:
        outcome, problems, warnings = simulate(args['scenario'] or 'ok')
    else:
        try:
            primary = git(ROOT, 'config', '--local', '--get', 'sohub.supervisorRoot').strip()
            if primary != str(ROOT):
                raise ValueError()
            problems, warnings = preflight(ROOT, ROOT/'local/supervisor', args)
        except FAILURES:
            problems, warnings = ['Run from the commissioned primary checkout.'], []
        outcome = 'blocked' if problems else 'consistent'
        print('Quota inputs are unverified observations. Check fresh client readings before a real handover.')
    for text in warnings:
        print('WARNING:', text)
    for text in problems:
        print('BLOCKED:', text)
    print('Result:', outcome)
    print(NOTICE)
    return 0 if outcome in ('consistent', 'rehearsed') else 1


if __name__ == '__main__':
    try:
        sys.exit(main(sys.argv[1:]))
    except FAILURES:
        sys.exit('Cannot complete the dry run. '+NOTICE)
