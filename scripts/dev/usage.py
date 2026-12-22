#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Read the current supervisor's usage counters. Never print conversation text."""
import json
import os
import sys
import uuid
from datetime import datetime
from pathlib import Path
from zoneinfo import ZoneInfo


def report():
    binding = Path(__file__).resolve().parents[2] / 'local/supervisor/thread'
    thread = str(uuid.UUID(binding.read_text().strip()))
    if os.getenv('CODEX_THREAD_ID', thread) != thread:
        raise ValueError('Different active session')
    home = Path(os.getenv('CODEX_HOME', Path.home() / '.codex'))
    session, = (home / 'sessions').rglob('*-' + thread + '.jsonl')
    last = baseline = start = end = turn = None
    samples = {}
    compactions = 0
    with session.open() as stream:
        for line in stream:
            if not line.endswith('\n'):
                continue
            row = json.loads(line)
            data = row.get('payload') or {}
            kind = data.get('type') if isinstance(data, dict) else None
            if row.get('type') == 'event_msg' and kind == 'task_started':
                if start and '--previous' in sys.argv:
                    previous = (start, end, baseline, last, samples, compactions)
                start, end, turn = row['timestamp'], None, data.get('turn_id')
                baseline, samples, compactions = last, {}, 0
            elif row.get('type') == 'event_msg' and kind == 'task_complete' and data.get('turn_id') == turn:
                end = row['timestamp']
            elif row.get('type') == 'compacted':
                compactions += 1
            elif row.get('type') == 'event_msg' and kind == 'token_count':
                totals = (data.get('info') or {}).get('total_token_usage')
                if totals:
                    last = totals
                rates = data.get('rate_limits') or {}
                for name in ('primary', 'secondary'):
                    meter = rates.get(name)
                    if meter and meter.get('used_percent') is not None:
                        key = (rates.get('limit_id'), meter.get('window_minutes'), meter.get('resets_at'))
                        samples.setdefault(key, []).append((row['timestamp'], meter['used_percent']))
    if '--previous' in sys.argv:
        start, end, baseline, last, samples, compactions = previous
    def paris(ts):
        return datetime.fromisoformat(ts.replace('Z', '+00:00')).astimezone(ZoneInfo('Europe/Paris'))
    print('Start', paris(start).isoformat(), 'Elapsed' if end else 'Running', paris(end)-paris(start) if end else '')
    print('Compactions', compactions)
    for name in ('input_tokens', 'cached_input_tokens', 'output_tokens', 'total_tokens'):
        delta = last[name]-baseline[name] if last and baseline and name in last and name in baseline else -1
        print(name, delta if delta >= 0 else 'unknown')
    if not samples:
        print('Shared quota unknown')
    for (limit, minutes, reset), readings in samples.items():
        first, final = readings[0], readings[-1]
        print('Shared usage', limit, minutes, 'min', first[1], '% at', paris(first[0]).time(),
              '→', final[1], '% at', paris(final[0]).time(),
              'change', round(final[1]-first[1], 2) if reset and len(readings) > 1 else 'unknown')


if __name__ == '__main__':
    try:
        if sys.argv[1:] not in ([], ['--previous']):
            raise ValueError()
        report()
    except (OSError, ValueError, TypeError, LookupError, AttributeError, UnboundLocalError):
        print('Usage unavailable. Check the private binding and local counters.', file=sys.stderr)
        sys.exit(1)
