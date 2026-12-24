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


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('assignment',nargs='?')
    parser.add_argument('--write',action='store_true')
    parser.add_argument('--detach',action='store_true')
    args = parser.parse_args()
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
        sp.run(cmd+(['--write'] if args.write else []),env=ENV,timeout=10,check=True)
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
    def save():
        (job/'status.json').write_text(json.dumps(report,indent=2)+'\n')
    save()
    try:
        result = sp.run(args_cli,input=prompt,env=ENV,cwd=work,capture_output=True,text=True,timeout=1200)
        data = json.loads(result.stdout)
        (job/'report.txt').write_text(data.get('result',''))
        denied = len(data.get('permission_denials',[]))
        report.update(denied=denied,turns=data.get('num_turns'),usage=data.get('usage',{}))
        if result.returncode or data.get('is_error') or denied:
            raise RuntimeError('Review partial assignment before any retry')
        report.update(state='review')
    finally:
        if report['state']=='running':
            report.update(state='interrupted')
        report.update(seconds=round(time.monotonic()-started,1))
        save()
        print(report['state'],args.assignment,report['seconds'])


if __name__ == '__main__':
    os.umask(0o077)
    main()
