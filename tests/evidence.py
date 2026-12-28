# @author Florent HAZARD <f.hazard@sowapps.com>
"""A release suite and a plan have different denominators."""
import contextlib
import hashlib
import io
import json
from pathlib import Path
import runpy
import tempfile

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
            gate['release_checks'](folder/'supervisor',record,head)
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
