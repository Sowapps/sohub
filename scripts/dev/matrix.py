#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Run the acceptance suites of the committed revision, as many at once as this host bears.

  matrix.py work [SINCE]   only what the changes since SINCE touch. For the work in progress, never enough to deliver
  matrix.py release        select checks for the approved changes, including none for documentation alone
  matrix.py stable         integrated checks with long endurance, before a stable version
  matrix.py plan MODE      print the choice and its reasons without running anything

The model behind the real clients is simulated on this host. No provider quota is used.
Outside a resumed delivery a failed suite runs once more alone. The summary names unstable cases.
"""
from concurrent.futures import FIRST_COMPLETED, ThreadPoolExecutor, wait
from contextlib import contextmanager, nullcontext
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import runpy
import shutil
import subprocess as sp
import sys
import tempfile
import time

ROOT = Path(__file__).resolve().parents[2]
CHECKS = ROOT/'local/checks'
PROOF = CHECKS/'clients.json'
SHARES = runpy.run_path(str(ROOT/'scripts/dev/review.py'))['SHARES']
EVIDENCE = runpy.run_path(str(ROOT/'scripts/dev/evidence.py'))
CACHE_FILES = runpy.run_path(str(ROOT/'scripts/dev/renewal.py'))['cache_files']
OTHERS = ('restore', 'console')
CLIENTS = ('codex', 'claude', 'terminal', 'outage')
INTEGRATED = {*SHARES, 'endurance'}
STABLE = INTEGRATED.union(OTHERS)
FULL = STABLE.union(CLIENTS)
DOCUMENT = re.compile(r'(?:docs/|notes/)(?:[A-Za-z0-9][A-Za-z0-9_.-]*/)*[A-Za-z0-9][A-Za-z0-9_.-]*\.md')
TOOL = re.compile(r'(?:scripts/dev|tests)/(?:authority|evidence|matrix|preflight|review|specs)\.py'
                  r'|scripts/dev/(?:work\.py|checks\.sh|check_time\.py)|tests/test_(?:work|budget)\.py')
PHONE = 'tests/access/phone.cjs'
WEB = {'archive-web1', 'archive-web2', 'archive-web3', 'archive-phone'}
IMPACT = runpy.run_path(str(ROOT/'scripts/dev/impact.py'))
FOCUSED = {'tooling', 'browser-phone'} | WEB | IMPACT['CATEGORIES'].keys()


def category(group):
    return IMPACT['CATEGORIES'].get(group)

PRESENTATION = re.compile(r'web/[a-z][a-z0-9-]*\.css')
# Initial estimates in seconds for ordering and admission. Charge actual elapsed time.
COST = {'feature-api': 42, 'work-client': 85, 'account-page': 45, 'spoken-input': 90,
        'message-receipts': 80, 'message-phone': 90, 'supervisor-unit': 3, 'supervisor-integration': 6, 'foxie-api': 12, 'foxie-services': 3,
        'session-phone': 55, 'session-api': 8, 'session-mcp': 5, 'session-ports': 2,
        'terminal-draft': 9, 'version-check': 1, 'tooling': 5, 'browser-phone': 45,
        'codex': 145, 'claude': 110, 'terminal': 78, 'outage': 68, 'endurance': 50, 'console': 26, 'restore': 4, 'archive-core': 22,
        'archive-access1': 70, 'archive-access2': 70, 'archive-phone': 41, 'archive-web1': 75, 'archive-web2': 75, 'archive-web3': 75}
# What the real clients exercise. Anything here makes them run again.
# Operator decision, 25 December 2026: real clients run when they are the subject, never as a routine.
RELAY = re.compile(r'src/Link/|src/Infrastructure/(HostLink|SessionAccess|LocalEnrollment|AgentDialogues)\.php|scripts/(link|offer|snapshot|publish|reopen)\.'
                   r'|tests/(bridge|reconnect|test_reconnect|capture|peer|terminal|channel|test_channel)|scripts/remote/|scripts/dev/(driver|renewal|queued|agent|sohub-mcp|channel|channel-peer)\.py')
TOUCHES = ((re.compile(r'tests/(access|account|run|Fixture)[^/]*\.php|tests/(account|http)/|composer\.|public/'), SHARES),
           (re.compile(r'web/|tests/access/.*\.cjs|src/Http/'), ('archive-web1', 'archive-web2', 'archive-web3', 'archive-phone')),
           (re.compile(r'src/(Infrastructure|Application|Http|Protocol|Identity)/|database/|tests/access/.*\.php'), ('archive-access1', 'archive-access2', 'archive-core')),
           (re.compile(r'src/Link/|scripts/|tests/[^/]+\.(php|py)$|docs/'), ('archive-core',)),
           (re.compile(r'scripts/dev/(adp|console|claude)|tests/console'), ('console',)),
           (re.compile(r'scripts/dev/(backup|forge|release)|database/'), ('restore',)))


def git(*args):
    return sp.check_output(['git', *args], cwd=ROOT, text=True).strip()


def versions():
    found = {}
    for name in ('claude', 'codex'):
        try:
            found[name] = sp.run([name, '--version'], capture_output=True, text=True, timeout=20, check=True).stdout.strip()
        except (OSError, sp.SubprocessError):
            found[name] = None
    return found


def diff(root, base, revision):
    """Keep both ends of moves, raw path bytes, old modes and new modes."""
    for commit in (base, revision):
        if not re.fullmatch('[a-f0-9]{40}', commit):
            raise ValueError('Expected a full revision')
    sp.run(['git', 'merge-base', '--is-ancestor', base, revision], cwd=root, check=True)
    args = ['--no-renames', '--ignore-submodules=none', '-z', base, revision, '--']
    raw = sp.check_output(['git', 'diff', '--raw', *args], cwd=root)
    fields = raw.split(b'\0')
    if fields.pop() or len(fields) % 2:
        raise ValueError('Incomplete change list')
    result = {}
    for meta, path in zip(fields[::2], fields[1::2]):
        old, new, _, _, status = meta.split()
        regular = old in (b':000000', b':100644') and new in (b'000000', b'100644')
        # The tracked launcher is executable. A mode change is still an unknown impact.
        if path == b'scripts/dev/checks.sh' and old == b':100755' and new == b'100755':
            regular = True
        result[os.fsdecode(path)] = regular and status in (b'A', b'M', b'D')
    if any(documentation(name) for name in result):
        stats = sp.check_output(['git', 'diff', '--numstat', *args], cwd=root)
        for row in stats.split(b'\0'):
            if row.startswith(b'-\t-\t') and documentation(os.fsdecode(row[4:])):
                result[os.fsdecode(row[4:])] = False
    return result


def documentation(name):
    # Agent instructions and the planning input are read by running tools.
    if name in ('docs/agent.md', 'docs/governance/v1.md') or Path(name).name in ('AGENTS.md', 'CLAUDE.md', 'SKILL.md'):
        return False
    return name in ('README.md', 'scripts/dev/README.md', 'scripts/dev/codex.md') or DOCUMENT.fullmatch(name)


def required(changes):
    """Minimum delivery suites. Unclassified changes cannot narrow acceptance."""
    if not changes or not all(changes.values()):
        return FULL
    files = [name for name in changes if not documentation(name)]
    if not files:
        return set()
    if all(TOOL.fullmatch(name) or PRESENTATION.fullmatch(name) or name == PHONE for name in files):
        suites = {'tooling'} if any(TOOL.fullmatch(name) for name in files) else set()
        if any(PRESENTATION.fullmatch(name) for name in files):
            suites.update(WEB)
        elif PHONE in files:
            suites.add('browser-phone')
        return suites
    if any(not name.startswith(('src/', 'tests/', 'web/', 'scripts/', 'public/', 'database/'))
           or any(part.startswith('.') for part in name.split('/')) for name in files):
        return FULL
    suites = INTEGRATED.copy()
    for pattern, group in TOUCHES:
        if any(pattern.match(name) for name in files):
            suites.update(group)
    if any(RELAY.match(name) for name in files):
        suites.update(CLIENTS)
    return suites


def reviewed(root, directory, record, head, changes):
    """Use one impact record at selection, launch and delivery. Never expand a stale one."""
    if not record or record.get('approval') != 'GO' or 'edit' not in record.get('scope', []):
        return None
    if not directory or not re.fullmatch('[a-f0-9]{40}',head):
        raise ValueError('Missing review context')
    memory = runpy.run_path(str(ROOT/'scripts/dev/memory.py'))
    intake = memory['history'](directory,record)
    if not intake or list(memory['gaps'](root,intake,head)):
        raise ValueError('Reconcile decision log before execution')
    path = EVIDENCE['location'](directory,record['plan'],head+'.impact.json')
    if not os.path.lexists(path):
        minimum = required(changes)
        if 'endurance' in minimum:
            raise ValueError('Review contract impacts before broad checks')
        return None
    raw = EVIDENCE['read'](path)
    manifest = json.loads(raw,object_pairs_hook=EVIDENCE['unique'])
    if not isinstance(manifest,dict) or set(manifest) not in (
            {'groups','revision','base','baseline'}, {'paths','revision','base','baseline','patch'}):
        raise ValueError('Ambiguous review')
    if 'groups' in manifest:
        # A domain without a focused runner needs explicit reasons for the
        # exact conservative minimum. Stable publication remains separate.
        groups = manifest['groups']
        if (not isinstance(groups,dict) or not groups or set(groups)!=required(changes)
                or not all(isinstance(reason,str) and reason.strip() for reason in groups.values())
                or manifest['revision']!=head or manifest['baseline']!=record['baseline']
                or manifest['base']!=record['base']):
            raise ValueError('Invalid general impact review')
    else:
        groups = IMPACT['select'](root,record,head,changes,documentation,manifest)
    return set(groups), hashlib.sha256(raw).hexdigest()


def selection(root, directory, record, head):
    changes = diff(root,record['base'],head)
    reviewed_groups = reviewed(root,directory,record,head,changes)
    if reviewed_groups:
        return reviewed_groups
    return required(changes), None


def authorize_group(root, directory, record, name):
    """Check direct runner calls too, before allocating a database or launching clients."""
    if record.get('approval') != 'GO' or 'edit' not in record.get('scope',[]):
        return
    head = git('rev-parse','HEAD')
    if git('status','--porcelain'):
        raise ValueError('Commit before supervised checks')
    if record.get('review',{}).get('stable_checks') is True:
        allowed = STABLE | set(CLIENTS)
    else:
        allowed, _ = selection(root,directory,record,head)
    if name not in allowed and not (name=='manifest' and 'endurance' in allowed):
        raise ValueError('Unjustified group for this revision')


def changed(since):
    return diff(ROOT, since, git('rev-parse', 'HEAD'))


def runtime(env):
    """Observe the runner's exported environment privately, before its per-test workspaces."""
    command = 'if [[ -f local/runtime/env.sh ]]; then source local/runtime/env.sh; export SOHUB_TEST_PREFIX="$ROOT"; fi; env -0'
    raw = sp.check_output(['bash', '-euc', command], cwd=ROOT, env=env, stderr=sp.PIPE, timeout=20)
    return dict(item.split('=', 1) for item in raw.decode().split('\0') if item)


def dependencies(env):
    """Resolve the actual tools, installed libraries, offline packages and browser cache."""
    paths = [ROOT/'composer.lock', ROOT/'composer.json', ROOT/'vendor', Path('/var/lib/dpkg/status')]
    for tool in ('bash', 'python3', 'git', 'tmux', 'php', 'composer', 'node', 'playwright', 'nginx',
                 'openssl', 'tar', 'initdb', 'pg_ctl', 'createdb', 'dropdb', 'psql', 'pg_dump', 'pg_restore',
                 'codex', 'claude'):
        binary = shutil.which(tool, path=env['PATH'])
        if not binary:
            raise ValueError()
        binary = Path(binary).resolve(strict=True)
        paths.append(binary)
        if tool == 'playwright':
            paths.append(binary.parent)
            if not (binary.parent/'node_modules/playwright-core').is_dir():
                paths.append(binary.parent.parent/'playwright-core')
    paths.append(CACHE_FILES(ROOT,env))
    paths.append(Path(env.get('PLAYWRIGHT_BROWSERS_PATH', Path(env['HOME'])/'.cache/ms-playwright')))
    for optional in (ROOT/'local/runtime/env.sh', ROOT/'local/runtime/root', ROOT/'node_modules', Path('/etc/php')):
        if os.path.lexists(optional):
            paths.append(optional)
    return paths


def inventory(paths):
    """Include input bytes and file identities even if the caller restores modification times."""
    digest, seen = hashlib.sha256(), set()
    roots = {path.resolve(strict=True) for path in paths}
    if roots & {Path('/'), Path.home()}:
        raise ValueError()

    def visit(path):
        # A partial development installation may contain dangling links to
        # documentation. Record that absence and detect a newly installed target.
        try:
            resolved = path.resolve(strict=True)
        except FileNotFoundError:
            if not path.is_symlink() or path in paths:
                raise
            info = path.lstat()
            digest.update(json.dumps(['dangling', str(path), os.readlink(path), info.st_ctime_ns]).encode())
            return
        info = resolved.stat()
        digest.update(json.dumps([str(path), str(resolved), info.st_dev, info.st_ino, info.st_size,
                                  info.st_mode, info.st_mtime_ns, info.st_ctime_ns]).encode())
        if resolved in seen:
            return
        seen.add(resolved)
        if resolved.is_dir():
            if not any(resolved.is_relative_to(root) for root in roots):
                raise ValueError()
            for entry in sorted(resolved.iterdir()):
                visit(entry)
        elif resolved.is_file():
            with resolved.open('rb') as stream:
                for block in iter(lambda: stream.read(1024*1024), b''):
                    digest.update(block)
        else:
            raise ValueError()
        if info.st_ctime_ns != resolved.stat().st_ctime_ns:
            raise ValueError()

    for path in paths:
        if not path.is_absolute():
            raise ValueError()
        visit(path)
    return digest.hexdigest()


def source_key(head):
    """Only the isolated browser case may differ. The evidence gate checks the consuming suite."""
    if not (ROOT/'.git').exists():
        return head
    tree = sp.check_output(['git', 'ls-tree', '-rz', head], cwd=ROOT)
    return hashlib.sha256(b'\0'.join(row for row in tree.split(b'\0')
                                     if row.partition(b'\t')[2] != PHONE.encode())).hexdigest()


def release_context(head, env, current):
    """A missing observation disables reuse. Never write environment values into evidence."""
    try:
        if current and not all(current.get(key) for key in ('codex', 'claude')):
            return None
        scope = EVIDENCE['read'](ROOT/'local/supervisor/active.json')
        effective = runtime(env)
        inputs = [str(ROOT), source_key(head), hashlib.sha256(scope).hexdigest(), os.uname(), sys.version,
                  current, env, effective, inventory(dependencies(effective))]
        return hashlib.sha256(json.dumps(inputs, sort_keys=True).encode()).hexdigest()
    except (OSError, ValueError, KeyError, RuntimeError, sp.SubprocessError):
        return None


def clients_due(proof, current):
    """Why the real clients must run again, or None when their last success still covers this revision."""
    if not proof or not all(current.values()):
        return 'no recorded success'
    if proof.get('versions') != current:
        return 'client version changed'
    if sp.run(['git', 'merge-base', '--is-ancestor', proof['revision'], 'HEAD'], cwd=ROOT, stderr=sp.DEVNULL).returncode:
        return 'recorded on another branch'
    touched = [name for name in changed(proof['revision']) if RELAY.match(name)]
    return 'changed '+touched[0] if touched else None


def choose(mode, since, proof, current, files):
    minimum = required(files)
    if mode != 'stable' and 'endurance' not in minimum:
        reason = 'focused checks' if minimum else 'documentation only'
        return sorted(minimum, key=lambda name: (-COST[name], name)), reason+' since '+since[:10]
    if mode == 'work':
        picked = {suite for pattern, suites in TOUCHES if any(pattern.match(name) for name in files) for suite in suites}
        if any(re.match(r'src/Link/|scripts/link\.php|tests/(terminal|editor|tmux)', name) for name in files):
            picked.add('terminal')
        return sorted(picked, key=lambda name: (-COST[name], name)), 'changes since '+since[:10]
    suites = STABLE.copy() if mode == 'stable' else minimum.copy()
    due = clients_due(proof, current)
    # A previous success on this candidate must not hide a later failed
    # attempt. Keep the four suites visible to the per-suite evidence check.
    if not due and proof['revision'] == git('rev-parse', 'HEAD'):
        due = 'verify latest client evidence for this revision'
    if due:
        suites.update(CLIENTS)
    reason = 'changed client inputs or uncertain scope' if minimum.issuperset(CLIENTS) else due
    return sorted(suites, key=lambda name: (-COST[name], name)), reason or 'real clients still covered by '+proof['revision'][:10]


def run(suite, env, head, observed=None):
    """Only the record written by this very run counts, for the revision chosen at the start."""
    CHECKS.mkdir(parents=True, mode=0o700, exist_ok=True)
    with tempfile.NamedTemporaryFile(dir=CHECKS, prefix=f'{head[:10]}-{suite}-', suffix='.attempt', delete=False):
        pass  # Even a runner interrupted before it creates a log invalidates earlier evidence.
    former = set(CHECKS.glob(f'*-{suite}-*.log'))
    result = sp.run(['bash', 'scripts/dev/checks.sh', suite], cwd=ROOT, env=env, stdin=sp.DEVNULL,
                    stdout=sp.PIPE)
    if result.returncode == 124 or (result.returncode and not result.stdout):
        raise SystemExit('Check stopped before a complete result. Review the budget and runner.')
    logs = [path for path in CHECKS.glob(f'{head[:10]}-{suite}-*.log') if path not in former]
    # The supervision hook can print its own confirmation before the runner's line.
    owned = (len(logs) == 1 and logs[0].resolve() == logs[0] and logs[0].is_file()
             and result.stdout.splitlines()[-1:] == [f'Run {logs[0].stem}'.encode()])
    lines = logs[0].read_text(errors='replace').splitlines() if owned else []
    valid = (lines and lines[0] == f'Start {head} {suite}'
             and re.fullmatch(rf'End {suite} [0-9]+s exit {result.returncode}', lines[-1]))
    end = lines[-1] if valid else f'End {suite} without a record for this revision'
    print(time.strftime('%H:%M:%S'), end, flush=True)
    if not valid or result.returncode:
        return False
    if observed is not None:
        context, passed = observed
        try:
            stamp = EVIDENCE['suite_stamp'](logs[0], head, suite, context)[1]
            passed[suite] = logs[0], stamp
            # A checkpoint is not a proof. A later clean release must still
            # reobserve the inputs and verify the newest attempt in both trees.
            with os.fdopen(os.open(logs[0].with_suffix('.pending'), os.O_WRONLY | os.O_CREAT |
                                   os.O_EXCL, 0o600), 'w') as checkpoint:
                checkpoint.write(stamp)
        except (ValueError, OSError):
            pass
    return True


def capacity(pressure=Path('/proc/pressure')):
    """Prefer one application suite under sustained stalls. Never pause all work."""
    for resource, kind, threshold in [('cpu','some',50), ('memory','full',5), ('io','full',20)]:
        try:
            sample = (pressure/resource).read_text()
        except OSError:
            continue
        match = re.search(r'^'+kind+r' avg10=([0-9]+(?:\.[0-9]+)?) ', sample, re.M)
        if match and float(match[1]) >= threshold:
            return 1
    return 2


def execute(suites, env, head, observed=None, *, retry=True):
    # Each terminal suite already runs multiple clients and browsers. Overlap
    # with a browser share can exhaust local registration and input deadlines.
    failed = []
    args = (env, head, observed) if observed is not None else (env, head)
    for name in ('terminal', *(s for s in CLIENTS if s != 'terminal')):
        if name in suites and not run(name, *args):
            failed.append(name)
    quick = [name for name in reversed(suites) if name not in CLIENTS]
    # Reconsider the next start after each completion. Let work in flight finish.
    with ThreadPoolExecutor(2) as app:
        jobs, active = {}, set()
        while quick:
            limit = capacity()
            while len(active) < limit and quick:
                name = quick.pop()
                jobs[name] = app.submit(run, name, *args)
                active.add(jobs[name])
            completed, active = wait(active, return_when=FIRST_COMPLETED)
            # Do not keep launching groups after a policy or infrastructure stop.
            for job in completed:
                job.result()
        failed.extend(name for name, job in jobs.items() if not job.result())
    # A retry cannot become a first-pass success after interruption.
    unstable = [name for name in failed if run(name, env, head)] if retry else []
    return [name for name in failed if name not in unstable], unstable


@contextmanager
def exclusive_release(root):
    """Share one advisory lock between the supervisor and its isolated checkouts."""
    directory = os.open(root, os.O_RDONLY | os.O_DIRECTORY)
    try:
        try:
            fcntl.flock(directory, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise SystemExit('A full acceptance run is already active. Wait for its result.')
        yield
    finally:
        os.close(directory)


def main(args):
    dry = args[:1] == ['plan']
    args = args[1:] if dry else args
    if not args or args[0] not in ('work', 'release', 'stable') or len(args) > (2 if args[0] == 'work' else 1):
        raise SystemExit(__doc__)
    if git('status', '--porcelain'):
        raise SystemExit('Commit first. Only a committed revision can be tested.')
    active = ROOT/'local/supervisor/active.json'
    if len(args) == 2:
        since = git('rev-parse', args[1])
    elif os.path.lexists(active):
        since = json.loads(EVIDENCE['read'](active))['base']
    else:
        since = git('rev-parse', 'origin/main')
    lock = nullcontext()
    supervisor = ROOT
    if not dry and args[0] != 'work':
        source = sp.run(['git','config','--local','--get','sohub.supervisorRoot'], cwd=ROOT, capture_output=True, text=True)
        if source.returncode not in (0, 1):
            raise SystemExit('Cannot locate the supervisor checkout.')
        supervisor = Path(source.stdout.strip() or ROOT)
        lock = exclusive_release(supervisor)
    with lock:
        head = git('rev-parse', 'HEAD')
        files = diff(ROOT, since, head)
        review = None
        guarded = False
        if os.path.lexists(active):
            record = json.loads(EVIDENCE['read'](active))
            directory = runpy.run_path(str(ROOT/'scripts/dev/adp.py'))['home']()
            if since != record['base']:
                raise ValueError('Use the approved base for supervised checks')
            if args[0]=='stable':
                if record['review'].get('stable_checks') is not True:
                    raise ValueError('Stable checks require a separate reviewed scope')
            else:
                review = reviewed(ROOT,directory,record,head,files)
                if directory and 'edit' in record['scope']:
                    guarded = 'resumption' in EVIDENCE['baseline'](directory,record)
        integrated = args[0]=='stable' or (not review and args[0]=='release' and 'endurance' in required(files))
        proof = json.loads(PROOF.read_text()) if integrated and PROOF.is_file() else None
        current = versions() if integrated else {}
        if review:
            suites = sorted(review[0], key=lambda name: (-COST[name],name))
            reason = 'reviewed impacts '+review[1]
        else:
            suites, reason = choose(args[0], since, proof, current, files)
        print(len(suites), 'suites ·', reason, '·', ' '.join(suites), flush=True)
        if dry or not suites:
            return 0
        budget = runpy.run_path(str(ROOT/'scripts/dev/check_time.py'))
        return verify(args[0], suites, current, head, {CHECKS, supervisor/'local/checks'},
                      budget['admit'], guarded=guarded)


def covered(folders, head, suites, context):
    results = {}
    if context:
        for suite in suites:
            try:
                results[suite] = EVIDENCE['reusable'](CHECKS, folders, head, suite, context)
            except (OSError, ValueError, RuntimeError):
                continue
    return results


def recover_checkpoints(folders, head, context, suites):
    """Revalidate interrupted first passes against the new release inventory."""
    for suite in suites:
        try:
            log = EVIDENCE['newest_log'](folders, head, suite)
            if log.parent != CHECKS or log.with_suffix('.proof').exists():
                continue
            stamp = EVIDENCE['read'](log.with_suffix('.pending')).decode('ascii')
            remember(folders, head, context, {suite:(log,stamp)}, ())
        except (OSError, ValueError, RuntimeError):
            continue


def invalidate_checkpoints(passed):
    """Observed drift is conclusive even if the previous environment returns."""
    for log, _ in passed.values():
        checkpoint = log.with_suffix('.pending')
        if checkpoint.is_file() and not checkpoint.is_symlink():
            checkpoint.rename(log.with_suffix('.discarded'))


def remember(folders, head, context, passed, unstable):
    """Only direct successes, on the same inputs before and after the matrix."""
    saved = 0
    for suite, (log, stamp) in passed.items():
        if suite in unstable:
            continue
        try:
            if (log == EVIDENCE['newest_log'](folders, head, suite)
                    and EVIDENCE['suite_stamp'](log, head, suite, context)[1] == stamp):
                with os.fdopen(os.open(log.with_suffix('.proof'), os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), 'w') as proof:
                    proof.write(stamp)
                saved += 1
        except (OSError, ValueError, RuntimeError):
            continue
    return saved


def verify(mode, suites, current, head, folders, admit=None, *, guarded=False):
    env = dict(os.environ, SOHUB_ENDURANCE='180' if mode == 'stable' else '20')
    # This per-command ID must not enter the runner or the inventoried environment.
    # Keep both the supervisor session and the thread for every authority check.
    env.pop('CODEX_TOOL_CALL_ID', None)
    env.pop('SOHUB_ARCHIVE_POOL', None)
    began = time.time()
    if mode == 'release':
        # Check before loading the private runtime, even if no suite needs to start.
        sp.run([sys.executable, '-IB', 'scripts/dev/authority.py', '--hook', 'verify'],
               cwd=ROOT, check=True, stdout=sp.DEVNULL)
    started = time.monotonic()
    context = release_context(head, env, current) if mode == 'release' else None
    if context and git('rev-parse', 'HEAD') == head and not git('status', '--porcelain'):
        recover_checkpoints(folders, head, context, suites)
    inventory_seconds = time.monotonic()-started
    reused = covered(folders, head, suites, context)
    if reused:
        print('Reused', context, *(name+'='+stamp for name, (_, stamp) in reused.items()), flush=True)
        for name, (seconds, _) in reused.items():
            print(time.strftime('%H:%M:%S'), f'End {name} {seconds}s exit 0', flush=True)
    passed = {}
    remaining = [name for name in suites if name not in reused]
    if remaining and admit:
        admit(remaining, COST)
    # The first admitted archive consumer pays for preparation. Never accept
    # a caller's template, and never reuse it across release invocations.
    pool = (tempfile.TemporaryDirectory(prefix='sohub-archive-', dir='/tmp')
            if guarded and len(remaining) > 1 else nullcontext())
    with pool as folder:
        child = dict(env, SOHUB_ARCHIVE_POOL=folder) if folder else env
        failed, unstable = execute(remaining, child, head, (context, passed) if context else None,
                                   retry=not guarded)
    if git('rev-parse', 'HEAD') != head or git('status', '--porcelain'):
        invalidate_checkpoints(passed)
        raise SystemExit('The checkout changed during the run. Nothing is proven.')
    saved, inputs = 0, 'unavailable'
    if context:
        started = time.monotonic()
        final = release_context(head, env, versions() if current else {})
        inventory_seconds += time.monotonic()-started
        if final != context:
            invalidate_checkpoints(passed)
            if final:
                inputs = 'changed'
            if reused:
                raise SystemExit('Release inputs changed during reuse. Run the matrix again.')
        else:
            if covered(folders, head, reused, context) != reused:
                raise SystemExit('Release evidence changed during reuse. Run the matrix again.')
            saved = remember(folders, head, context, passed, unstable)
            inputs = 'stable'
    if mode == 'release':
        print(f'Proofs {saved} · inputs {inputs} · inventory {round(inventory_seconds*1000)} ms')
    if set(CLIENTS) <= set(suites) and not failed and not set(CLIENTS) & set(unstable):
        PROOF.write_text(json.dumps(dict(revision=head, versions=current)))
    print('Finished in %d s · failed %s · passed only alone %s' % (time.time()-began, ' '.join(failed) or 'none', ' '.join(unstable) or 'none'))
    return 1 if failed else 0


if __name__ == '__main__':
    try:
        if sys.argv[1:2] == ['authorize'] and len(sys.argv)==3:
            directory = runpy.run_path(str(ROOT/'scripts/dev/adp.py'))['home']()
            if directory:
                record = json.loads(EVIDENCE['read'](directory/'active.json'))
                authorize_group(ROOT,directory,record,sys.argv[2])
        else:
            sys.exit(main(sys.argv[1:]))
    except (ValueError,TypeError,KeyError,OSError) as exc:
        sys.exit('Impact review refused. '+(str(exc) if type(exc)==ValueError else 'Check scope and revision.'))
