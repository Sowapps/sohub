# @author Florent HAZARD <f.hazard@sowapps.com>
from pathlib import Path
import runpy
import tempfile

review = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/review.py'))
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
