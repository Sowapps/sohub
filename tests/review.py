# @author Florent HAZARD <f.hazard@sowapps.com>
from pathlib import Path
import runpy
import tempfile

review = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/review.py'))
issue = dict(impact="Device test pending", remedy="Open the app", owner="Tester", check="Chat visible")
assert review['blockers']({'blockers':[issue]}) == 1
for key in issue:
    try:
        review['blockers']({'blockers':[dict(issue, **{key:' '})]})
    except ValueError:
        continue
    raise AssertionError('Incomplete blocker accepted')
with tempfile.TemporaryDirectory() as work:
    folder=Path(work)
    head='a'*40
    for i,tail in enumerate(['End archive 6s exit 0','still running']):
        path=folder/(head[:10]+'-archive-'+str(i)+'.log')
        path.write_text(f'Start {head} archive\nprivate content\n{tail}\n')
    runs=review['outcomes'](folder,head)
    assert len(runs['archive'])==2
    runs['archive'].sort(key=lambda row:row[1] is None)
    warnings=' '.join(review['findings'](runs))
    assert 'repeated' in warnings and 'incomplete' in warnings and 'private' not in warnings
    assert not review['outcomes'](folder,head[:10]+'b'*30)
base=dict(seconds=10,mode='code',built=False,infrastructure_changed=False,ok=True)
latest=dict(base,seconds=22,built=True,infrastructure_changed=True,ok=False)
warnings=' '.join(review['compare']([base]*3+[latest]))
assert all(word in warnings for word in ('Unexpected','Unrelated','median','failed'))
assert 'median' not in ' '.join(review['compare']([base]*3+[dict(latest,mode='runtime')]))
print('Review alerts, retry evidence and comparable timings passed.')

assert list(review['baseline']({'browser':[(300,1),(50,0),(60,0),(None,None)]})) == [
    'browser median 55.0s (2 comparable successes).']
with tempfile.TemporaryDirectory() as work:
    import subprocess as sp
    def git(*args):
        return sp.check_output(['git','-c','user.name=Test','-c','user.email=test@example.org',*args],cwd=work)
    git('init','-q')
    for name in ['interface','release']:
        Path(work,name).write_text('first')
    git('add','.')
    git('commit','-qm','Baseline')
    Path(work,'release').write_text('second')
    git('commit','-qam','Release')
    Path(work,'interface').write_text('private')
    assert review['changes'](work,'HEAD~1','HEAD') == (['release'], ['interface'])
    folder=Path(work).resolve()
    row=dict(date='2026-12-26',origin='operator',source='private proof',scope='example',
             interpretation='illustration',supersedes='none',record='interface',check='release')
    assert 'unavailable' in review['decisions']({},folder)
    assert 'private' not in review['decisions']({'decisions':[row]},folder)
    for change in (dict(source=' '),dict(record='../outside'),dict(check='missing'),
                   dict(date='not a date'),dict(origin='approved by assumption')):
        try:
            review['decisions']({'decisions':[row|change]},folder)
        except ValueError as issue:
            assert 'private proof' not in str(issue)
        else:
            raise AssertionError('Invalid decision evidence accepted')
assert [review['release_action'](phase) for phase in ('release','close','suspend')] == ['publish','close','suspend']
print('Comparable successful tests and local change separation passed.')
