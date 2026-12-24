#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Read-only proof of a single, fully visible SoHub follow-up on a local Codex turn."""
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess as sp
import uuid


def queue_line(screen, y):
    rows = screen.split('\n')
    if not 4 <= y < len(rows)-1 or rows[y] != '› Ask Codex to do anything':
        raise ValueError('No empty editor')
    if (rows[y-2].strip() != 'shift+← edit last queued message'
            or rows[y-4] != '• Queued follow-up inputs'
            or not any('esc to interrupt' in row for row in rows[max(0,y-9):y-4])):
        raise ValueError('Expected one active follow-up')
    match = re.fullmatch(r"  ↳ (: '\[SoHub ([a-f0-9-]{36})\] .*')", rows[y-3])
    if not match or len(match[1].encode()) > 1024:
        raise ValueError('Unrecognized preview')
    return str(uuid.UUID(match[2])), match[1]


def snapshot(cfg):
    raw = sp.check_output(['tmux','-S',cfg['socket'],'display-message','-p','-t',cfg['pane'],
        '#{cursor_x} #{cursor_y} #{pane_in_mode} #{synchronize-panes}', ';',
        'capture-pane','-p','-t',cfg['pane']], timeout=3, text=True)
    metadata, screen = raw.split('\n',1)
    x,y,mode,sync = metadata.split()
    if (x,mode,sync) != ('2','0','0'):
        raise ValueError('Unsafe editor state')
    return queue_line(screen,int(y))


def last_lifecycle(stream, size, reach=268435456, window=4194304):
    """Start offset of the last task lifecycle line within `reach` bytes of EOF.

    Bounded backwards windows; never a guess: raises when nothing is proven."""
    stream.seek(size-1)
    if stream.read(1) != b'\n':
        raise ValueError('Incomplete event')
    floor = max(0, size-reach)
    end = size
    while end > floor:
        start = max(floor, end-window)
        stream.seek(start)
        data = stream.read(end-start)
        skip = 0
        if start:
            skip = data.find(b'\n')+1
            if not skip or skip >= len(data):
                if start == floor:
                    break
                raise ValueError('Event too large')
        lines = data[skip:].split(b'\n')[:-1]
        cursor = end
        for raw in reversed(lines):
            cursor -= len(raw)+1
            if len(raw)+1 > 2097152:
                raise ValueError('Event too large')
            if not re.search(rb'"(?:task_started|task_complete|task_aborted|turn_aborted)"', raw):
                continue
            row = json.loads(raw)
            payload = row.get('payload') if isinstance(row, dict) else None
            if (isinstance(payload, dict) and row.get('type') == 'event_msg'
                    and payload.get('type') in ('task_started','task_complete','task_aborted','turn_aborted')):
                return cursor
        end = floor if start == floor and skip else start+skip
    raise ValueError('Local root unavailable')


def boundary(path):
    thread = str(uuid.UUID(Path(path).stem[-36:]))
    root = None
    local = False
    with open(path,'rb') as stream:
        size = os.fstat(stream.fileno()).st_size
        stream.seek(last_lifecycle(stream,size) if size > 33554432 else 0)
        while stream.tell() < size:
            raw = stream.readline(2097153)
            if len(raw)>2097152 or not raw.endswith(b'\n'):
                raise ValueError('Incomplete event')
            if b'"event_msg"' not in raw:
                continue
            row = json.loads(raw)
            if row.get('type') != 'event_msg':
                continue
            event = row['payload']
            kind = event.get('type')
            if kind == 'task_started':
                root = event.get('turn_id')
                if (event.get('root_turn_id') != root or event.get('turn_attribution',{}).get('turn_trigger') != 'user'
                        or not isinstance(event.get('started_at'),int)):
                    root = None
                local = False
            if (event.get('thread_id',thread) != thread or kind in ('task_complete','task_aborted','turn_aborted')):
                root = None
            if root and kind == 'item_completed' and event['item'].get('type') == 'UserMessage':
                if (event.get('turn_id') != root or event.get('root_turn_id',root) != root
                        or event.get('thread_id') != thread or b'[SoHub ' in raw):
                    root = None
                else:
                    local = True
        if not root or not local or stream.tell() != size or os.fstat(stream.fileno()).st_size != size:
            raise ValueError('Local root unavailable')
    return hashlib.sha256(('sohub.thread.v1/codex/'+thread).encode()).hexdigest(), str(uuid.UUID(root)), size


def proof(cfg, ledger, main):
    if cfg['client'] != 'codex' or not cfg['bash_child']:
        raise ValueError('Only a pinned Codex shell profile is supported')
    contact,instance = main['current_pair'](ledger)
    message,line = snapshot(cfg)
    record = main['transmission'](ledger,message)
    thread,root,offset = boundary(cfg['log'])
    if ((record['contact'],record['instance']) != (contact,instance) or snapshot(cfg) != (message,line)
            or os.stat(cfg['log']).st_size != offset):
        raise ValueError('Queue changed')
    return dict(record, queued_thread=thread, queued_after=root, offset=offset,
                literal=hashlib.sha256(line.encode()).hexdigest()), line
