#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Hand a selection made in the dedicated terminal to the console around it. Reads the selection on standard input.

Called by console.conf. The selection first loses what the display added: the margin, trailing spaces and the line
breaks of a wrapped paragraph. Nothing is stored outside the two tmux buffers and nothing is printed.
"""
import os
from pathlib import Path
import re
import subprocess as sp
import sys

ITEM = re.compile(r'([-*+•●⎿│┌├└╭╰─❯>#$|]|\d+[.)])(\s|$)|```')


def clean(text, width):
    lines = [line.rstrip() for line in text.split('\n')]
    lines = [re.sub('^● ', '  ', line) for line in lines]
    # The first line can start in the middle: its own indentation proves nothing.
    margins = [len(line) - len(line.lstrip(' ')) for line in lines[1:] if line]
    margin = min(margins, default=len(lines[0]) - len(lines[0].lstrip(' ')))
    out, wrapped = [], False
    for line in lines:
        body = line.lstrip(' ')
        if wrapped and body and not ITEM.match(body) and before + 1 + len(body.split(' ')[0]) > width:
            out[-1] += ' ' + body
        else:
            out.append(line[min(margin, len(line) - len(body)):])
        # A line filling the whole width may have been cut inside a word: keep its break.
        before, wrapped = len(line), bool(body) and len(line) < width
    return '\n'.join(out)


def tmux(socket, *args, **options):
    return sp.run(['tmux', '-S', socket, *args], capture_output=True, text=True, timeout=5, check=True, **options).stdout


def outer(socket):
    """Find the console displaying this terminal: one of its panes is the terminal of the client last used."""
    clients = [line.split() for line in tmux(socket, 'list-clients', '-F', '#{client_activity} #{client_tty}').splitlines()]
    if not clients:
        return None
    tty = max(clients, key=lambda c: int(c[0]))[1]
    # The development host hides its console from the shell environment, so look at the account's own servers.
    folder = Path(os.environ.get('TMUX_TMPDIR', '/tmp'), 'tmux-'+str(os.getuid()))
    for candidate in sorted(folder.glob('*')):
        try:
            panes = [line.split() for line in tmux(str(candidate), 'list-panes', '-a', '-F', '#{pane_tty} #{session_id}').splitlines()]
        except (OSError, sp.SubprocessError):
            continue
        for found, session in panes:
            if found == tty:
                return str(candidate), session
    return None


def main():
    socket = os.environ['TMUX'].split(',')[0]
    width = int(tmux(socket, 'display-message', '-p', '#{pane_width}'))
    text = clean(sys.stdin.read(), width)
    if not text:
        return
    tmux(socket, 'load-buffer', '-', input=text)
    around = outer(socket)
    if around is None:
        # Displayed directly by a terminal: this tmux may write to its clipboard itself.
        tmux(socket, 'load-buffer', '-w', '-', input=text)
        return
    console, session = around
    clients = tmux(console, 'list-clients', '-t', session, '-F', '#{client_name}').split()
    for client in clients:
        tmux(console, 'load-buffer', '-w', '-t', client, '-', input=text)


if __name__ == '__main__':
    main()
