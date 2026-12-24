# @author Florent HAZARD <f.hazard@sowapps.com>
from pathlib import Path
import sys
import tempfile

root = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(root / 'scripts/dev'))
from criteria import index, evaluate, REGISTERS

rows = index(root)
with tempfile.TemporaryDirectory() as work:
    place = Path(work)
    docs = place / 'docs/governance'
    docs.mkdir(parents=True)
    for name in REGISTERS:
        (docs / (name+'.md')).write_text(f'- [x] `sample.{name.replace("1","one").replace("2","two")}` Case\n')
    (place / 'tests').mkdir()
    (place / 'tests/test.py').touch()
    line = '| sample.{} | Open a conversation | The correct history appears | test.py | archive android |\n'
    baseline = ''.join(line.format(k) for k in ('vone', 'vtwo', 'refinements'))
    cases = docs / 'acceptance.md'
    cases.write_text(baseline)
    valid = index(place)
    assert not evaluate(valid, {'archive': [(10, 0)]})
    assert valid['sample.vone']['open'] == ['android']
    assert len(evaluate(valid, {'archive': [(10, 0), (None, None)]})) == 3
    assert len(evaluate(valid, {'archive': [(10, 1)]})) == 3
    for invalid in [baseline+line.format('vone'), baseline.replace('The correct history appears',''),
                    baseline.replace('test.py','test.py absent.py'), baseline.split('\n',1)[1]]:
        cases.write_text(invalid)
        try:
            index(place)
        except ValueError:
            continue
        raise AssertionError('Invalid acceptance record accepted')
print('Acceptance mapping and stale result refusal passed.')
