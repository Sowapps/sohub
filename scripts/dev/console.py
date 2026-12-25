#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Hand a selection made in the dedicated terminal to the console around it. Reads the selection on standard input.

Called by console.conf. The selection first loses what the display added: the two-column margin, trailing spaces and
the breaks of a wrapped line. A break is removed only if the conversation itself has these words on one line, so two
commands are never joined. Nothing is stored outside the two tmux buffers and nothing is printed.
"""
import json
import os
from pathlib import Path
import re
import subprocess as sp
import sys

MARGIN = 2
RECENT = 4 << 20


def source(thread):
    """Recent text of the conversation, as displayed: without emphasis and code marks."""
    if not re.fullmatch('[0-9a-f-]{36}', thread or ''):
        return ''
    folder = Path(os.environ.get('CLAUDE_CONFIG_DIR') or Path.home()/'.claude')/'projects'
    found = []
    for log in folder.glob('*/'+thread+'.jsonl'):
        with log.open('rb') as stream:
            stream.seek(max(0, log.stat().st_size - RECENT))
            for line in stream:
                try:
                    content = (json.loads(line).get('message') or {}).get('content')
                except (ValueError, AttributeError):
                    continue
                parts = [content] if isinstance(content, str) else [
                    part.get('text') for part in content or [] if isinstance(part, dict)]
                found += [part for part in parts if isinstance(part, str)]
    return re.sub(r'\*\*|`', '', '\n'.join(found))


def clean(text, width, known=''):
    lines = [re.sub('^● ', '  ', line.rstrip()) for line in text.split('\n')]
    shown = ' ' * MARGIN
    # The first line can start in the middle: only the others tell whether the margin was selected.
    margin = MARGIN if all(line.startswith(shown) for line in lines[1:] if line) else 0
    out, before = [], ''
    for line in lines:
        body = line.lstrip(' ')
        # The display breaks a line only when the next word does not fit.
        if before and body and len(before) + 1 + len(body.split(' ')[0]) > width - MARGIN:
            tail, head = out[-1].lstrip(' ')[-60:], body[:40]
            glue = next((g for g in (' ', '') if tail + g + head in known), None)
            if glue is not None:
                out[-1] += glue + body
                before = line
                continue
        out.append(line[min(margin, len(line) - len(body)):])
        before = line
    return '\n'.join(out)


def tmux(socket, *args, **options):
    return sp.run(['tmux', '-S', socket, *args], capture_output=True, text=True, timeout=5, check=True, **options).stdout


def outer(socket):
    """Find the console displaying this terminal, and in it the client last used, never the others."""
    clients = [line.split() for line in tmux(socket, 'list-clients', '-F', '#{client_activity} #{client_tty}').splitlines()]
    if not clients:
        return None
    tty = max(clients, key=lambda c: int(c[0]))[1]
    # The development host hides its console from the shell environment, so look at the account's own servers.
    folder = Path(os.environ.get('TMUX_TMPDIR', '/tmp'), 'tmux-'+str(os.getuid()))
    for candidate in sorted(folder.glob('*')):
        try:
            panes = [line.split() for line in tmux(str(candidate), 'list-panes', '-a', '-F', '#{pane_tty} #{session_id}').splitlines()]
            sessions = {session for found, session in panes if found == tty}
            if sessions:
                views = [line.split() for line in tmux(str(candidate), 'list-clients', '-F',
                                                       '#{client_activity} #{session_id} #{client_name}').splitlines()]
                views = [view for view in views if view[1] in sessions]
                return (str(candidate), max(views, key=lambda v: int(v[0]))[2]) if views else None
        except (OSError, sp.SubprocessError):
            continue
    return None


def main():
    socket = os.environ['TMUX'].split(',')[0]
    width = int(tmux(socket, 'display-message', '-p', '#{pane_width}'))
    text = clean(sys.stdin.read(), width, source(os.environ.get('SOHUB_CONSOLE_THREAD')))
    if not text:
        return
    tmux(socket, 'load-buffer', '-', input=text)
    around = outer(socket)
    if around is None:
        # Displayed directly by a terminal: this tmux may write to its clipboard itself.
        tmux(socket, 'load-buffer', '-w', '-', input=text)
        return
    console, client = around
    tmux(console, 'load-buffer', '-w', '-t', client, '-', input=text)


if __name__ == '__main__':
    main()
