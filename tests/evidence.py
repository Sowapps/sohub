# @author Florent HAZARD <f.hazard@sowapps.com>
"""A release suite and a plan have different denominators."""
import contextlib
import hashlib
import io
import json
from pathlib import Path
import runpy
import os
import subprocess
import tempfile

checks = Path(__file__).resolve().parents[1]/'scripts/dev/checks.sh'
for count in ('1440','0','-1','1x'):
    refusal = subprocess.run(['bash',checks,'endurance'],capture_output=True,env=dict(os.environ,
        SOHUB_ENDURANCE=count,SOHUB_EXTENDED_RUN='0'))
    assert refusal.returncode == 2 and not refusal.stdout
    assert (b'Extended exercise' if count == '1440' else b'Invalid endurance') in refusal.stderr
gate = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/evidence.py'))
with tempfile.TemporaryDirectory() as work:
    folder = Path(work).resolve()
    head = 'a'*40
    def save(name, value):
        raw = json.dumps(value).encode()
        (folder/name).write_bytes(raw)
        (folder/name).chmod(0o600)
        return hashlib.sha256(raw).hexdigest()

    lot = dict(name='Form', result='Card and file', duration='5 min')
    scope = dict(go='operator decision', source='proposal', card=dict(lots=[lot]),
                 criteria=[dict(cards='Selectable cards', pdf='Preview PDF')])
    record = dict(plan='Demo', baseline=save('Demo.scope.json', scope),
                  review=dict(started=1, checks={str(i): 1 for i in range(13)}))
    case = dict(success='Selected', refusal='Invalid option refused', source='test', passed=True)
    file = 'proof.json'
    proof = dict(revision=head, cases=dict(cards=case, pdf=dict(case, success='Preview', refusal='Missing')))
    passed = dict(at=2, status='passed', id='cards', file=file, digest=save(file, proof), revision=head)
    first = dict(at=1, status='start', lot=1)
    last = dict(at=4, status='finish', lot=1)
    second = dict(passed, at=3, id='pdf')
    blocked = dict(at=3, id='pdf', status='blocked', owner='test', impact='unknown',
                   remedy='observe', check='opens')
    events = folder/'Demo.events.jsonl'
    def run(rows, phase='close'):
        events.write_text(''.join(json.dumps(row)+'\n' for row in rows))
        events.chmod(0o600)
        with contextlib.redirect_stdout(io.StringIO()):
            return gate['assess'](folder,record,head,phase,now=5)
    brief = run([first, passed, blocked], 'brief')
    assert brief['active']==[1] and brief['blocked']==['pdf'] and brief['passed']==['cards']
    assert run([first, passed, second], 'brief')['events_digest'] != brief['events_digest']
    def denied(rows, phase='close'):
        try:
            run(rows, phase)
        except (ValueError, KeyError):
            return
        raise AssertionError('Incomplete evidence allowed')

    complete = [first,passed,second,last]
    assert run(complete)
    old = [first,dict(passed,revision='b'*40),dict(second,revision='b'*40),last]
    denied(old)
    assert run(old+[dict(first,at=4,status='reopen'),dict(passed,at=5),dict(second,at=5),dict(last,at=5)])
    checks = folder/'checks'
    checks.mkdir()
    receipt = dict(revision=head, mode='release', failed=[], checks={'example':2})
    record['review'].update(checks=receipt['checks'],matrix='checks/sample.json',
                            matrix_digest=save('checks/sample.json',receipt))
    log = checks/(head[:10]+'-example-run.log')
    for outcome in ('0','1',None):
        log.write_text(f'Start {head} example\n'+(f'End example 2s exit {outcome}\n' if outcome else ''))
        try:
            gate['matrix_receipt'](folder/'supervisor',record,head)
            assert outcome == '0'
        except ValueError:
            assert outcome != '0'
    denied([first,passed,last])
    denied([first,passed,passed,last])
    denied([first,passed,dict(second, revision='b'*40),last])
    denied([first,passed,dict(second,at=6),last])
    denied(complete+[blocked])
    partial = [first,passed,blocked,last]
    denied(partial)
    denied(partial,'publish')
    record['review']['delivery'] = 'partial'
    assert not run(partial,'publish')
    assert not run(partial,'suspend')
    denied(partial)
    denied([first,passed,last],'publish')
    altered = dict(proof, cases=dict(cards=case, pdf=dict(case,refusal='')))
    changed = save(file,altered)
    denied(complete)
    denied([first,dict(passed,digest=changed),dict(second,digest=changed),last])
    save(file,proof)
    save('Demo.scope.json',dict(scope,criteria=[dict(cards='Selectable cards')]))
    denied([first,passed,last])
print('Acceptance baseline, 13 green suites with missing coverage, stale cases and partial delivery checked.')

# All time here is fixture time. Production always samples the clock under the lock.
with tempfile.TemporaryDirectory() as work:
    folder = Path(work).resolve()
    cfg = dict(minutes=1,delivery=3,opening=4)
    scope = dict(go='approval',source='card',card=dict(lots=[lot]*4), minimum=cfg,
                 criteria=[{key:key} for key in ('one','two','release','assess')])
    record = dict(plan='Timed',baseline=save('Timed.scope.json',scope),review=dict(started=1))
    events = folder/'Timed.events.jsonl'
    file = 'r.json'
    digest = save(file,dict(revision=head,cases={k:case for group in scope['criteria'] for k in group}))

    def test(rows, now=120, phase='close', denied=False):
        events.write_text(''.join(json.dumps(row)+'\n' for row in rows))
        events.chmod(0o600)
        status = io.StringIO()
        try:
            with contextlib.redirect_stdout(status):
                result = gate['assess'](folder,record,head,phase,now=now)
        except (ValueError, KeyError):
            if denied:
                return
            raise
        assert not denied, rows
        if phase == 'close':
            assert result
        return status.getvalue()

    def batch(number, start, end):
        key, = scope['criteria'][number-1]
        return [dict(lot=number,status='start',at=start),
                dict(passed,id=key,at=end,file=file,digest=digest),
                dict(lot=number,status='finish',at=end)]

    one = batch(1,1,61)
    two = batch(2,61,72)
    delivery = batch(3,62,70)
    opening = batch(4,71,79)
    waived = dict(status='waive-opening',at=71,source='operator reply id')
    # A resumed delivery cannot pass control to opening on a refusal.
    record['baseline'] = save('Timed.scope.json', dict(scope, dependencies=[], resumption={}))
    refused = one + delivery[:1] + [dict(blocked, at=64, id='release')]
    test(refused, phase='work')
    test(refused + delivery[2:], phase='work', denied=True)
    test(refused + opening, phase='work', denied=True)
    test(refused + [dict(delivery[1], revision='b'*40)] + delivery[2:], phase='work', denied=True)
    test(refused + delivery[1:] + opening)
    record['baseline'] = save('Timed.scope.json', scope)

    # The next lot cannot slip in at the threshold, even across a restart.
    assert 'active 1' in test(one[:1],now=72,phase='work')
    assert 'next 3' in test(one,now=61,phase='work')
    test(one+two,phase='work',denied=True)
    test(one[:1]+batch(2,30,40),phase='work',denied=True)
    test(one+opening,phase='work',denied=True)
    test(one,phase='publish',denied=True)
    test(one+delivery,denied=True)
    test(one+delivery,phase='suspend',denied=True)
    test(one+delivery,phase='publish')
    test(one+delivery+[dict(waived,source=' ')],denied=True)
    test(one+[waived],denied=True)
    test(one+delivery+[waived]+opening,denied=True)
    assert 'opening waived' in test(one+delivery+[waived])
    incomplete = [one[0],dict(blocked,at=53,id='one'),one[2]] + delivery
    test(incomplete,phase='publish',denied=True)
    record['review']['delivery'] = 'partial'
    assert 'incomplete' in test(incomplete,phase='publish')
    test(incomplete,phase='suspend',denied=True)
    assert 'incomplete' in test(incomplete+opening,phase='suspend')
    test(incomplete+opening,denied=True)
    # A missing receipt is not a recorded blocker, even for partial delivery.
    test(one+delivery[:1],phase='publish',denied=True)
    record['review'].pop('delivery')
    summary = test(one+delivery+opening)
    assert 'Acceptance 3/3' in summary and 'Lot 2: carried forward' in summary
    start_early = batch(1,1,59)
    test(start_early+batch(3,60,61),phase='work',denied=True)
    assert 'next 2' in test(start_early,now=60.99,phase='work')
    done = start_early+batch(2,60.99,73)+batch(3,75,82)+batch(4,82,92)
    assert 'Acceptance 4/4' in test(done)
    assert 'Lot 2: carried forward' in test(batch(1,30,80)+batch(3,81,82)+batch(4,83,84))
    # Scope exhausted early. No simulated idle, duplicated work or extra authority.
    test(batch(1,1,2)+batch(2,2,3)+batch(3,3,4)+batch(4,4,5))
    # The last release rechecks prior evidence without opening two lots.
    old = one.copy()
    old[1] = dict(old[1],revision='b'*40)
    test(old+delivery+opening,denied=True)
    test(old+delivery[:1]+[dict(one[1],at=63)]+delivery[1:]+opening)
    test(one+delivery+[dict(opening[0],status='reopen')],denied=True)
    test(one+delivery+[opening[0],dict(one[1],at=71)]+opening[1:],denied=True)
    test(one+delivery[:1]+[dict(two[1],at=65)],phase='work',denied=True)
    test(one+delivery+opening,now=74,denied=True)
    for window in (dict(cfg,minutes=0),dict(cfg,opening=3),dict(cfg,delivery=2),dict(cfg,minutes=True)):
        record['baseline'] = save('Timed.scope.json',dict(scope,minimum=window))
        test(one,phase='work',denied=True)
    record['baseline'] = save('Timed.scope.json',scope)
    test(one,phase='work')
    original = events.read_bytes()
    try:
        gate['append'](folder,record,two[0].copy(),head)
        raise AssertionError('Unexpected start')
    except ValueError:
        assert original == events.read_bytes()
    gate['append'](folder,record,delivery[0].copy(),head)
    assert events.read_bytes().startswith(original)
    print('Minimum clock, restart, delivery, opening, waiver and carry-over passed.')

    # A supervisor may mark the penultimate lot as delivery for an untimed plan.
    # This never permits omitting earlier work or closing before final analysis.
    record['baseline'] = save('Timed.scope.json',{k:v for k,v in scope.items() if k!='minimum'})
    regular = batch(1,1,2)+batch(2,2,3)
    ship = [dict(delivery[0],status='delivery'),delivery[1]]
    test(one+ship,phase='publish',denied=True)
    record['review'].pop('delivery',None)
    test(regular+ship,phase='publish',denied=True)
    record['review']['delivery']='partial'
    test(regular+ship,phase='publish')
    test(regular+ship+opening,phase='work',denied=True)
    test(regular+ship+delivery[2:],denied=True)
    completed = regular+ship+[dict(one[1],at=70)]+delivery[2:]+opening
    pending = regular+ship+[dict(blocked,at=70,id='one')]+delivery[2:]
    test(pending, phase='suspend', denied=True)
    assert 'incomplete' in test(pending+opening, phase='suspend')
    for phase in ('close','publish','deploy'):
        test(pending+opening, phase=phase, denied=True)
    test(completed,phase='close')
    test(completed,phase='publish',denied=True)
    test(completed,phase='deploy',denied=True)
    test(regular+ship+delivery[2:]+opening+[dict(one[1],at=80)],denied=True)
print('Untimed delivery requires every regular lot and preserves the final opening review.')

# A second decision carries cost and scope, never an old grant or a green receipt.
from uuid import uuid4

resume = runpy.run_path(str(Path(gate['__file__']).with_name('resumption.py')))
contact = str(uuid4())
def approved(version):
    source, answer = str(uuid4()), str(uuid4())
    card = dict(key='Sample', version=version)
    go = dict(id=answer, in_reply_to=source, answers=[dict(id='decision', values=['GO'])])
    return dict(card=card, source=source, go=answer, criteria=[dict(ship='delivery'), {}],
                approval_receipt=dict(card=dict(plan=card, contact=contact),
                                      receipt='Accepted by SoHub: '+source,
                                      go=dict(id=answer, messages=[go], pages=1)))

prior, fresh = approved(1), approved(2)
old = dict(plan='Sample', scope=['edit'], approval='GO', holder='codex', version='r1',
           baseline='old', base=head, review=dict(started=1))
new = dict(old, plan='Sample-V2', baseline='new', evidence=fresh['go'], review=dict(started=5))
clock = dict(scope=['old', 1], running={}, development=2, spent=1, runs=[dict(result='interrupted')])
failure = [dict(id='ship', status='blocked', at=4)]
carried = resume['amendment'](prior, fresh, old, new, failure, clock)
assert carried == dict(clock, scope=['new', 5], carried={'lead': 2}) and clock['scope'] == ['old', 1]
for decision, record, history, budget in (
        (prior, new, failure, clock),
        (fresh, dict(new, scope=['edit', 'deploy']), failure, clock),
        (fresh, dict(new, holder='other'), failure, clock),
        (fresh, dict(new, tags={'test': head}), failure, clock),
        (fresh, new, failure + [dict(id='ship', status='passed', at=4)], clock),
        (fresh, new, failure, dict(clock, running={'active': 1})),
        (dict(fresh, source=str(uuid4())), new, failure, clock)):
    try:
        resume['amendment'](prior, decision, old, record, history, budget)
        raise AssertionError('Invalid resumption')
    except ValueError:
        pass
tagged = dict(old, scope=['edit', 'tag'], tags={'test': head})
for replacement in ({'test': 'b'*40}, {'other': head}):
    try:
        resume['amendment'](prior, fresh, tagged, dict(new, scope=tagged['scope'], tags=replacement),
                            failure, clock)
        raise AssertionError('Changed tag authority')
    except ValueError:
        pass
print('Delivery continuation preserves charged work, rejects replay and refuses broader rights.')

# The receipt can name a prior success only while its exact log remains current
# in both checkouts. An ordinary later success cannot silently replace it.
with tempfile.TemporaryDirectory() as work:
    folder = Path(work).resolve()
    primary = folder/'checks'
    checks = folder/'plan/work/local/checks'
    primary.mkdir()
    checks.mkdir(parents=True)
    review = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/review.py'))
    durations = dict.fromkeys([*review['SHARES'], 'endurance'], 2)
    suite = 'archive-core'
    context = 'b'*64
    for key in durations:
        log = checks/f'{head[:10]}-{key}-x.log'
        log.write_text(f'Start {head} {key}\nEnd {key} 2s exit 0\n')
        log.chmod(0o600)
    log = checks/f'{head[:10]}-{suite}-x.log'
    stamp = gate['suite_stamp'](log,head,suite,context)[1]
    witness = log.with_suffix('.proof')
    witness.write_text(stamp)
    witness.chmod(0o600)
    receipt = dict(revision=head, mode='release', failed=[], checks=durations, selected=list(durations),
                   retried=[], context=context, reused={suite:stamp})

    def accepts(**changes):
        data = dict(receipt,**changes)
        name = 'plan/work/local/checks/receipt.json'
        record = dict(review=dict(matrix=name, matrix_digest=save(name,data), checks=data['checks']))
        try:
            gate['matrix_receipt'](folder/'supervisor',record,head)
            return True
        except (ValueError, KeyError, OSError):
            return False

    assert accepts()
    for change in (dict(mode='stable'), dict(retried=[suite]), dict(checks={suite:2}),
                   dict(reused={'other':stamp}), dict(selected=[*durations, 'restore']),
                   dict(checks=dict(durations, **{suite:3})),
                   dict(context='d'*64), dict(reused={suite:'0'*64})):
        assert not accepts(**change)
    witness.write_text('broken')
    assert not accepts()
    witness.write_text(stamp)
    assert accepts()
    for target in (checks, primary):
        for ending in ('', f'End {suite} 2s exit 1\n', f'End {suite} 2s exit 0\n'):
            with tempfile.NamedTemporaryFile(dir=target, prefix=f'{head[:10]}-{suite}-', suffix='.log') as later:
                later.write(f'Start {head} {suite}\n{ending}'.encode())
                later.flush()
                assert not accepts()
        with tempfile.NamedTemporaryFile(dir=target, prefix=f'{head[:10]}-{suite}-', suffix='.attempt'):
            assert not accepts()
    assert accepts()
    log.write_text(f'Start {head} {suite}\nchanged\nEnd {suite} 2s exit 0\n')
    assert not accepts()
print('Bound release logs, later runs and interrupted attempts in both checkouts passed.')
