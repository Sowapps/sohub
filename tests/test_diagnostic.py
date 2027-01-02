# @author Florent HAZARD <f.hazard@sowapps.com>
"""Bounded observation without a live runner or sleeping."""
from pathlib import Path
import runpy
import tempfile
import unittest
from unittest.mock import patch

tool = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/diagnostic.py'))


class Diagnostic(unittest.TestCase):
    def test_batch_and_drift(self):
        read = tool['excerpts']
        args = (Path('.'),'f'*40,['tests/a.py:1-1','tests/a.py:3-3'],256)
        with patch.dict(read.__globals__,git=lambda *a:b'20' if '-s' in a else b'a\nhidden\nb'):
            data = read(*args,None)
            self.assertNotIn('hidden',data)
            self.assertIn('3-3\nb',data)
            digest = data.splitlines()[0].split()[1]
            self.assertTrue(read(*args,digest).endswith(' unchanged'))
            self.assertEqual(read(*args,'stale'),data)
            self.assertRaises(ValueError,read,*args[:2],['tests/../local/key:1-3'],256,None)
            self.assertRaises(ValueError,read,*args[:2],['tests/a.py:1-4'],256,None)
        with patch.dict(read.__globals__,git=lambda *a:b'300' if '-s' in a else b'x'*300+b'\nb\nc'):
            self.assertRaises(ValueError,read,*args,None)

    def test_runner_and_deadline(self):
        head = 'f'*40
        name = head[:10]+'-supervisor-unit-aA123456'
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp).resolve()
            path = folder/(name+'.log')
            args = folder,head,name
            read = lambda: tool['status'](*args)
            wait = tool['wait']
            path.touch()
            self.assertEqual(wait(read,0)['state'],'pending')
            path.write_text(f'Start {head} supervisor-unit\nprivate\n')
            now = [0]
            self.assertEqual(wait(read,2,lambda:now[0],lambda n:now.__setitem__(0,now[0]+n))['state'],'timeout')
            with path.open('a') as f:
                f.write('End supervisor-unit 0s exit 0\n')
            self.assertEqual(read()['state'],'pending')
            with path.open('a') as f:
                f.write('x'*300)
            self.assertEqual(read()['state'],'pending')
            def finish(_):
                with path.open('a') as f:
                    f.write(f'\nComplete {name}\nEnd supervisor-unit 2s exit 143\n')
            self.assertEqual(wait(read,2,sleep=finish),dict(state='failed',code=143,seconds=2))
            path.write_text(path.read_text().replace('143','0'))
            self.assertEqual(read()['state'],'finished')
            self.assertRaises(ValueError,tool['status'],folder,head[:-1]+'1',name)
            self.assertRaises(ValueError,tool['status'],folder,head,'../'+name)


if __name__ == '__main__':
    unittest.main()
