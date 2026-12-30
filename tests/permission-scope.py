# @author Florent HAZARD <f.hazard@sowapps.com>
"""Disposable clients only. Count calls reaching a fake MCP server, independently of tmux."""
import json
import os
import shlex
import shutil
import subprocess as sp
import time


def exercise(client, root, launch, model, mux, start):
    calls = root/'calls'
    (root/'fixture').touch(exist_ok=False)
    logs = root/('.codex/sessions' if client == 'codex' else '.claude/projects')

    def receipts():
        return calls.read_text().splitlines() if calls.exists() else []

    def step(sequence, expected, choices):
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
                raise AssertionError((client,sequence,receipts(),model.prompts,screen()[-760:]))
            def dialog(frame, name):
                return ('Allow the other MCP server to run tool "sohub_'+name+'"?') in frame if client=='codex' else (
                    ('other — Sohub '+name.title()+' Tool:') in frame and 'Do you want to proceed?' in frame)
            for index, choice in enumerate(choices):
                wait_for(lambda frame: dialog(frame,'plan') and len(receipts())==len(old)+index)
                time.sleep(.65)
                path, = set(logs.rglob('*.jsonl'))-files
                assert len(receipts())==len(old)+index
                raw = sp.check_output(['php','tests/terminal.php',root,pane,client,shutil.which(client),
                                       'isolated-mcp',path,choice],text=True,timeout=10,
                                       env=dict(os.environ,SOHUB_CODEX_BASH_CHILD='0'))
                label,state = json.loads(raw)
                assert state in ('answered','unknown'), (choice,label,state)
                print(client,choice,label,state,flush=True)
            if choices and choices[-1]=='refuse':
                wait_for(lambda frame: not dialog(frame,'plan'))
                time.sleep(.5)
            else:
                wait_for(lambda frame: dialog(frame,'question'))
            assert receipts()==old+['other-plan']*expected, (sequence,receipts(),expected)
        finally:
            mux('kill-session','-t',pane,check=False)
            time.sleep(.4)

    step(['plan','question'],0,['refuse'])
    step(['plan','plan','plan','question'],3,['once','session' if client=='codex' else 'always'])
    if client=='codex':
        # A session decision must end with the client. A one-time choice has already expired.
        step(['plan','plan','question'],2,['always'])
    step(['plan','question'],1,[])
    print(client,'verified one-time and persistent scope, new session and unrelated tool prompt',flush=True)
