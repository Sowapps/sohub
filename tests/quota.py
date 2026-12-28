#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Provider replies and backup listings, from recorded shapes. No account, network or container is used."""
from pathlib import Path
import runpy

DEV = Path(__file__).resolve().parents[1]/'scripts/dev'
quota = runpy.run_path(str(DEV/'quota.py'))
backup = runpy.run_path(str(DEV/'backup.py'))


def refused(call, *errors):
    try:
        call()
    except errors or (ValueError, KeyError, TypeError):
        return
    raise AssertionError('Accepted an incomplete reply')


claude = quota['claude_reading']({
    'five_hour': {'utilization': 8, 'resets_at': '2026-12-25T11:50:00+00:00'},
    'seven_day': {'utilization': 50.5, 'resets_at': None}})
assert claude['provider'] == 'claude' and claude['resets'] is None
assert claude['windows'] == [dict(minutes=300, used=8, renews=1798199400), dict(minutes=10080, used=50.5, renews=None)]
codex = quota['codex_reading']({
    'rateLimits': {'primary': {'usedPercent': 100, 'windowDurationMins': 10080, 'resetsAt': 1798610781}, 'secondary': None},
    'rateLimitResetCredits': {'availableCount': 0}})
assert codex['windows'] == [dict(minutes=10080, used=100, renews=1798610781)] and codex['resets'] == 0
# No reset information is unknown, which differs from zero.
assert quota['codex_reading']({'rateLimits': {'primary': {'usedPercent': 1, 'windowDurationMins': 300}}})['resets'] is None
for broken in ({'five_hour': {'utilization': None}}, {'five_hour': {'utilization': 140}}, {}, {'seven_day': {'utilization': True}}):
    refused(lambda: quota['claude_reading'](broken))
for broken in ({'rateLimits': {}}, {'rateLimits': {'primary': {'usedPercent': 5}}}, {}):
    refused(lambda: quota['codex_reading'](broken))
print('Provider readings, unknown values and refusals passed.')

line = '%d; 0 %d TABLE DATA public %s sohub\n'
names = ['message', 'delivery', 'contact_point', 'access_context', 'device']
assert backup['tables'](''.join(line % (i, i, name) for i, name in enumerate(names))) == 5
refused(lambda: backup['tables'](''))
refused(lambda: backup['tables'](line % (1, 1, 'message')))
print('Backup listing and incomplete archive refusal passed.')
# Exercise the waiting process without spending provider quota or sleeping.
import time
for provider,reading in [('codex',codex),('claude',claude)]:
    now = int(time.time())
    busy = dict(reading,observed=now-4,windows=[dict(w,used=100) for w in reading['windows']])
    ready = dict(reading,observed=now,windows=[dict(w,used=20) for w in reading['windows']])
    ticks = []
    samples = iter([busy,dict(ready,windows=[]),busy,ready])
    wait = quota['wait_once']
    assert wait(None,provider,'TEST',lambda:next(samples),active=lambda *_:'bound',sleep=ticks.append)=='renewed'
    assert ticks == [60]*3
    for phase in (['bound','closed'], ['bound','bound','changed']):
        stages = iter(phase)
        samples = iter([busy,ready])
        refused(lambda:wait(None,provider,'TEST',lambda:next(samples),active=lambda *_:next(stages),sleep=lambda _:None))
print('Both providers, missing sample, one continuation and closure before renewal passed.')
from unittest.mock import patch, Mock
import json
review = runpy.run_path(str(DEV/'claude.py'))['review_call']
error = Mock(stdout=json.dumps(dict(is_error=True,error='rate_limit',usage=dict(input_tokens=2))))
success = Mock(stdout=json.dumps(dict(usage=dict(input_tokens=3))))
with patch('subprocess.run',side_effect=[error,success]) as invoke:
    result,payload = review(['stub'],'brief',DEV,lambda:'renewed')
    assert result is success and invoke.call_count==2 and payload['usage']['input_tokens']==5
for callback in [None, lambda:'ready', lambda:'renewed']:
    with patch('subprocess.run',return_value=error) as invoke:
        result,payload=review(['stub'],'brief',DEV,callback)
        assert invoke.call_count==(2 if callback and callback()=='renewed' else 1)
print('Bounded read-only retry, no proof and non-replayable assignments passed.')
