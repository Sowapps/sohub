# @author Florent HAZARD <f.hazard@sowapps.com>
"""Disposable clients only. Count calls reaching a fake MCP server, independently of tmux."""
import json
import os
import shlex
import shutil
import subprocess as sp
import time


def exercise(client, root, launch, model, mux, start, tasks=None):
    calls = root/'calls'
    (root/'fixture').touch(exist_ok=False)
    logs = root/('.codex/sessions' if client == 'codex' else '.claude/projects')

    def receipts():
        return calls.read_text().splitlines() if calls.exists() else []

    def step(sequence, choices):
        old = receipts()
        files = set(logs.rglob('*.jsonl'))
        model.prompts = list(sequence)
        pane = mux('new-session','-dP','-F','#{pane_id}','-x','135','-y','38','exec '+shlex.join(launch))
        try:
            start(pane, mux, root/'test')
            def screen():
                return mux('capture-pane','-p','-t',pane)
            def wait_for(predicate):
                deadline = time.monotonic()+14
                while time.monotonic()<deadline:
                    if predicate(screen()): return
                    time.sleep(.15)
                raise AssertionError((client,tasks,sequence,receipts(),model.prompts))
            def dialog(frame, name):
                if tasks and not name.startswith('other:'):
                    return ('Allow the sohub_session MCP server to run tool "sohub_'+name+'"?') in frame
                name = name.removeprefix('other:')
                return ('Allow the other MCP server to run tool "sohub_'+name+'"?') in frame if client=='codex' else (
                    ('other — Sohub '+name.title()+' Tool:') in frame and 'Do you want to proceed?' in frame)
            prefix = 'own-' if tasks else 'other-'
            expected = old + [prefix+name.replace('_','-') for name in sequence[:-1]]
            for index, choice in choices:
                name = sequence[index]
                wait_for(lambda frame: dialog(frame,name) and len(receipts())==len(old)+index)
                time.sleep(.65)
                path, = set(logs.rglob('*.jsonl'))-files
                assert receipts()==expected[:len(old)+index]
                raw = sp.check_output(['php','tests/terminal.php',root,pane,client,shutil.which(client),
                                       'isolated-mcp',path,choice,name],text=True,timeout=10,
                                       env=dict(os.environ,SOHUB_CODEX_BASH_CHILD='0'))
                label,state = json.loads(raw)
                assert state in ('answered','unknown','different','successor','identical'), (choice,label,state)
                if index == 0 and choice == 'once' and sequence[1] == name:
                    # The plan fixture randomizes the contact and request. Only the task query is byte-identical.
                    if tasks:
                        assert state == 'successor', (client, name, state)
                    else:
                        assert state in ('different','successor'), (client, name, state)
                if tasks and choice=='always':
                    assert label.startswith('Always allow'), label
                print(client,tasks or 'scope',name,choice,label,state,flush=True)
            if choices and choices[-1][1]=='refuse':
                wait_for(lambda frame: not dialog(frame,'plan'))
                time.sleep(.5)
                expected = old
            elif sequence[-1]=='done':
                wait_for(lambda frame: 'Fixture complete' in frame and 'enter to submit' not in frame)
            else:
                wait_for(lambda frame: dialog(frame,sequence[-1]) and receipts()==expected)
            assert receipts()==expected, (sequence,receipts(),expected)
            if tasks:
                print(tasks,receipts()[len(old):],'then',sequence[-1],flush=True)
        finally:
            mux('kill-session','-t',pane,check=False)
            time.sleep(.4)

    if tasks == 'all':
        # Two fresh processes, same stored settings, no permission keystrokes.
        for _ in range(2):
            step(['tasks','task_update','other:tasks'],[])
        return
    if tasks:
        # Exact same arguments and prompt. The second call still needs its own decision.
        step(['tasks','tasks'],[(0,'once')])
        step(['tasks','task_update','task_update','tasks','done'],[(0,'always'),(1,'always')])
        config = (root/'.codex/config.toml').read_text()
        for name in ('tasks','task_update'):
            approval = f'[mcp_servers.sohub_session.tools.sohub_{name}]\napproval_mode = "approve"'
            assert (approval in config)==(tasks=='stored'), (tasks,name)
        # A fresh native session distinguishes persistence from an in-memory grant.
        step(['tasks','task_update','plan'],[] if tasks=='stored' else [(0,'once'),(1,'once')])
        return
    step(['plan','question'],[(0,'refuse')])
    step(['plan','plan','plan','question'],[(0,'once'),(1,'session' if client=='codex' else 'always')])
    if client=='codex':
        # A session decision must end with the client. A one-time choice has already expired.
        step(['plan','plan','question'],[(0,'always')])
    step(['plan','question'],[])
    print(client,'verified one-time and persistent scope, new session and unrelated tool prompt',flush=True)
