# @author Florent HAZARD <f.hazard@sowapps.com>
"""Replay synthetic controller events through the bridge assertion without a real client."""
from pathlib import Path
import runpy
import subprocess as sp

ROOT = Path(__file__).resolve().parents[1]
DriverEvents = runpy.run_path(str(ROOT/'tests/reconnect.py'))['DriverEvents']
REGISTER = b'Session registered.\n'
VERIFY = b'Original session verified by server.\n'
RESTART = b'Reconnecting the same session.\n'
REPLY = b'Reply confirmed.\n'


def startup():
    events = DriverEvents()
    actions = [events.observe(line) for line in (REGISTER, RESTART, VERIFY, REGISTER, RESTART, VERIFY, REGISTER)]
    assert actions == ['kill','restart','verified','hangup','restart','verified','forward']
    return events


def browser(wire, success):
    result = sp.run(['node','-e',r"""
const {expectStatus} = require('./tests/bridge.cjs');
const lines = require('node:readline').createInterface({input:process.stdin})[Symbol.asyncIterator]();
(async () => {
    await expectStatus(lines,'Session registered.');
    await expectStatus(lines,'Reply confirmed.');
})().catch(error=>{console.error(error.message);process.exitCode=1;});
"""], cwd=ROOT, input=wire, capture_output=True, timeout=10)
    assert result.returncode == (0 if success else 1)
    if not success:
        assert result.stderr == b'Missing or unexpected driver status. Expected Reply confirmed.\n'


def check():
    events = startup()
    forwarded = [REGISTER]
    for line in (RESTART, RESTART, VERIFY, REGISTER):
        event = events.observe(line)
        if line == REGISTER:
            assert event == 'extra'
        if event == 'forward':
            forwarded.append(line)
    assert forwarded == [REGISTER]
    # Even a verified extra registration does not count as a reply.
    browser(b''.join(forwarded),False)
    assert events.observe(REPLY) == 'forward'
    browser(b''.join(forwarded)+REPLY,True)
    browser(REGISTER+REGISTER+REPLY,False)
    browser(REGISTER+b'Unexpected private diagnostic\n',False)

    events.replace()
    assert events.pending
    try:
        events.observe(REGISTER)
    except RuntimeError:
        assert events.pending
    else:
        raise AssertionError('The preceding verification released the pending answer')
    assert [events.observe(line) for line in (RESTART,VERIFY,REGISTER)] == ['restart','verified','replacement']
    assert not events.pending
    # A transport restart between the two deliberate replacements cannot
    # satisfy the later barrier or appear as another reply.
    for line in (RESTART, RESTART, VERIFY, REGISTER):
        extra = events.observe(line)
        assert extra != 'forward'
    assert extra == 'extra'
    events.replace()
    assert events.pending
    assert [events.observe(line) for line in (RESTART, VERIFY, REGISTER)] == ['restart','verified','replacement']
    assert not events.pending
    assert [events.observe(line) for line in (REPLY,REPLY)] == ['forward','forward']
    for sequence in ((REGISTER,), (RESTART,REGISTER), (RESTART,REPLY), (RESTART,VERIFY,REPLY)):
        events = startup()
        try:
            for line in sequence:
                events.observe(line)
        except RuntimeError:
            continue
        raise AssertionError('Unverified driver event accepted')
    print('Verified extra registration, replacement barrier and missing reply checks passed.')


if __name__ == '__main__':
    check()
