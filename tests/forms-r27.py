#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise the API, terminal, workstation and direct channel declarations without a live link."""
import json
from pathlib import Path
import runpy
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]
TOOLS = ROOT / 'scripts'
TERMINAL = runpy.run_path(str(TOOLS / 'dev/sohub-mcp.py'))
CLI = runpy.run_path(str(TOOLS / 'dev/agent.py'))['EXCHANGE']
CHANNEL = runpy.run_path(str(TOOLS / 'remote/claude-channel.py'))
VECTORS = json.loads(subprocess.check_output(['php', str(ROOT / 'tests/forms-r27.php'), '--vectors']))


def normalize(schema):
    if isinstance(schema, list):
        return [normalize(item) for item in schema]
    if not isinstance(schema, dict):
        return schema
    result = {key: normalize(value) for key, value in schema.items() if key != 'description'}
    if 'enum' in result:
        result.setdefault('type', 'string')
    return result


class FormClients(unittest.TestCase):
    def test_declarations(self):
        release = subprocess.check_output(['php', str(ROOT/'scripts/link.php'), '--version'], text=True).strip()
        self.assertIn("'version': '"+release.removeprefix('v')+"'", (TOOLS/'remote/claude-channel.py').read_text())
        official = normalize(VECTORS['schema'])
        # Plans have their own operation on both agent clients.
        fields = official['items']['properties']
        fields.pop('plan')
        fields['action']['properties']['key']['pattern'] = CLI['ACTION_KEY']
        fields['options']['uniqueItems'] = True
        self.assertEqual(normalize(CLI['FORM']), official)
        self.assertEqual(TERMINAL['TOOLS']['sohub_question']['schema']['properties']['form'], CLI['FORM'])
        self.assertEqual(CHANNEL['TOOLS']['sohub_question'][2]['properties']['form'], CLI['FORM'])

    def test_build(self):
        for form in VECTORS['valid']:
            with self.subTest(first=form[0]['id']):
                args = dict(contact='contact', request='request', expires_at='expiry', message='Example', form=form)
                argv, body = TERMINAL['question'](args)
                self.assertEqual(argv, ['question', 'contact', 'request', 'expiry'])
                self.assertEqual(json.loads(body), dict(text='Example', form=form))
                self.assertEqual(CLI['questions'](form), form)
                self.assertTrue(CHANNEL['valid'](CHANNEL['FORM'], form))
                self.assertEqual(CLI['content']('question', dict(message='Example', form=form, reply='parent')),
                                 dict(type='text', version=1, text='Example', form=form, parts=['interaction'], caption=True))

    def test_refusals(self):
        for case, form in VECTORS['invalid'].items():
            with self.subTest(case=case):
                with self.assertRaises(ValueError):
                    TERMINAL['question'](dict(form=form))
                with self.assertRaises(ValueError):
                    CLI['questions'](form)
                self.assertFalse(CHANNEL['valid'](CHANNEL['FORM'], form))


if __name__ == '__main__':
    unittest.main()
