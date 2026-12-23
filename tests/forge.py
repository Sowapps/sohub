# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check controller handoff without starting a terminal or contacting the engine."""
import runpy
import subprocess
import tempfile
import uuid
from pathlib import Path
from unittest.mock import patch, Mock

source = Path(__file__).resolve().parents[1]
controller = runpy.run_path(str(source / 'scripts/dev/forge-link.py'))
serve = controller['serve']
with tempfile.TemporaryDirectory() as work:
    private = Path(work)
    until = 1893456000
    values = ('/bin/codex', '/tmp/fixture', '%1', '/tmp/log', str(uuid.uuid4()),
              str(uuid.uuid4()), 'Test session', until)
    offer, driver = Mock(), Mock()
    driver.poll.return_value = driver.returncode = 0
    commands = []
    def launch(args, **kwargs):
        commands.append((args, kwargs))
        return offer if len(commands) == 1 else driver

    with patch.dict(serve.__globals__, PRIVATE=private), patch('signal.signal'), patch('subprocess.Popen', launch):
        with patch.dict(controller['CHECKS'], check_target=Mock(side_effect=ValueError)):
            try:
                serve()
            except ValueError:
                pass
            else:
                raise AssertionError('Invalid target accepted')
            assert not commands
        with patch.dict(controller['CHECKS'], check_target=Mock(), binding=lambda: values):
            assert serve() == 0
    assert len(commands) == 2
    (recipient, options), (link, host) = commands
    assert recipient[:4] == ['docker', 'compose', '--project-name', 'sohub']
    assert options['stdout'] == subprocess.PIPE and host['stdin'] is offer.stdout
    assert 'scripts/offer.php' in recipient and recipient[-1] == link[-1]
    assert recipient[-1] == '2030-01-01T00:00:00Z'
    assert int(subprocess.check_output(['php', '-r', 'echo strtotime($argv[1]);', recipient[-1]])) == until
    assert host['env']['SOHUB_CODEX_BASH_CHILD'] == '1'
    print('Local link target, pipe and shared expiry passed.')
