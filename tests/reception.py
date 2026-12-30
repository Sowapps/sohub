# @author Florent HAZARD <f.hazard@sowapps.com>
"""Cross-adapter contract checks without a user, external account or terminal."""
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import time
import unittest
from unittest.mock import Mock, patch
import uuid

sys.path.insert(0, str(Path(__file__).resolve().parents[1]/'scripts/remote'))
from workstation import Workstation
from reception import classify, explain, Transfer, policy

CASES = json.loads(subprocess.check_output(['php','tests/reception-cases.php']))
DEFAULT = CASES['defaults']


class Reception(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.gateway = Mock()
        self.contact, self.instance, self.message = (str(uuid.uuid4()) for _ in range(3))
        self.config = dict(contact_point_id=self.contact, instance=self.instance, settings=DEFAULT.copy())
        self.gateway.refresh.return_value = dict(contact=self.contact, instance=self.instance,
            recipient=str(uuid.uuid4()), until=int(time.time())+600, features=['paired-author','images'])
        self.gateway.call.return_value = dict(result=dict(reception=self.config))
        self.reader = Workstation(self.root, self.gateway)
        self.addCleanup(self.reader.close)
        self.reader.refresh()
        self.event = dict(id=self.message, text='été 🌲', kind='message', in_reply_to=str(uuid.uuid4()))

    def test_decisions(self):
        for sample, kind in CASES['classifications'].items():
            self.assertEqual(classify(sample),kind)
        self.assertEqual(classify('~~~\na\n~~~\nwords\n~~~\nb\n~~~'),'text')
        for settings, expected in CASES['cases']:
            self.assertEqual(explain(settings, expected['kind'], expected['bytes']), expected)
        self.assertEqual(classify('~~~php\na();\n~~~'),'code')
        self.assertEqual(classify('Example:\n~~~php\na();\n~~~'),'text')
        self.assertEqual(explain(dict(DEFAULT, form_file='inline'),'form_file',65537)['mode'],'refuse')
        self.assertEqual(explain(DEFAULT,'image',20,images=False)['mode'],'refuse')
        self.assertEqual(explain(dict(DEFAULT, code='file'),'code',4096)['mode'],'file')

    def test_exact_policy(self):
        for change in (dict(instance=self.contact), dict(contact_point_id=self.instance),
                       dict(settings={'text':'auto'}), dict(settings=dict(DEFAULT,code_limit=True)),
                       dict(settings=dict(DEFAULT,code='future'))):
            with self.assertRaises(ValueError):
                policy(dict(reception=dict(self.config, **change)), self.contact, self.instance)
        with self.assertRaises(ValueError):
            self.reader._represent(self.event, False)
        self.config['settings'].update(text='reference')
        self.reader.call('deliveries.poll.v1',{})
        self.assertIn(self.message,self.reader._represent(self.event,False)['text'])
        self.assertEqual(self.reader._represent(self.event,True),self.event)
        self.config['instance'] = self.message
        with self.assertRaises(ValueError):
            self.reader._represent(self.event,True)
        self.assertIsNone(self.reader.settings)

    def test_paths_and_evidence(self):
        destination = self.root/'private'
        destination.mkdir(mode=0o700)
        setting = self.root/(self.contact+'.transfer')
        setting.write_text('private\n')
        setting.chmod(0o600)
        self.config['settings'].update(text_limit=3,text_large='file')
        self.assertRaises(ValueError, self.reader.reception, 'text', 4)
        self.reader.call('deliveries.poll.v1',{})
        self.assertEqual(self.reader.reception('code',4)['mode'],'file')
        self.assertFalse(list(destination.iterdir()))
        item = self.reader._represent(self.event,True)
        path = Path(item['text_file']['path'])
        self.assertIsNone(item['text'])
        self.assertEqual(item['in_reply_to'], self.event['in_reply_to'])
        self.assertEqual(path.parent,destination)
        self.assertEqual(path.read_bytes(), self.event['text'].encode())
        self.assertEqual(path.stat().st_mode & 0o777, 0o600)
        with patch('workstation.time.time',return_value=time.time()+601):
            self.reader.expire()
        self.assertFalse(path.exists())
        self.config['settings'].update(text_large='refuse')
        with self.assertRaises(ValueError):
            self.reader._represent(self.event,True)
        self.assertFalse(list(destination.iterdir()))
        self.assertFalse(self.reader.exchange.state.get('replies'))

    def test_private_transfer(self):
        temp = Transfer(self.root, b'contents','txt')
        path = Path(temp.name)
        path.unlink()
        path.write_text('replacement')
        temp.close()
        self.assertEqual(path.read_text(),'replacement')
        link = self.root/'link'
        link.symlink_to(self.root)
        with self.assertRaises(ValueError):
            Transfer(link, b'x', 'txt')
        folder = self.root/'public'
        folder.mkdir()
        folder.chmod(0o755)
        with self.assertRaises(ValueError):
            Transfer(folder,b'x','bin')
        self.assertFalse(list(folder.iterdir()))

if __name__ == '__main__':
    unittest.main()
