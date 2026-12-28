#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Select a bound conversation. Selection never transfers the project."""
from datetime import datetime, timedelta, timezone
import fcntl
import hashlib
import re
from contextlib import contextmanager
import json
import os
from pathlib import Path
import runpy
import shutil
import stat
import subprocess as sp
import sys
import tempfile
import uuid

ROOT = Path(__file__).resolve().parents[2]
CLIENTS = {'codex': 'thread', 'claude': 'claude-thread'}


def git(*args):
    return sp.check_output(['git', *args], cwd=ROOT, text=True, timeout=30).strip()


def home():
    result = sp.run(['git', 'config', '--local', '--get', 'sohub.supervisorRoot'],
                    cwd=ROOT, capture_output=True, text=True, check=False)
    if result.returncode == 1 and not result.stderr:
        return None
    root = Path(result.stdout.strip())
    if result.returncode or not root.is_absolute() or root.resolve() != root:
        raise ValueError('Invalid supervision root')
    directory = root / 'local/supervisor'
    if directory.resolve() != directory or not directory.is_dir() or directory.stat().st_uid != os.getuid():
        raise ValueError('Restore the supervision record')
    return directory


def private(path):
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
        raise ValueError('Private file required')
    return path.read_text().strip()


def claude_settings(directory):
    # A handover profile belongs to the project, independent of review workers.
    requested = json.loads(private(directory/'claude-lead.json'))
    if (set(requested) != {'thread','model','effort'} or
            not re.fullmatch(r'[a-z][a-z0-9.-]{1,63}',requested['model']) or
            requested['effort'] not in ('low','medium','high','xhigh','max') or
            str(uuid.UUID(requested['thread'])) != requested['thread']):
        raise ValueError('Invalid lead settings')
    return requested


def claude_options(directory, thread):
    profile = claude_settings(directory)
    if profile['thread'] != thread:
        raise ValueError('Unrelated lead profile')
    return ['--model',profile['model'],'--effort',profile['effort']]


# The window belongs to the launch, not to one model's personal setting.
WINDOW = ['--autocompact','1000000']


def mcp_server():
    """Bind the reviewed tools to the local bridge for this launch only."""
    return sys.executable, ['-IB', str(ROOT/'scripts/dev/sohub-mcp.py')]


def mcp_permissions(client, argv=None):
    try:
        path = ROOT/'scripts/dev/mcp-policy.py'
        if path.resolve() != path or not path.is_file():
            raise ValueError('Unexpected policy path')
        policy = runpy.run_path(str(path))
        return policy['launch_options'](client,argv)
    except (OSError, ValueError, SyntaxError, AttributeError, KeyError, TypeError, RecursionError, sp.SubprocessError):
        print('Cannot verify SoHub tools. Check the bridge and local settings before unattended work.', file=sys.stderr)
        return []


def claude_mcp():
    command, args = mcp_server()
    # The option takes several values: another option must follow it.
    return ['--mcp-config', json.dumps({'mcpServers':{'sohub-session':{'type':'stdio','command':command,'args':args}}})]


def codex_command(thread):
    command, args = mcp_server()
    # JSON strings and string lists are also valid TOML values. The thread stays last for caller().
    return ['codex','resume','--sandbox','workspace-write','--no-alt-screen',
        '-c','model_reasoning_effort="high"','-c','tui.fullscreen_transcript=false',
        '-c','tui.status_line=["current-dir","git-branch","model-with-reasoning","context-used","five-hour-limit","weekly-limit"]',
        '-c','tui.status_line_use_colors=true',
        '-c','mcp_servers.sohub_session.command='+json.dumps(command),
        '-c','mcp_servers.sohub_session.args='+json.dumps(args),
        '-c','mcp_servers.sohub_session.tool_timeout_sec=180',*mcp_permissions('codex'),thread]


def claude_terminal(directory, thread):
    """The host owns the only terminal. Supply the selected client and conversation."""
    return ['env','CLAUDE_CODE_DISABLE_ALTERNATE_SCREEN=1',
            shutil.which('claude'),*claude_mcp(),'--resume',thread,'--name','ADP SoHub Claude',
            *mcp_permissions('claude'),*claude_options(directory,thread),*WINDOW]


def binding(directory, client):
    if client == 'claude' and os.path.lexists(directory/'claude-lead.json'):
        return claude_settings(directory)['thread']
    value = private(directory / CLIENTS[client])
    if str(uuid.UUID(value)) != value:
        raise ValueError('Invalid thread')
    return value


def holder(directory):
    value = private(directory / 'holder')
    client, _, thread = value.partition(' ')
    bound = binding(directory, client)
    # The original Codex installation predates handover receipts.
    if thread != bound and value != 'codex':
        raise ValueError('The selected thread has changed')
    return client


def running_claude(process, thread, project, installed):
    """An upgrade can move the command symlink while the original client runs."""
    binary = (process/'exe').resolve()
    if binary == installed:
        return True
    if (binary.parent != installed.parent or binary.parent != Path.home()/'.local/share/claude/versions'
            or not re.fullmatch(r'[0-9]+[.][0-9]+[.][0-9]+', binary.name)
            or not binary.is_file() or binary.stat().st_uid != os.getuid()
            or binary.stat().st_mode & 0o022):
        return False
    state = json.loads(private(Path.home()/'.claude/sessions'/(process.name+'.json')))
    born = (process/'stat').read_text().rpartition(')')[2].split()[19]
    return (state.get('version') == binary.name and state.get('sessionId') == thread
            and state.get('pid') == int(process.name) and state.get('procStart') == born
            and state.get('cwd') == str(project) and (process/'cwd').resolve() == project)


def caller(directory, expected, *, native=True):
    if expected != holder(directory):
        raise ValueError('Not the holder')
    thread = binding(directory, expected)
    if expected == 'codex':
        if os.getenv('CODEX_THREAD_ID') != thread:
            raise ValueError('Wrong supervisor thread')
        if not native:
            return
    pid = os.getppid()
    binary = Path(shutil.which(expected) or '/missing').resolve()
    for _ in range(64):
        if pid <= 1:
            break
        process = Path('/proc', str(pid))
        if ((expected == 'codex' and (process/'exe').resolve() == binary)
                or (expected == 'claude' and running_claude(process,thread,directory.parents[1],binary))):
            args = (process/'cmdline').read_bytes().split(b'\0')
            if expected == 'codex' and b'resume' in args and args[-2] == thread.encode():
                return
            if expected == 'claude' and any(k in (b'--session-id', b'--resume', b'-r')
                    and v == thread.encode() for k,v in zip(args,args[1:])):
                return
            break
        pid = int((process/'stat').read_text().rpartition(')')[2].split()[1])
    raise ValueError('Wrong native process')


def available(directory, plan):
    if (not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9-]{0,63}', plan) or any(
            os.path.lexists(directory/(plan+suffix)) for suffix in ('.closed.json','.transferred'))):
        raise ValueError('Invalid or already completed plan')


def require_owner(record, native=True):
    directory = home()
    if directory is None:
        raise ValueError('Set the supervision root first')
    available(directory, record['plan'])
    caller(directory, record['holder'], native=native)
    current = json.loads(private(directory / 'active.json'))
    for field in ('plan', 'base', 'version', 'approval', 'scope', 'holder', 'evidence'):
        if current[field] != record[field]:
            raise ValueError('Divergent plan')
    if current.get('tags') != record.get('tags'):
        raise ValueError('Divergent tags')
    if current.get('baseline') != record.get('baseline'):
        raise ValueError('Divergent approved baseline')


@contextmanager
def locked(directory):
    if directory != ROOT/'local/supervisor':
        raise ValueError('Use the primary checkout')
    with os.fdopen(os.open(directory/'handover.lock', os.O_RDWR | os.O_CREAT |
                          os.O_NOFOLLOW, 0o600), 'r+b') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        yield


def card_intent(record):
    """Only an exact, previously reconciled card may be closed on keyboard approval."""
    if 'keyboard_card' not in record:
        return None
    card = record['keyboard_card']
    if (record['approval'] != 'GO' or 'mobile' not in record['scope'] or not isinstance(card, dict)
            or set(card) != {'contact','message_id'}
            or any(not isinstance(value,str) or str(uuid.UUID(value)) != value for value in card.values())):
        raise ValueError('Verify the keyboard decision and its original mobile card')
    return dict(card, request=str(uuid.uuid4()), resolution='handled',
                expires_at=(datetime.now(timezone.utc)+timedelta(minutes=4)).strftime('%Y-%m-%dT%H:%M:%SZ'))


def settle_card(intent):
    # The same adapter checks the current process, bound contact and exact receipt.
    cmd = [sys.executable,'-IB',str(ROOT/'scripts/dev/agent.py'),'resolve',
           intent['contact'],intent['request'],intent['expires_at']]
    try:
        result = sp.run(cmd, input=json.dumps(dict(message_id=intent['message_id'],resolution='handled')),
                        cwd=ROOT, timeout=22, text=True, capture_output=True)
        if not result.returncode:
            print('Keyboard decision acknowledged for the linked card.')
            return
    except (OSError,sp.SubprocessError):
        pass
    print('Plan active. Card closure unconfirmed. Verify the original request before retrying.', file=sys.stderr)


def activate(directory, plan):
    with locked(directory):
        available(directory, plan)
        source = directory/(plan+'.pending.json')
        record = json.loads(private(source))
        caller(directory,record['holder'])
        if (record['plan'] != plan or record['approval'] != 'GO' or not record['evidence'].strip()
                or not record['scope'] or record['base'] != git('rev-parse','HEAD')):
            raise ValueError('Unverified plan')
        if 'edit' in record['scope']:
            runpy.run_path(str(ROOT/'scripts/dev/evidence.py'))['baseline'](directory, record)
        intent = card_intent(record)
        if intent:
            record['card_receipt_request'] = intent
            pending = source.with_suffix('.decision')
            with pending.open('x') as out:
                json.dump(record,out)
            pending.replace(source)
        # Link exclusively so a concurrent or unrelated approval cannot be replaced.
        os.link(source, directory/'active.json', follow_symlinks=False)
        source.unlink()
    if intent:
        settle_card(intent)


def inventory(folder, create=False):
    if git('diff','--cached','--name-only'):
        raise ValueError('Reconcile staged changes before transfer')
    if create:
        folder.mkdir(mode=0o700)
    if folder.resolve() != folder or folder.stat().st_mode & 0o077:
        raise ValueError('Unsafe backup')
    entries = {}
    paths = os.fsdecode(sp.check_output(['git','ls-files','--modified','--others',
                                         '--exclude-standard','-z'], cwd=ROOT))
    for index,name in enumerate(sorted(set(paths.split(chr(0))) - {''})):
        source = ROOT/name
        if not source.is_file() or source.resolve() != source or source.stat().st_uid != os.getuid():
            raise ValueError('Reconcile deleted or indirect work')
        data = source.read_bytes()
        dest = folder/str(index)
        if create:
            with dest.open('xb') as out:
                out.write(data)
        if dest.is_symlink() or dest.read_bytes() != data:
            raise ValueError('Local work changed')
        entries[name] = [index, hashlib.sha256(data).hexdigest(), stat.S_IMODE(source.stat().st_mode)]
    manifest = folder/'manifest.json'
    if create:
        with manifest.open('x') as out:
            json.dump(entries,out,indent=2)
    if entries != json.loads(private(manifest)):
        raise ValueError('Inventory mismatch')
    return len(entries)


def snapshot(directory,plan):
    with locked(directory):
        record = json.loads(private(directory/'active.json'))
        require_owner(record)
        if record['plan'] != plan or 'handover' not in record['scope']:
            raise ValueError('No matching transfer')
        print('Protected working files:', inventory(directory/(plan+'.files'),create=True))


def transfer(directory, old, new, plan):
    if directory != ROOT/'local/supervisor' or old == new or not plan.isalpha() or not plan.isupper():
        raise ValueError('Invalid transfer')
    # Serialize role changes. The active plan must have been archived already.
    with locked(directory):
        caller(directory, old)
        binding(directory, new)
        record = json.loads(private(directory / (plan+'.closed.json')))
        head = git('rev-parse', 'HEAD')
        if (os.path.lexists(directory/'active.json') or record['plan'] != plan
                or record['approval'] != 'GO' or record['holder'] != old
                or record['transferTo'] != new or 'handover' not in record['scope']
                or record['verified'] != head or record['review']['revision'] != head
                or not record['evidence'] or not record['readiness'].strip()
                or record['targetThread'] != binding(directory, new) or git('symbolic-ref', '--short', 'HEAD') != 'main'
                or git('ls-remote', 'origin', 'refs/heads/main') != head+'\trefs/heads/main'):
            raise ValueError('Unverified transfer')
        git('cat-file', '-e', 'HEAD:notes/handover/'+plan+'.md')
        inventory(directory/(plan+'.files'))
        pending = None
        try:
            with tempfile.NamedTemporaryFile(dir=directory, mode='w', delete=False) as out:
                pending = Path(out.name)
                out.write(new+' '+record['targetThread']+'\n')
                out.flush()
                os.fsync(out.fileno())
            if (holder(directory) != old or os.path.lexists(directory/'active.json')
                    or git('rev-parse','HEAD') != head or binding(directory, new) != record['targetThread']):
                raise ValueError('State changed')
            # A crash after reservation requires reconciliation, never a blind replay.
            with (directory/(plan+'.transferred')).open('x') as receipt:
                receipt.write(head+'\n')
                receipt.flush()
                os.fsync(receipt.fileno())
            os.replace(pending,directory/'holder')
        finally:
            if pending is not None:
                pending.unlink(missing_ok=True)
        print('Holder:', holder(directory))


def same_conversation(cfg, pin, thread):
    """A surviving terminal may outlive its relay or the original profile expiry."""
    proc = Path('/proc', str(pin[5]))
    if (proc/'cwd').resolve() != ROOT:
        return False
    if cfg['client'] == 'codex':
        probe = runpy.run_path(str(ROOT/'scripts/dev/diagnose.py'))
        return probe['belongs_to_root'](Path(cfg['log']), probe['rollout_files'](proc/'fd'))
    args = (proc/'cmdline').read_bytes().split(b'\0')
    return running_claude(proc,thread,ROOT,Path(shutil.which('claude')).resolve()) and any(
        key in (b'--session-id', b'--resume', b'-r') and value == thread.encode()
        for key,value in zip(args,args[1:]))


def paired_terminal(links, client, thread):
    """Prefer the exact surviving process even if the relay stopped."""
    matches = []
    if links['BASE'].is_dir():
        for name in links['profiles']():
            try:
                cfg = links['load'](name, expiry=False)
            except (OSError, ValueError):
                continue
            if cfg['client'] != client or Path(cfg['log']).stem[-36:] != thread:
                continue
            registered = links['active'](name)
            try:
                pin = links['identity'](cfg)
                same = same_conversation(cfg, pin, thread)
            except (OSError, ValueError, sp.SubprocessError):
                if registered:
                    raise
                continue
            if registered and not same:
                raise ValueError('Changed conversation')
            if same and not any(existing[2] == pin for existing in matches):
                matches.append((name, cfg['socket'], pin))
    if len(matches) > 1:
        raise ValueError('Multiple linked terminals')
    return matches[0] if matches else None


def ensure_single(client, thread):
    """During migration, refuse a second process even before its mobile link exists."""
    for process in Path('/proc').glob('[0-9]*'):
        try:
            if process.stat().st_uid != os.getuid() or (process/'cwd').resolve()!=ROOT:
                continue
            args = (process/'cmdline').read_bytes().split(b'\0')
            if thread.encode() not in args:
                continue
            if (client == 'codex' and (process/'exe').resolve().name=='codex' and b'resume' in args
                or client == 'claude' and running_claude(process,thread,ROOT,Path(shutil.which('claude')).resolve())):
                raise ValueError('This conversation already runs outside the common launcher')
        except (FileNotFoundError,ProcessLookupError):
            continue


def main(args):
    os.umask(0o077)
    directory = home()
    if directory != ROOT/'local/supervisor':
        raise ValueError('Select the primary checkout')
    if len(args) == 2 and args[0] == '--open':
        return activate(directory,args[1])
    if len(args) == 2 and args[0] == '--snapshot':
        return snapshot(directory,args[1])
    if len(args) == 4 and args[0] == '--transfer':
        return transfer(directory, *args[1:])
    current = holder(directory)
    if args == ['--status']:
        print('Holder:', current, '| Binding configured. Liveness and phone access checked separately.')
        return
    if len(args) > 1 or (args and args[0] not in CLIENTS) or not sys.stdin.isatty():
        raise ValueError('Expected an interactive terminal')
    client = args[0] if args else current
    thread = binding(directory, client)
    if client != current:
        print('Standby only. Opening a conversation does not transfer authority.', flush=True)
    ensure_single(client, thread)
    if client == 'claude':
        os.execvp('env',claude_terminal(directory,thread))
    os.execvp('codex',codex_command(thread))


if __name__ == '__main__':
    try:
        main(sys.argv[1:])
    except (OSError, ValueError, KeyError, TypeError, IndexError, AttributeError, sp.SubprocessError):
        sys.exit('Cannot verify supervisor, binding or transfer. See scripts/dev/README.md.')
