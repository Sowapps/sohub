#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Prepare isolated assignments on the committed tree. Integration stays manual."""
import argparse
import json
import os
from pathlib import Path
import re
import subprocess as sp
import tempfile
import time
import sys

ROOT = Path(__file__).resolve().parents[2]
ENV = {key:os.environ[key] for key in ('HOME','USER','PATH','LANG') if key in os.environ}
ENV['GIT_TERMINAL_PROMPT'] = '0'


def parse_start(text):
    """Return the Linux start time (clock ticks since boot) from /proc/PID/stat, or None.
    The command name may contain spaces and parentheses, so split after the last one."""
    head, sep, tail = text.rpartition(')')
    fields = tail.split()
    if not sep or len(fields) < 20 or fields[0] == 'Z' or not fields[19].isdigit():
        return None
    return int(fields[19])


def identity(pid):
    """Start time of a live process, or None when it is gone, a zombie or unreadable."""
    if type(pid) is not int or pid < 1:
        return None
    try:
        return parse_start(Path('/proc/%d/stat' % pid).read_text())
    except (OSError, ValueError):
        return None


def write_atomic(path, text):
    """Replace the file whole or not at all. The result stays private to the owner."""
    path = Path(path)
    fd, name = tempfile.mkstemp(dir=path.parent, prefix='.'+path.name+'.')
    try:
        with os.fdopen(fd, 'w') as stream:
            stream.write(text)
            stream.flush()
            os.fsync(stream.fileno())
        os.chmod(name, 0o600)
        os.replace(name, path)
    except BaseException:
        try:
            os.unlink(name)
        except OSError:
            pass
        raise
    dirfd = os.open(path.parent, os.O_RDONLY)
    try:
        os.fsync(dirfd)
    finally:
        os.close(dirfd)


def process_namespace():
    try:
        return os.readlink('/proc/self/ns/pid')
    except OSError:
        return None


def record_runner(job):
    """Persist the identity of the current process before any running status."""
    start = identity(os.getpid())
    if start is None:
        return False
    write_atomic(job/'runner.json',json.dumps(dict(pid=os.getpid(),start=start,namespace=process_namespace()))+'\n')
    return True


def assignment_state(job):
    """Report the verified state of an assignment directory. Nothing is killed or retried.
    running: recorded process alive with the same start time.
    stale: recorded process gone or its PID reused by another process.
    incomplete: status or identity missing, unreadable or legacy, so liveness is unknown."""
    job = Path(job)
    try:
        status = json.loads((job/'status.json').read_text())
        state = status['state']
        if not isinstance(state,str):
            raise ValueError
    except (OSError, ValueError, KeyError, TypeError):
        return 'incomplete'
    if state != 'running':
        return state
    try:
        runner = json.loads((job/'runner.json').read_text())
        pid, start = runner['pid'], runner['start']
        if type(pid) is not int or type(start) is not int or pid < 1:
            raise ValueError
    except (OSError, ValueError, KeyError, TypeError):
        return 'incomplete'
    if not Path('/proc/self/stat').exists():
        return 'incomplete'
    if not runner.get('namespace') or runner['namespace'] != process_namespace():
        return 'unverified'
    return 'running' if identity(pid) == start else 'stale'


def options(write=False):
    tools = 'Read,Glob,Grep' + (',Write,Edit' if write else '')
    return ['claude','--print','--restricted','--tools',tools,'--allowedTools',tools,
            '--permission-mode','dontAsk','--permission-prompts','none','--strict-mcp-config',
            '--mcp-config','{"mcpServers":{}}','--no-session-persistence','--setting-sources','',
            '--disable-slash-commands','--settings',json.dumps(dict(disableAllHooks=True,
            forceLoginMethod='claudeai',claudeMdExcludes=['/**']))]


def limits():
    with tempfile.TemporaryDirectory() as work:
        def run(args, data=''):
            return sp.run(args,input=data,env=ENV,cwd=work,capture_output=True,text=True,
                          timeout=18,check=True).stdout
        auth = json.loads(run(['claude','auth','status','--json']))
        if not auth.get('loggedIn') or auth.get('authMethod') != 'claude.ai':
            raise ValueError('Subscription login required')
        controls = [dict(type='control_request',request_id='init',request=dict(subtype='initialize')),
                    dict(type='control_request',request_id='usage',request=dict(subtype='get_usage',
                         detached=True,skip_behaviors=True))]
        raw = run(options()+['--verbose','--input-format','stream-json','--output-format','stream-json'],
                  ''.join(json.dumps(item)+'\n' for item in controls))
        for line in raw.splitlines():
            reply = json.loads(line).get('response',{})
            if not isinstance(reply,dict) or reply.get('request_id') != 'usage':
                continue
            result = reply.get('response')
            data = result.get('rate_limits') if isinstance(result,dict) else None
            if not isinstance(data,dict) or not all(isinstance(data.get(k),dict)
                    for k in ('five_hour','seven_day','extra_usage')):
                continue
            used = [data[k].get('utilization') for k in ('five_hour','seven_day')]
            if data['extra_usage'].get('is_enabled') is False and all(
                    type(n) in (float,int) and 0 <= n < 99 for n in used):
                print('Extra usage off. Used percentages', *used, flush=True)
                return
    raise ValueError('Check billing and quota before assigning work')


def review_call(command,prompt,work,wait=None):
    """Retry one read-only review after an explicit limit and a verified renewal."""
    def invoke():
        result = sp.run(command,input=prompt,env=ENV,cwd=work,capture_output=True,text=True,timeout=1200)
        return result,json.loads(result.stdout)
    result,data=invoke()
    if not (wait and data.get('is_error') and data.get('error')=='rate_limit'
            and not data.get('permission_denials') and wait()=='renewed'):
        return result,data
    # The first call may have used capacity before the limit was reported.
    prior=data.get('usage',{})
    turns=data.get('num_turns',0)
    result,data=invoke()
    usage=data.setdefault('usage',{})
    for field in ('input_tokens','output_tokens','cache_creation_input_tokens','cache_read_input_tokens'):
        usage[field]=usage.get(field,0)+prior.get(field,0)
    data['num_turns']=turns+data.get('num_turns',0)
    return result,data


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('assignment',nargs='?')
    parser.add_argument('--write',action='store_true')
    parser.add_argument('--detach',action='store_true')
    parser.add_argument('--wait-for-plan',metavar='PLAN',help='Wait for renewed capacity before starting this new assignment')
    args = parser.parse_args()
    wait=None
    if args.wait_for_plan:
        if not args.assignment:
            parser.error('A specific approved assignment is required')
        if not args.detach:
            import runpy
            quota = runpy.run_path(str(ROOT/'scripts/dev/quota.py'))
            def wait():
                return quota['wait_once'](ROOT/'local/supervisor','claude',args.wait_for_plan,quota['read_claude'])
            wait()
    if not (args.detach and args.wait_for_plan):
        limits()
    if not args.assignment:
        return
    if not re.fullmatch('[a-z][a-z0-9-]{0,40}',args.assignment):
        parser.error('Invalid assignment name')
    root = ROOT/'local/assignments'
    prompt = (root/(args.assignment+'.txt')).read_text()
    job = root/args.assignment
    if args.detach:
        if job.exists():
            parser.error('Choose an unused name')
        socket = root/'team.sock'
        cmd = ['tmux','-S',str(socket),'-f','/dev/null','new-session','-d','-s',args.assignment,
               '-c',str(ROOT),sys.executable,'-IB',str(Path(__file__).resolve()),args.assignment]
        if args.wait_for_plan:
            cmd.extend(['--wait-for-plan',args.wait_for_plan])
        sp.run(cmd+(['--write'] if args.write else []),env=ENV,timeout=10,check=True)
        if args.wait_for_plan:
            print('Assignment scheduled. Check capacity and status before any retry.')
            return
        for _ in range(60):
            if (job/'status.json').is_file():
                print('Assignment started',args.assignment)
                return
            time.sleep(.5)
        raise RuntimeError('No status file. Verify before retrying.')
    job.mkdir(mode=0o700)
    work = job/'work'
    sp.run(['git','clone','-q','--no-local','--single-branch',str(ROOT),str(work)],env=ENV,timeout=30,check=True)
    sp.run(['git','switch','-qc','job/'+args.assignment],env=ENV,cwd=work,timeout=10,check=True)
    args_cli = options(args.write)+['--output-format','json','--model','sonnet','--effort','medium','--max-turns','95']
    started = time.monotonic()
    report = dict(state='running',revision=sp.check_output(['git','rev-parse','HEAD'],cwd=work,text=True).strip())
    scope = ROOT/'local/supervisor/active.json'
    if scope.exists():
        report.update(client='claude',plan=json.loads(scope.read_text())['plan'],started=time.time())
    def save():
        write_atomic(job/'status.json',json.dumps(report,indent=2)+'\n')
    if not record_runner(job):
        raise RuntimeError('Cannot read the process identity')
    save()
    try:
        def renewed():
            status = wait()
            if status=='renewed':
                limits()
            return status
        result,data = review_call(args_cli,prompt,work,renewed if wait and not args.write else None)
        (job/'report.txt').write_text(data.get('result',''))
        denied = len(data.get('permission_denials',[]))
        report.update(denied=denied,turns=data.get('num_turns'),usage=data.get('usage',{}))
        if result.returncode or data.get('is_error') or denied:
            raise RuntimeError('Review partial assignment before any retry')
        report.update(state='review')
    finally:
        if report['state']=='running':
            report.update(state='interrupted')
        report.update(seconds=round(time.monotonic()-started,1),finished=time.time())
        save()
        print(report['state'],args.assignment,report['seconds'])


if __name__ == '__main__':
    os.umask(0o077)
    main()
