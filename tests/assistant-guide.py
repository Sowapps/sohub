# @author Florent HAZARD <f.hazard@sowapps.com>
"""Read-only guide. No provider, workshop or active account required."""
import json
from pathlib import Path
import runpy
import tempfile
import unittest
from unittest.mock import patch

guide = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/assistant_guide.py'))
step = guide['step']
READY = dict(state='ready',reason='ready')
PERSONAL = dict(connection='MCP authenticated', peer='not selected',wake='not selected')
TOOLS = {'tools/list':dict(status=200, tools=5, personal=True, at=10)}


class Guide(unittest.TestCase):
    def test_wait_for_new_evidence(self):
        for reason,expected in [('authorization','budget'),('stale','unknown'),('credential','key'),
                                ('workspace','provider'),('bridge','offline')]:
            self.assertEqual(step(dict(state='offline',reason=reason),{},TOOLS),expected)
        account = dict(registered=True,grants=[dict(connection='withdrawn')])
        self.assertEqual(step(READY,account,TOOLS),'consent')
        account['grants'] = [PERSONAL,PERSONAL]
        self.assertEqual(step(READY,account,TOOLS),'setup')
        account['grants'] = [PERSONAL]
        self.assertEqual(step(READY,account,{}),'tools')
        self.assertEqual(step(READY,account,{**TOOLS,'authorization_code':dict(status=200,at=11)}),'tools')
        for rejected in [dict(status=401),dict(status=200,error=-1),dict(status=502)]:
            observed = {**TOOLS,'tools/call':dict(at=11,**rejected)}
            self.assertEqual(step(READY,account,observed),'blocked')
        self.assertEqual(step(READY,account,{'tools/list':dict(status=200,at=12,tools=0)}),'empty')

    def test_distinguish_receipt_answer_and_duplicate(self):
        for latest,stage in [('no incoming message','exchange'),('waiting for receipt','sent'),
                             ('receipt recorded','receipt'),('reply recorded','reply'),
                             ('multiple replies','blocked'),('expired','blocked')]:
            account = dict(registered=True,grants=[dict(PERSONAL,latest=latest)])
            self.assertEqual(step(READY,account,TOOLS),stage)
            account['grants'][0]['peer']='granted'
            self.assertEqual(step(READY,account,TOOLS),'blocked')

    def test_wake_rotation_and_catalogue(self):
        grant = dict(PERSONAL,latest='reply recorded')
        account = dict(registered=True,grants=[grant])
        for wake in ('subscribed','callback accepted','attempt pending'):
            grant['wake'] = wake
            self.assertEqual(step(READY,account,TOOLS),'reply')
        refreshed = {**TOOLS,'refresh_token':dict(status=200,at=11)}
        self.assertEqual(step(READY,account,refreshed),'tools')
        self.assertEqual(step(READY,account,{**refreshed,'tools/list':dict(status=200,personal=True,at=12)}),'reply')
        stable = {'tools/list':dict(status=200,stable=True,at=12)}
        self.assertEqual(step(READY,account,stable),'reply')
        grant['wake'] = 'expired'
        self.assertEqual(step(READY,account,TOOLS),'renew')
        grant['peer'] = 'granted'
        self.assertEqual(step(READY,account,stable),'renew')
        self.assertEqual(step(READY,account,TOOLS),'blocked')
        self.assertEqual(step(READY,account,{'tools/list':dict(status=200,with_peers=True,at=12)}),'renew')

    def test_private_status_has_no_identifiers_or_diagnostics(self):
        with tempfile.TemporaryDirectory() as folder:
            out = Path(folder)
            with patch.dict(guide['main'].__globals__, SHARE=out, current=lambda: 'unknown'):
                guide['main'](['install'])
                self.assertIn('data-view="live"',(out/'foxie-connexion.html').read_text())
                self.assertEqual(set(json.loads((out/'foxie-state.json').read_text())),{'stage','at'})


if __name__ == '__main__':
    unittest.main()
