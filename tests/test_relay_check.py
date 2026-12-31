# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check the relay diagnostic with isolated fixtures. No tmux, Docker, network or real client is used."""
import contextlib
import io
import json
import os
from pathlib import Path
import runpy
import socket
import tempfile
import time
import unittest
import uuid
from unittest.mock import Mock, patch

source = Path(__file__).resolve().parents[1]
check = runpy.run_path(str(source / 'scripts/dev/relay-check.py'))
inspect, main = check['inspect'], check['main']
own = inspect.__globals__
G = check['G']
RELAY, OWNER = 100, 200


class RelayCheckTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory(prefix='rc-', dir='/tmp')
        self.addCleanup(temporary.cleanup)
        root = self.root = Path(temporary.name).resolve()
        private = root / 'forge'
        self.directory = private / 'links/alpha'
        self.ledger = self.directory / 'ledger'
        for folder in (private, private / 'links', self.directory, self.ledger):
            folder.mkdir(mode=0o700)
        for folder in ('scripts/dev', 'src/Link', 'src/Protocol', 'proc/%d' % OWNER):
            (root / folder).mkdir(parents=True)
        for name in ('scripts/link.php', 'src/Link/A.php', 'src/Protocol/B.php', 'scripts/dev/links.py',
                     'scripts/dev/driver.py'):
            self.file(root / name, 'x')
        binary = root / 'codex'
        self.file(binary, '#!/bin/sh\n', 0o755)
        log = root / ('rollout-2030-%s.jsonl' % uuid.uuid4())
        self.file(log, '{}\n')
        self.listen(root / 'pane.s')
        self.publisher = self.listen(self.ledger / ('%s.sock' % uuid.uuid4()))
        self.cfg = dict(client='codex', binary=str(binary), socket=str(root / 'pane.s'), pane='%1', log=str(log),
                        actor=str(uuid.uuid4()), org=str(uuid.uuid4()), label='Private label',
                        until=int(time.time()) + 3600, server='forge', project='sohub')
        self.configure()
        self.file(self.directory / 'link.log', 'Session registered.\n')
        self.command(b'_serve', b'alpha')
        self.active = Mock(return_value=True)
        self.identity = Mock(return_value=('pinned',))
        self.relay = Mock(return_value=RELAY)
        self.started = {RELAY: 2000, OWNER: 2000}
        for item in (patch.dict(G, ROOT=root, PRIVATE=private, BASE=private / 'links', MAIN=private / 'link.conf',
                                active=self.active, identity=self.identity, relay=self.relay,
                                proc=lambda pid: ['1', '(php)', 'S', str(OWNER)],
                                relay_age=lambda pid: self.started[pid]),
                     patch.dict(own, PROC=root / 'proc', RUNTIME=root / 'run')):
            item.start()
            self.addCleanup(item.stop)

    def file(self, path, content, perm=0o600):
        path.write_text(content)
        path.chmod(perm)
        os.utime(path, (1000, 1000))

    def listen(self, path):
        endpoint = socket.socket(socket.AF_UNIX)
        self.addCleanup(endpoint.close)
        endpoint.bind(str(path))
        endpoint.listen()
        return endpoint

    def configure(self, **changes):
        self.file(self.directory / 'config.json', json.dumps(dict(self.cfg, **changes)))

    def command(self, mode, name):
        script = os.fsencode(self.root / 'scripts/dev/links.py')
        (self.root / 'proc' / str(OWNER) / 'cmdline').write_bytes(
            b'\0'.join([b'python3', b'-IB', script, mode, name, b'']))

    def refused(self, code):
        report = inspect('alpha')
        self.assertFalse(report['ready_for_reload'])
        self.assertIn(code, report['reasons'])
        return report

    def snapshot(self):
        return {str(path): (path.lstat().st_mtime_ns, path.lstat().st_mode) for path in self.root.rglob('*')}

    def output(self, args):
        out, err = io.StringIO(), io.StringIO()
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(err):
            code = main(args)
        return code, out.getvalue(), err.getvalue()

    def test_batch_keeps_denials_and_never_acts(self):
        before = self.snapshot()
        with patch('os.kill') as kill:
            code, out, _ = self.output(['--batch','alpha','missing','--json'])
        self.assertEqual(code,1)
        self.assertEqual([row['ready_for_reload'] for row in json.loads(out)],[True,False])
        self.assertEqual(self.snapshot(),before)
        kill.assert_not_called()
        for args in ([],['alpha','alpha'],['alpha','../other'],['alpha','--force'],list('abcdefghijklm')):
            self.assertEqual(self.output(['--batch',*args])[0],2)

    def test_ready_without_changes_or_signals(self):
        before = self.snapshot()
        with patch('os.kill') as kill:
            report = inspect('alpha')
        kill.assert_not_called()
        self.assertEqual(before, self.snapshot())
        self.assertEqual([], report['reasons'])
        self.assertTrue(report['ready_for_reload'])
        self.assertEqual('healthy', report['health'])
        self.assertFalse(report['relay']['outdated'])
        self.assertFalse(report['pairing']['recovery_frame'])
        self.assertEqual('idle', report['submissions'])

    def test_probe_events_are_diagnostic_only(self):
        log = self.directory/'link.log'
        self.file(log, 'Session registered.\nLocal binding probe unavailable.\nLocal supervisor probe recovered.\n'
                       'Local binding probe recovered.\nLocal binding probe private.\n')
        report = inspect('alpha')
        self.assertEqual('recovered', report['last_binding_event'])
        self.assertEqual('recovered', report['last_supervisor_event'])
        self.assertNotIn('private', check['text'](report))
        self.assertTrue(report['ready_for_reload'])
        self.file(log, 'Local binding probe changed.\nUnable to verify target after three checks.\n')
        self.assertEqual('changed', inspect('alpha')['last_binding_event'])
        self.assertEqual('unavailable', inspect('alpha')['last_supervisor_event'])
        log.chmod(0o644)
        self.assertIsNone(inspect('alpha')['last_binding_event'])

    def test_renderer_transition_never_echoes_a_path_or_frame(self):
        log = self.directory/'link.log'
        self.file(log, 'Session registered.\nTerminal renderer timeout retry=2\nTerminal renderer private retry=5\n')
        issue = inspect('alpha')
        self.assertEqual('timeout', issue['last_renderer_event'])
        self.assertNotIn('private', check['text'](issue))
        self.assertTrue(issue['ready_for_reload'])
        self.file(log, 'Terminal renderer timeout retry=2\nTerminal renderer ready retry=0\n')
        self.assertEqual('ready', inspect('alpha')['last_renderer_event'])
        log.chmod(0o644)
        self.assertIsNone(inspect('alpha')['last_renderer_event'])

    def test_outdated_relay_stays_reloadable(self):
        os.utime(self.root / 'src/Link/A.php', (3000, 3000))
        report = inspect('alpha')
        self.assertTrue(report['relay']['outdated'])
        self.assertTrue(report['ready_for_reload'])

    def test_output_holds_no_private_value(self):
        for args in (['alpha'], ['alpha', '--json']):
            code, out, err = self.output(args)
            self.assertEqual((0, ''), (code, err))
            for value in (str(self.root), self.cfg['actor'], self.cfg['org'], self.cfg['label'],
                          Path(self.cfg['log']).stem, self.publisher.getsockname()):
                self.assertNotIn(value, out)
        self.assertEqual('alpha', json.loads(out)['profile'])

    def test_wrong_command_is_not_echoed(self):
        for args in ([], ['Private/Name'], ['alpha', 'beta'], ['alpha', '--json', '--json'], ['--force']):
            code, out, err = self.output(args)
            self.assertEqual((2, '', check['USAGE'] + '\n'), (code, out, err))

    def test_unknown_profile(self):
        code, out, _ = self.output(['missing', '--json'])
        self.assertEqual(1, code)
        self.assertEqual(['profile_unreadable'], json.loads(out)['reasons'])

    def test_stopped_controller(self):
        self.active.return_value = False
        self.assertEqual('stopped', self.refused('not_registered')['health'])

    def test_unknown_controller(self):
        self.active.side_effect = OSError('/private/path')
        self.assertEqual('unknown', self.refused('controller_unknown')['health'])

    def test_waiting_for_approval(self):
        self.file(self.directory / 'link.log', 'Waiting for device approval.\n')
        self.refused('not_registered')

    def test_replaced_client(self):
        self.identity.side_effect = ValueError('Unexpected client')
        self.assertEqual('degraded', self.refused('client_unverified')['health'])

    def test_close_deadline(self):
        self.configure(until=int(time.time()) + 100)
        self.refused('deadline_too_close')

    def test_missing_relay(self):
        self.relay.side_effect = ValueError('Expected one relay')
        report = self.refused('relay_not_unique_or_missing')
        self.assertIn('supervisor_unverified', report['reasons'])

    def test_relay_replaced_during_check(self):
        self.relay.side_effect = [RELAY, RELAY + 1]
        self.refused('relay_changed_during_check')

    def test_foreign_supervisor(self):
        self.command(b'_serve', b'other')
        self.refused('supervisor_unverified')

    def test_verified_renewal_and_missing_recovery(self):
        stamp = int(time.time()) - 30
        self.configure(until=stamp + 86400)
        os.utime(self.directory / 'config.json', (stamp, stamp))
        os.utime(self.root / 'scripts/dev/driver.py', (3000, 3000))
        child = self.root / 'proc' / str(RELAY)
        parent = self.root / 'proc' / str(OWNER)
        for folder in (child, parent):
            (folder/'fd').mkdir(parents=True)
        for number in ('3', '4', '5'):
            handle = child/'fd'/number
            if number == '3':
                handle.touch()
            else:
                os.mkfifo(handle)
            os.link(handle, parent/'fd'/number)
        (child/'environ').write_bytes(b'SOHUB_TURNS_FD=3\0SOHUB_LEASE_FD=4\0SOHUB_RECOVERY_FD=5\0'
                                      b'SOHUB_SESSION_SERVER=forge\0SOHUB_SESSION_PROJECT=sohub\0')
        expires = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(stamp + 86400 - 28800))
        args = ['php','scripts/link.php',*[self.cfg[k] for k in ('client','binary','socket','pane','log')],
                str(self.ledger), self.cfg['label'], expires]
        (child/'cmdline').write_text('\0'.join(args))
        self.assertTrue(inspect('alpha')['ready_for_reload'])
        (child/'cmdline').write_text('\0'.join(args).replace('%1','%2'))
        self.refused('profile_written_after_supervisor_start')
        (child/'cmdline').write_text('\0'.join(args))
        (parent/'fd'/'5').unlink()
        self.refused('supervisor_outdated')

    def test_outdated_supervisor(self):
        os.utime(self.root / 'scripts/dev/driver.py', (3000, 3000))
        self.refused('supervisor_outdated')

    def test_profile_written_after_supervisor(self):
        os.utime(self.directory / 'config.json', (3000, 3000))
        self.refused('profile_written_after_supervisor_start')

    def test_reload_refuses_incompatible_handover_before_signal(self):
        result = Mock(return_value={'ready_for_reload':False})
        with patch.object(G['sp'], 'run'), patch.object(G['os'], 'pidfd_open', return_value=9), \
                patch.object(G['os'], 'close') as close, patch.object(G['signal'], 'pidfd_send_signal') as send, \
                patch.object(G['runpy'], 'run_path', return_value={'inspect':result}):
            with self.assertRaisesRegex(ValueError, 'Reload refused'):
                G['reload']('alpha')
            send.assert_not_called()
            close.assert_called_once_with(9)
            result.assert_called_once_with('alpha')

    def test_reload_refuses_wrong_owner_before_signal(self):
        result = Mock(return_value={'ready_for_reload':True})
        with patch.object(G['sp'], 'run'), patch.object(G['os'], 'pidfd_open', return_value=9), \
                patch.object(G['os'], 'close'), patch.object(G['signal'], 'pidfd_send_signal') as send, \
                patch.object(G['runpy'], 'run_path', return_value={'inspect':result}), \
                patch.dict(G, resume=Mock(return_value=1)):
            with self.assertRaisesRegex(ValueError, 'Live owner'):
                G['reload']('alpha')
            send.assert_not_called()
            G['resume'].assert_called_once_with('alpha', ('pinned',), check_only=True)

    def test_silent_publisher(self):
        self.publisher.close()
        self.refused('publisher_unavailable')

    def test_recent_submission(self):
        entry = self.ledger / 'entry'
        entry.write_text(json.dumps(dict(state='unknown')) + '\n')
        self.refused('submission_recent')

    def test_unexpected_ledger_entry(self):
        os.mkfifo(self.ledger / 'pipe')
        self.refused('submissions_unknown')


if __name__ == '__main__':
    unittest.main()
