#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Read the plan's local usage evidence. No network, message text or identifiers in the report."""
import argparse
from collections import Counter
from datetime import datetime, timedelta, timezone
import json
import os
from pathlib import Path
import re
import uuid

ROOT = Path(__file__).resolve().parents[2]
KEY = re.compile(r'[A-Z][A-Z0-9-]{0,31}')
JOB = re.compile(r'[a-z][a-z0-9-]{0,40}')
FIELDS = ('calls', 'cached', 'fresh', 'output')


def instant(value):
    dt = datetime.fromisoformat(value.replace('Z', '+00:00'))
    if dt.tzinfo is None:
        raise ValueError()
    return dt.timestamp()


def identity(value):
    if str(uuid.UUID(value)) != value:
        raise ValueError()
    return value


def private(path):
    if path.resolve() != path or not path.is_file() or path.stat().st_uid != os.getuid():
        raise ValueError()
    return path


def tokens(data, claude=False):
    keys = ('input_tokens', 'output_tokens', 'cache_read_input_tokens' if claude else 'cached_input_tokens')
    fresh, output, cached = (data[key] for key in keys)
    creation = data['cache_creation_input_tokens'] if claude else 0
    if any(type(n) is not int or n < 0 for n in (fresh, output, cached, creation)):
        raise ValueError()
    fresh += creation if claude else -cached
    if fresh < 0:
        raise ValueError()
    return (1, cached, fresh, output)


def total(rows):
    result = dict(zip(FIELDS, map(sum, zip((0, 0, 0, 0), *rows))))
    result['input'] = result['cached'] + result['fresh']
    result['total'] = result['input'] + result['output']
    return result


def events(path, markers, issues):
    # Filter by record kind before decoding. Ignore an in-flight trailing line.
    with private(path).open('rb') as stream:
        for line in stream:
            if not any(marker in line for marker in markers):
                continue
            if not line.endswith(b'\n'):
                issues.add('partial line')
                continue
            try:
                row = json.loads(line)
                yield instant(row['timestamp']), row
            except (KeyError, ValueError, TypeError, AttributeError):
                issues.add('unreadable event')


def codex(path, thread, start, end, issues):
    actual, snapshots = {}, {}
    spawns = set()
    for stamp, row in events(path, (b'"token_usage_record"', b'"token_count"', b'"spawn_agent"'), issues):
        if not start <= stamp <= end:
            continue
        try:
            kind, data = row['type'], row['payload']
            if kind == 'token_usage_record' and data['thread_id'] == thread:
                key = data['response_id']
                if not key:
                    raise ValueError()
                value = tokens(data['usage'])
                if actual.setdefault(key, value) != value:
                    issues.add('conflicting response')
            elif kind == 'event_msg' and data.get('type') == 'token_count' and data.get('info'):
                info = data['info']
                # Legacy counters include a compaction placeholder on some clients.
                key = info['total_token_usage']['total_tokens']
                value = tokens(info['last_token_usage'])
                snapshots.setdefault(key, value)
            elif kind == 'response_item' and data.get('type') == 'function_call' and data.get('name') == 'spawn_agent':
                spawns.add(data['call_id'])
        except (ValueError, KeyError, TypeError, AttributeError):
            issues.add('missing Codex counter')
    if not actual and snapshots:
        issues.add('legacy snapshot estimate')
    if actual and Counter(snapshots.values()) - Counter(actual.values()):
        issues.add('unmatched snapshots')
    if not actual and not snapshots:
        issues.add('no Codex responses')
    return total((actual or snapshots).values()), len(snapshots), len(spawns)


def meta(path):
    with private(path).open('rb') as stream:
        row = json.loads(stream.readline(1024 * 1024))
    if row['type'] != 'session_meta':
        raise ValueError()
    return row['payload']


def codex_tree(folder, thread, start, end, issues):
    root, = folder.rglob('*-' + identity(thread) + '.jsonl')
    if meta(root)['id'] != thread:
        raise ValueError()
    # Read only first-line metadata to establish direct and nested parentage.
    candidates = {}
    day = datetime.fromtimestamp(start, timezone.utc).date()
    last = datetime.fromtimestamp(end, timezone.utc).date()
    while day <= last:
        for path in (folder / day.strftime('%Y/%m/%d')).glob('rollout-*.jsonl'):
            if path == root:
                continue
            try:
                data = meta(path)
                source = data.get('source')
                spawn = source.get('subagent', {}).get('thread_spawn', {}) if isinstance(source, dict) else {}
                parent = data.get('parent_thread_id') or spawn.get('parent_thread_id')
                if parent and start <= instant(data['timestamp']) <= end:
                    candidates.setdefault(parent, []).append((identity(data['id']), path))
            except (ValueError, KeyError, TypeError, OSError, AttributeError):
                continue
        day += timedelta(days=1)
    jobs = [(thread, root)]
    seen = set()
    reports = []
    observed = expected = 0
    for key, path in jobs:
        if key in seen:
            continue
        seen.add(key)
        count, legacy, spawns = codex(path, key, start, end, issues)
        reports.append(count)
        observed += legacy
        expected += spawns
        jobs.extend(candidates.get(key, ()))
    if expected != len(reports) - 1:
        issues.add('mission count mismatch')
    return reports, observed


def claude(path, session, start, end, issues):
    # Streaming assistant blocks can repeat the same model response.
    rows = {}
    for stamp, row in events(path, (b'"usage"',), issues):
        if row.get('type') != 'assistant' or row.get('sessionId') != session:
            continue
        try:
            message = row['message']
            key = row.get('requestId') or message.get('id')
            if not key:
                if start <= stamp <= end:
                    issues.add('unknown Claude request')
                continue
            if stamp <= end:
                rows[key] = (stamp, tokens(message['usage'], True))
        except (ValueError, TypeError, AttributeError, KeyError):
            if start <= stamp <= end:
                issues.add('missing Claude counter')
    report = total(value for stamp, value in rows.values() if stamp >= start)
    if not report['calls']:
        issues.add('no Claude responses')
    return report


def assignment(job, issues, plan, start, end):
    # The non-persistent Claude helper exposes totals and turns, not per-call events.
    try:
        status = json.loads(private(job / 'status.json').read_text())
        if status.get('client','claude') != 'claude' or status.get('plan',plan) != plan:
            raise ValueError()
        # Older private summaries have no clock fields. Use their file time
        # and elapsed duration only when the entire interval fits.
        finished = status.get('finished', (job/'status.json').stat().st_mtime)
        began = status.get('started', finished-status.get('seconds',0))
        if not start <= began <= finished <= end:
            issues.add('assignment outside measurement window')
            return total([])
        if 'started' not in status and 'seconds' not in status:
            issues.add('unknown assignment start')
        if status.get('state') != 'review':
            issues.add('unfinished assignment')
        item = total([tokens(status['usage'], True)])
        item['calls'] = 0
        issues.add('Claude helper call count unavailable')
        return item
    except (ValueError, KeyError, TypeError, AttributeError, OSError):
        issues.add('missing assignment counters')
        return total([])


def collect(root, record, start, end, *, home=None):
    if not 0 < start <= end or end - start > 31 * 86400:
        raise ValueError()
    issues = set()
    home = home or Path.home()
    supervisor = root / 'local/supervisor'
    client = record['holder']
    legacy = None
    if client == 'codex':
        thread = identity(private(supervisor / 'thread').read_text().strip())
        if os.environ.get('CODEX_THREAD_ID', thread) != thread:
            raise ValueError()
        reports, legacy = codex_tree(Path(os.getenv('CODEX_HOME', home / '.codex')) / 'sessions',
                                     thread, start, end, issues)
    elif client == 'claude':
        thread = identity(private(supervisor / 'claude-thread').read_text().strip())
        path, = (home / '.claude/projects').glob('*/' + thread + '.jsonl')
        reports = [claude(path, thread, start, end, issues)]
        for sub in sorted((path.with_suffix('') / 'subagents').glob('agent-*.jsonl')):
            if sub.stat().st_mtime >= start:
                counts = claude(sub, thread, start, end, issues)
                if counts['calls']:
                    reports.append(counts)
    else:
        raise ValueError()
    jobs = record['review'].get('claude_jobs', [])
    if not isinstance(jobs, list) or not all(isinstance(n, str) and JOB.fullmatch(n) for n in jobs):
        raise ValueError()
    # Named older jobs are explicit. New isolated helper runs label their own
    # status so a missing result is reported even when there is no transcript.
    names = set(jobs)
    for path in (root / 'local/assignments').glob('*/status.json'):
        if not JOB.fullmatch(path.parent.name):
            continue
        try:
            status = json.loads(private(path).read_text())
            if status.get('plan') == record['plan'] and status.get('client') == 'claude':
                if start <= status['started'] <= end:
                    names.add(path.parent.name)
        except (OSError, KeyError, TypeError, ValueError, AttributeError):
            continue
    for name in sorted(names):
        reports.append(assignment(root / 'local/assignments' / name, issues, record['plan'], start, end))
    if record['review'].get('missions', len(reports)-1) != len(reports)-1:
        issues.add('declared mission count mismatch')
    def aggregate(items):
        return total(tuple(item[k] for k in FIELDS) for item in items)
    return dict(plan=record['plan'], holder=client, missions=len(reports)-1, lead=reports[0],
                delegated=aggregate(reports[1:]), total=aggregate(reports),
                legacy_samples=legacy, gaps=sorted(issues))


def record_for(root, plan=None):
    if plan and not KEY.fullmatch(plan):
        raise ValueError()
    path = root / 'local/supervisor' / (plan+'.closed.json' if plan else 'active.json')
    record = json.loads(private(path).read_text())
    if not KEY.fullmatch(record['plan']) or (plan and plan != record['plan']) or record['approval'] != 'GO':
        raise ValueError()
    return record


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--closed', help='Archived plan, requires --until')
    parser.add_argument('--until', help='Inclusive timestamp with UTC offset')
    args = parser.parse_args()
    if args.closed and not args.until:
        parser.error('Supply the archived measurement boundary.')
    record = record_for(ROOT, args.closed)
    report = collect(ROOT, record, record['review']['started'],
                     instant(args.until) if args.until else datetime.now().timestamp())
    print(json.dumps(report, sort_keys=True))


if __name__ == '__main__':
    try:
        main()
    except (OSError, KeyError, AttributeError, TypeError, ValueError):
        raise SystemExit('Usage unavailable. Check the plan, binding, dates and private counters.')
