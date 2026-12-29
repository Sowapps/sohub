# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check the Android checks with fixtures only. No device, adb, SDK or network is used."""
import contextlib
import hashlib
import io
import json
import runpy
import tempfile
from pathlib import Path

check = runpy.run_path(str(Path(__file__).resolve().parents[1] / 'scripts/dev/android-check.py'))
Stop, Phone = check['Stop'], check['Phone']
APP = 'com.sowapps.sohub'
CHROME = 'com.android.chrome'
CERT = ':'.join(['AB'] * 32)
SERIAL = 'PRIVATE-SERIAL'


def refused(code, call, *args, **kwargs):
    try:
        call(*args, **kwargs)
    except Stop as stop:
        assert stop.code == code, (stop.code, str(stop))
        return str(stop)
    raise AssertionError('Expected a refusal')


def activities(package=CHROME, task=12, owner=APP):
    return ('  * Task{1a2b #%d type=standard A=10234:%s U=0 visible=true}\n'
            '  topResumedActivity=ActivityRecord{3c4d u0 %s/.Tab t%d}\n') % (task, owner, package, task)


def screen(identifier=CHROME + ':id/url_bar', bounds='[0,0][900,120]', package=CHROME):
    return ('<?xml version="1.0" encoding="UTF-8"?><hierarchy rotation="0">'
            '<node package="%s" resource-id="%s" text="private words" bounds="%s"/>'
            '</hierarchy>UI hierchary dumped to: /dev/tty\n') % (package, identifier, bounds)


def phone(answers):
    """Fake adb: each command is matched by its words, a list gives successive answers."""
    calls = []

    def runner(command):
        assert command[:3] == ['adb', '-s', SERIAL]
        words = ' '.join(command[3:])
        calls.append(words)
        for start, answer in answers.items():
            if words.startswith(start):
                answer = answer.pop(0) if isinstance(answer, list) else answer
                if isinstance(answer, Stop):
                    raise answer
                return answer
        raise AssertionError('Unexpected command: ' + words)

    return Phone(SERIAL, runner, 'adb'), calls


def observation(dump, tree):
    device, calls = phone({'get-state': 'device\n', 'shell dumpsys activity': dump, 'exec-out uiautomator': tree})
    try:
        check['observe'](device)
    except Stop as stop:
        for private in ('private words', SERIAL, 'url_bar', '<'):
            assert private not in str(stop)
        return stop.code, calls
    raise AssertionError('An observation never passes')


assert observation(activities(), screen())[0] == 1
# An address field owned by the keyboard or hidden outside the visible window
# cannot establish that the foreground browser is showing a URL bar.
for tree in (screen(package='keyboard.test'), screen(bounds='[-20,-30][-1,-1]'),
             screen().replace('<node ', '<node visible-to-user="false" ')):
    assert observation(activities(), tree)[0] == 3
for address, hint in (('https://host.example/app/#private', 'matches'),
                      ('https://account.example/authorize?code=private', 'differs'),
                      ('https://host.example:8443/app/', 'differs'),
                      ('http://host.example/app/', 'differs'),
                      ('host.example', 'could not be established'),
                      ('https://other.example:oops', 'could not be established'),
                      ('https://other.example:99999', 'could not be established'),
                      ('https://[private', 'could not be established')):
    tree = screen().replace('private words', address)
    instance, _ = phone({'get-state': 'device', 'shell dumpsys activity': activities(), 'exec-out uiautomator': tree})
    result = refused(1, check['observe'], instance, 'https://host.example')
    assert hint in result and all(value not in result for value in ('host.example', 'account.example', 'private'))
    assert check['url_bar'](tree, CHROME) is True
for tree in (screen(identifier='url_bar'), screen(bounds='[0,0][0,0]'), screen(package='other.app'),
             screen(identifier=CHROME + ':id/menu'), 'ERROR: could not get idle state.', '<?xml <hierarchy></hierarchy>'):
    assert observation(activities(), tree)[0] == 3, tree
for dump in (activities(owner=CHROME), activities(owner=APP + '.other'), activities(package=APP), '',
             activities() + activities(task=13)):
    code, calls = observation(dump, screen())
    assert code == 3 and not any(call.startswith('exec-out') for call in calls), dump
assert observation([activities(), activities(task=13)], screen())[0] == 3
legacy = ('  * TaskRecord{1a2b #7 A=%s U=0 StackId=3 sz=2}\n'
          '  mResumedActivity: ActivityRecord{3c4d u0 %s/org.Tab t7}\n') % (APP, CHROME)
assert observation(legacy, screen())[0] == 1

with tempfile.TemporaryDirectory() as folder:
    apk = Path(folder) / 'sohub.apk'
    apk.write_bytes(b'fixture')
    installed = {
        'get-state': 'device\n',
        'shell getprop ro.build.version.sdk': '34\n',
        'shell getprop ro.product.cpu.abilist': 'arm64-v8a,armeabi\n',
        'shell pm path': 'package:/data/app/~~x==/%s-y==/base.apk\n' % APP,
        'shell dumpsys package': 'Package [%s] (1):\n  versionCode=41 minSdk=29\n  versionName=v1.2.0-r4\n'
                                 '  android.permission.POST_NOTIFICATIONS: granted=false\n' % APP,
        'shell pm get-app-links': '  %s:\n    ID: private-id\n    Domain verification state:\n'
                                  '      host.example: verified\n' % APP,
        'shell sha256sum': hashlib.sha256(b'fixture').hexdigest() + '  /data/app/base.apk\n',
    }
    lines = check['ready'](phone(installed)[0], str(apk))
    text = '\n'.join(lines)
    assert 'v1.2.0-r4 (41)' in text and 'not granted' in text and 'verified' in text and 'identical' in text
    assert 'private-id' not in text and '/data/' not in text and SERIAL not in text
    expected = 'https://host.example'
    assert 'Expected launch host' in '\n'.join(check['ready'](phone(installed)[0], origin=expected))
    changed = refused(1, check['ready'], phone(installed)[0], origin='https://other.example')
    assert 'different host' in changed and '.example' not in changed
    refused(3, check['ready'], phone(dict(installed, **{'shell getprop ro.build.version.sdk': '30'}))[0], origin=expected)
    for bad in ('http://host.example', 'https://host.example/path', 'https://host.example:444',
                'https://host.example#private', 'https://user@host.example'):
        refused(2, check['ready'], phone({})[0], origin=bad)
    refused(1, check['ready'], phone(dict(installed, **{'shell sha256sum': '0' * 64 + '  x\n'}))[0], str(apk))
    refused(1, check['ready'], phone(dict(installed, **{'shell getprop ro.build.version.sdk': '28\n'}))[0])
    refused(2, check['ready'], phone(dict(installed, **{'shell pm path': Stop('absent')}))[0])
    refused(2, check['ready'], phone(dict(installed, **{'get-state': 'unauthorized\n'}))[0])

opening = {'get-state': 'device\n', 'shell pm path': 'package:/data/app/a/base.apk\n', 'shell am start': 'Starting: Intent\n'}
device, calls = phone(opening)
check['launch'](device)
assert calls[-1].endswith('-n %s/.LaunchActivity' % APP)
refused(1, check['launch'], phone(dict(opening, **{'shell am start': 'Error: Activity class does not exist.\n'}))[0])


def diagnose(history, logs):
    answers = dict(opening, **{'shell dumpsys activity exit-info ' + APP: history, 'logcat -d': logs})
    message = refused(3, check['diagnose'], phone(answers)[0])
    assert 'secret' not in message and SERIAL not in message and APP not in message
    return message


exit_record = 'ApplicationExitInfo #0:\n  process=' + APP + '\n  reason=4 (APP CRASH)\n  description=secret'
observed = diagnose(exit_record, 'secret\nbrowser-error\nno-provider\n' + SERIAL)
assert 'Java crash' in observed and 'browser-error, no-provider' in observed
assert 'native crash' in diagnose(exit_record.replace('reason=4', 'reason=5'), Stop('secret'))
assert 'no matching' in diagnose(exit_record.replace(APP, APP + '.other'), 'early-return secret')
assert 'no matching' in diagnose(Stop('secret'), Stop('secret'))
assert 'timeout' in diagnose(Stop('secret'), 'timeout')
steps = ('timing create activity=0 process=10\ntiming preparing activity=3 process=13\n'
         'timing create activity=0 process=35000\ntiming sign activity=2 process=35002\n'
         'timing secret activity=3 process=35003\ntiming handoff activity=8 process=35008\n'
         'timing navigation-finished activity=12 process=35012 secret')
indicators = diagnose(Stop('secret'), steps)
assert 'create, sign, handoff' in indicators and 'preparing' not in indicators and 'navigation-finished' not in indicators
assert 'no matching' in diagnose(Stop('secret'), 'timing handoff activity=1 process=2')


def tools(digest='ab' * 32, name=APP, code=41, extra=''):
    def runner(command, env=None):
        if command[0] == 'apksigner':
            return 'Signer #1 certificate SHA-256 digest: %s\nSigner #1 public key SHA-256 digest: %s\n%s' % (
                digest, 'cd' * 32, extra)
        return "package: name='%s' versionCode='%d' versionName='v1.2.0-r4' platformBuildVersionName='16'\n" % (name, code)

    return check['inspect']('sohub.apk', runner, 'apksigner', 'aapt2')


new, old = tools(), tools(code=40)
assert new == {'package': APP, 'code': 41, 'version': 'v1.2.0-r4', 'cert': CERT}
assert check['check_apk'](new, 'v1.2.0-r4', CERT.lower(), old, 41)
assert tools(extra='Source Stamp Signer certificate SHA-256 digest: %s\n' % ('ef' * 32))['cert'] == CERT
refused(1, tools, extra='Signer #2 certificate SHA-256 digest: %s\n' % ('ef' * 32))
for info, version, cert, previous in (
        (new, 'v1.2.0-r3', CERT, None), (new, 'v1.2.0-r4', 'EF' * 32, None), (tools(name='other.app'), 'v1.2.0-r4', CERT, None),
        (new, 'v1.2.0-r4', None, new), (new, 'v1.2.0-r4', None, tools(digest='ef' * 32, code=40))):
    refused(1, check['check_apk'], info, version, cert, previous)
refused(2, check['check_apk'], new, 'v1.2.0-r4')

good = [{'relation': check['RELATIONS'], 'target': {'namespace': 'android_app', 'package_name': APP,
                                                   'sha256_cert_fingerprints': [CERT]}}]


def site(status=200, kind='application/json', body=good, headers=None, neighbour=404, head=b''):
    seen = []

    def fetcher(origin, method, path):
        seen.append((method, path))
        if path.endswith('.other'):
            return neighbour, {}, b''
        return status, dict({'content-type': kind}, **(headers or {})), head if method == 'HEAD' else json.dumps(body).encode()

    check['assetlinks']('https://host.example', CERT, fetcher)
    return seen


path = '/.well-known/assetlinks.json'
assert site()[:4] == [('GET', path), ('HEAD', path), ('GET', path + '?check=1'), ('HEAD', path + '?check=1')]
assert site(headers={'set-cookie': 'gateway=unused'}) == site()
for change in ({'status': 302}, {'status': 401}, {'kind': 'text/html'}, {'body': []}, {'body': good + good},
               {'body': [dict(good[0], note='private')]}, {'neighbour': 200},
               {'head': b'x'}):
    refused(1, site, **change)
for address in ('http://host.example', 'https://u@host.example', 'https://host.example/app/'):
    refused(2, check['assetlinks'], address, CERT, None)

with contextlib.redirect_stderr(io.StringIO()):
    try:
        check['main'](['observe'])
        raise AssertionError('A serial is required')
    except SystemExit as stop:
        assert stop.code == 2

print('Android checks passed')
