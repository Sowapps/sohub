#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Real-device and distributed-file checks of the Android application, with the tools of an existing SDK.

Nothing is installed, copied from the phone, captured or recorded. Screen and system dumps stay in memory,
and only fixed verdicts, version numbers and public fingerprints are printed.
Exit: 0 passed, 1 failed, 2 could not run, 3 inconclusive.
"""
import argparse
import hashlib
import http.client
import json
import os
from pathlib import Path
import re
import shutil
import subprocess as sp
import sys
from urllib.parse import urlsplit
from xml.etree import ElementTree

APP = 'com.sowapps.sohub'
ACTIVITY = APP + '/.LaunchActivity'
# Chromium browsers only: another engine gives an inconclusive observation.
BROWSERS = ('com.android.chrome', 'com.chrome.beta', 'com.chrome.dev', 'com.chrome.canary',
            'com.brave.browser', 'com.microsoft.emmx')
RELATIONS = ['delegate_permission/common.handle_all_urls', 'delegate_permission/common.use_as_origin']
LINKS = '/.well-known/assetlinks.json'
PASSED, FAILED, UNAVAILABLE, INCONCLUSIVE = 0, 1, 2, 3


class Stop(Exception):
    def __init__(self, message, code=UNAVAILABLE):
        super().__init__(message)
        self.code = code


def run(command, env=None):
    """Return the standard output. Errors are never echoed: they may name the device."""
    try:
        done = sp.run(command, stdin=sp.DEVNULL, capture_output=True, timeout=60, env=env)
    except (OSError, sp.TimeoutExpired):
        raise Stop('A tool could not run or did not answer in time.')
    if done.returncode:
        raise Stop('A tool refused the request (%s).' % Path(command[0]).name)
    return done.stdout.decode('utf-8', 'replace')


def sdks():
    tools = os.environ.get('SOHUB_ANDROID_TOOLS')
    found = [tools and str(Path(tools) / 'sdk'), os.environ.get('ANDROID_HOME'), os.environ.get('ANDROID_SDK_ROOT')]
    return [Path(path) for path in found if path]


def find_adb():
    for sdk in sdks():
        if (sdk / 'platform-tools/adb').is_file():
            return str(sdk / 'platform-tools/adb')
    found = shutil.which('adb')
    if not found:
        raise Stop('No adb found. Point SOHUB_ANDROID_TOOLS or ANDROID_HOME to an existing SDK.')
    return found


def build_tool(name):
    for sdk in sdks():
        versions = sorted((sdk / 'build-tools').glob('*/' + name),
                          key=lambda path: [int(n) for n in re.findall(r'\d+', path.parent.name)])
        if versions:
            return str(versions[-1])
    raise Stop('No %s found in the build tools of the SDK.' % name)


class Phone:
    """One device chosen by the operator. Its serial is passed to adb and never printed."""

    def __init__(self, serial, runner=run, adb=None):
        self.base = [adb or find_adb(), '-s', serial]
        self.runner = runner

    def adb(self, *args):
        return self.runner(self.base + list(args))

    def connect(self):
        if self.adb('get-state').strip() != 'device':
            raise Stop('The device is not ready. Unlock it and accept the debugging request.')

    def paths(self):
        # pm answers with an error status when the application is absent.
        try:
            out = self.adb('shell', 'pm', 'path', APP)
        except Stop:
            out = ''
        paths = [line[8:].strip() for line in out.splitlines() if line.startswith('package:')]
        if not paths:
            raise Stop('The application is not installed, or the device stopped answering.')
        return paths


def launch_host(address):
    """The packaged launch URL uses HTTPS and its default port."""
    try:
        origin = urlsplit(address)
        if (origin.scheme == 'https' and origin.hostname and origin.port in (None, 443)
                and origin.username is None and origin.path in ('', '/') and not origin.query and not origin.fragment
                and re.fullmatch(r'[a-z0-9.-]+', origin.hostname)):
            return origin.hostname
    except ValueError:
        pass
    raise Stop('Give the expected HTTPS launch origin without a path.')


def ready(phone, apk=None, origin=None):
    """Read-only state of the device and of the installed application."""
    expected = launch_host(origin) if origin else None
    phone.connect()
    sdk = phone.adb('shell', 'getprop', 'ro.build.version.sdk').strip()
    abis = phone.adb('shell', 'getprop', 'ro.product.cpu.abilist').strip().split(',')
    if not sdk.isdigit() or int(sdk) < 29 or 'arm64-v8a' not in abis:
        raise Stop('The device needs Android 10 or later on arm64.', FAILED)
    paths = phone.paths()
    package = phone.adb('shell', 'dumpsys', 'package', APP)
    package = package[max(package.find('Package [%s]' % APP), 0):]
    code = re.search(r'\bversionCode=(\d+)', package)
    name = re.search(r'\bversionName=([\w.+-]+)', package)
    if not code or not name:
        raise Stop('The installed version could not be read.', INCONCLUSIVE)
    lines = ['Android API %s, arm64' % sdk, 'Installed %s (%s)' % (name[1], code[1])]
    granted = re.search(r'android\.permission\.POST_NOTIFICATIONS: granted=(true|false)', package)
    lines.append('Notification permission: ' + ({'true': 'granted', 'false': 'not granted'}[granted[1]] if granted else 'not reported'))
    state = 'not reported'
    domains = {}
    if int(sdk) >= 31:
        links = phone.adb('shell', 'pm', 'get-app-links', APP)
        domains = {host.lower(): value for host, value in
                   re.findall(r'^\s+([A-Za-z0-9.-]+\.[A-Za-z]+): ([a-z_0-9]+)\s*$', links, re.M)}
        state = ', '.join(sorted(set(domains.values()))) or state
    if expected:
        if not domains:
            raise Stop('INCONCLUSIVE: no installed link domain was reported.', INCONCLUSIVE)
        if expected not in domains:
            raise Stop('The installed app links name a different host. Check the build and domain.', FAILED)
        state = domains[expected]
        lines.append('Expected launch host found in installed app links')
    lines.append('Android link verification (not the address bar): ' + state)
    if apk:
        if len(paths) != 1 or not re.fullmatch(r'/data/app/[\w.=~/-]+\.apk', paths[0]) or '..' in paths[0]:
            raise Stop('The installed file cannot be compared.', INCONCLUSIVE)
        remote = phone.adb('shell', 'sha256sum', paths[0]).split()
        if not remote or not re.fullmatch(r'[0-9a-f]{64}', remote[0]):
            raise Stop('The installed file cannot be compared.', INCONCLUSIVE)
        if remote[0] != digest(apk):
            raise Stop('The installed file differs from the given APK.', FAILED)
        lines.append('Installed file is identical to the given APK')
    return lines


def launch(phone):
    """The only command that acts on the phone: it brings the installed application to the front."""
    phone.connect()
    phone.paths()
    out = phone.adb('shell', 'am', 'start', '-a', 'android.intent.action.MAIN',
                    '-c', 'android.intent.category.LAUNCHER', '-n', ACTIVITY)
    if re.search(r'^(Error|Exception)|SecurityException', out, re.M):
        raise Stop('Android did not start the application.', FAILED)
    return ['Start requested. This does not show that the page loaded.']


def diagnose(phone):
    """Report only allowlisted historical indicators. They may predate the most recent attempt."""
    phone.connect()
    phone.paths()
    indicators = []
    try:
        history = phone.adb('shell', 'dumpsys', 'activity', 'exit-info', APP)
        records = re.split(r'ApplicationExitInfo\s*#', history)[1:]
        for record in records:
            if not re.search(r'\bprocess=' + re.escape(APP) + r'(?=\s|$)', record):
                continue
            reason = re.search(r'\breason=(\d+)\b', record)
            if reason:
                kind = {'4': 'Java crash', '5': 'native crash', '6': 'unresponsive application',
                        '3': 'low memory'}.get(reason[1], 'other exit')
                indicators.append('Most recent recorded process exit: ' + kind)
                break
    except Stop:
        pass  # Android 10 and restricted devices may not expose exit history.
    try:
        events = phone.adb('logcat', '-d', '-v', 'raw', '-t', '200', 'SoHubLaunch:I', '*:S')
        # A browser-opened notification need not pass the Android launcher at all.
        # Keep only milestones from the most recent visible start in this sample.
        steps = []
        for line in events.splitlines():
            match = re.fullmatch(r'timing (create|sign|connecting|preparing|handoff|covered|navigation-finished)'
                                 r' activity=\d+ process=\d+', line)
            if match:
                if match[1] == 'create':
                    steps = []
                if steps or match[1] == 'create':
                    steps.append(match[1])
        if steps:
            indicators.append('Last recorded launch steps: ' + ', '.join(steps[:12]))
        allowed = {'early-return', 'navigation-failed', 'browser-error', 'activity-refused', 'launch-refused',
                   'timeout', 'no-provider', 'restored', 'speech-unavailable', 'connection',
                   'preparation', 'share-interrupted'}
        seen = [line for line in events.splitlines() if line in allowed]
        if seen:
            indicators.append('Recent launcher indicators: ' + ', '.join(seen[-5:]))
    except Stop:
        pass
    if not indicators:
        raise Stop('INCONCLUSIVE: no matching exit or launcher evidence.', INCONCLUSIVE)
    raise Stop('INCONCLUSIVE: historical evidence only. ' + '. '.join(indicators), INCONCLUSIVE)


def foreground(dump):
    """Browser shown on top inside the task of the application, or the reason why there is none."""
    top = set(re.findall(r'(?:topResumedActivity|mResumedActivity|ResumedActivity)[=:]\s*'
                         r'ActivityRecord\{\S+ u\d+ ([\w.]+)/\S+ t(\d+)', dump))
    if len(top) != 1:
        raise Stop('INCONCLUSIVE: no single foreground activity. Unlock the phone and leave split screen.', INCONCLUSIVE)
    package, task = top.pop()
    if package not in BROWSERS:
        raise Stop('INCONCLUSIVE: no supported browser is in front. Open the application and wait for the page.', INCONCLUSIVE)
    owned = r'Task(?:Record)?\{[0-9a-f]+ #%s\b[^\n]*?\b(?:A=(?:\d+:)?|I=)%s(?![\w.])' % (task, re.escape(APP))
    if not re.search(owned, dump):
        raise Stop('INCONCLUSIVE: the browser in front was not shown to belong to the application.', INCONCLUSIVE)
    return package, task


def address_hint(text, expected):
    """Classify a complete visible origin without returning the address or guessing a missing scheme."""
    try:
        address = urlsplit(text)
        if address.scheme in ('https', 'http') and address.hostname and address.username is None \
                and re.fullmatch(r'[a-z0-9.-]+', address.hostname):
            port = address.port  # Validate even when the host already differs.
            if address.hostname != expected or address.scheme != 'https' or port not in (None, 443):
                return 'The displayed origin differs from the launch origin.'
            return 'The displayed origin matches the launch origin.'
    except ValueError:
        pass
    return 'The displayed origin could not be established.'


def url_bar(output, package, expected=None):
    """Only inspect the browser address field. An origin comparison requires explicit opt-in."""
    start, end = output.find('<?xml'), output.rfind('</hierarchy>')
    if start < 0 or end < start or len(output) > 4_000_000 or '<!DOCTYPE' in output:
        raise Stop('INCONCLUSIVE: the screen structure could not be read.', INCONCLUSIVE)
    try:
        root = ElementTree.fromstring(output[start:end + 12].encode('utf-8'))
    except ElementTree.ParseError:
        raise Stop('INCONCLUSIVE: the screen structure could not be read.', INCONCLUSIVE)
    for node in root.iter('node'):
        if node.get('package') == package and node.get('resource-id') == package + ':id/url_bar':
            box = re.fullmatch(r'\[(-?\d+),(-?\d+)\]\[(-?\d+),(-?\d+)\]', node.get('bounds', ''))
            if (node.get('visible-to-user') != 'false' and box and int(box[3]) > max(0, int(box[1]))
                    and int(box[4]) > max(0, int(box[2]))):
                return address_hint(node.get('text', ''), expected) if expected else True
    return False


def observe(phone, origin=None):
    expected = launch_host(origin) if origin else None
    phone.connect()
    before = foreground(phone.adb('shell', 'dumpsys', 'activity', 'activities'))
    # To the terminal of the command, so that no file is left on the phone.
    seen = url_bar(phone.adb('exec-out', 'uiautomator', 'dump', '/dev/tty'), before[0], expected)
    if foreground(phone.adb('shell', 'dumpsys', 'activity', 'activities')) != before:
        raise Stop('INCONCLUSIVE: the screen changed during the observation.', INCONCLUSIVE)
    if seen:
        hint = ' ' + seen if expected else ''
        raise Stop('URL BAR VISIBLE: the browser shows its address field over the application.' + hint, FAILED)
    raise Stop('INCONCLUSIVE: no address field found. This is not proof of its absence: look at the phone.', INCONCLUSIVE)


def digest(path):
    try:
        with open(path, 'rb') as file:
            sha = hashlib.sha256()
            for block in iter(lambda: file.read(1 << 20), b''):
                sha.update(block)
    except OSError:
        raise Stop('The APK cannot be read.')
    return sha.hexdigest()


def fingerprint(text):
    plain = text.replace(':', '').lower()
    if not re.fullmatch(r'[0-9a-f]{64}', plain):
        raise Stop('A certificate fingerprint is a SHA-256 of 32 bytes.')
    return ':'.join(plain[i:i + 2] for i in range(0, 64, 2)).upper()


def inspect(path, runner=run, signer=None, aapt=None):
    """Identity, version and signing certificate of a file, after its signature is verified."""
    env = dict(os.environ)
    tools = env.get('SOHUB_ANDROID_TOOLS')
    if tools and (Path(tools) / 'jdk/bin/java').is_file():
        env['JAVA_HOME'] = str(Path(tools) / 'jdk')
        env['PATH'] = str(Path(tools) / 'jdk/bin') + os.pathsep + os.defpath
    path = str(Path(path).resolve())
    signed = runner([signer or build_tool('apksigner'), 'verify', '--min-sdk-version', '29', '--print-certs', path], env)
    certs = {match[1] for line in signed.splitlines() if not line.startswith('Source Stamp')
             for match in [re.search(r'certificate SHA-256 digest: ([0-9a-fA-F]{64})\b', line)] if match}
    if len(certs) != 1:
        raise Stop('The file must have exactly one signing certificate.', FAILED)
    badge = runner([aapt or build_tool('aapt2'), 'dump', 'badging', path], env)
    found = re.search(r"^package: name='([^']*)' versionCode='(\d+)' versionName='([\w.+-]*)'", badge, re.M)
    if not found:
        raise Stop('The identity of the file could not be read.', FAILED)
    return {'package': found[1], 'code': int(found[2]), 'version': found[3], 'cert': fingerprint(certs.pop())}


def check_apk(info, version, cert=None, previous=None, code=None):
    if not cert and not previous:
        raise Stop('Give --cert or --previous: a file cannot vouch for its own signature.')
    if info['package'] != APP:
        raise Stop('Wrong application identifier.', FAILED)
    if info['version'] != version or code is not None and info['code'] != code:
        raise Stop('Unexpected version: the file is %s (%d).' % (info['version'], info['code']), FAILED)
    if cert and info['cert'] != fingerprint(cert):
        raise Stop('Unexpected signing certificate.', FAILED)
    if previous:
        if previous['package'] != APP or previous['cert'] != info['cert']:
            raise Stop('The previous file has another identity or certificate: it cannot be updated.', FAILED)
        if info['code'] <= previous['code']:
            raise Stop('The version code does not increase: it cannot replace the previous file.', FAILED)
    return ['APK %s (%d), certificate %s' % (info['version'], info['code'], info['cert'])]


def fetch(origin, method, path):
    """One anonymous request, without cookie, proxy or redirect."""
    link = http.client.HTTPSConnection(origin.hostname, origin.port or 443, timeout=20)
    try:
        link.request(method, path, headers={'User-Agent': 'android-check', 'Accept': 'application/json'})
        answer = link.getresponse()
        headers = {key.lower(): value for key, value in answer.getheaders()}
        return answer.status, headers, answer.read(65536)
    except (OSError, http.client.HTTPException):
        raise Stop('The site could not be reached.')
    finally:
        link.close()


def association(cert):
    return [{'relation': RELATIONS, 'target': {'namespace': 'android_app', 'package_name': APP,
                                               'sha256_cert_fingerprints': [fingerprint(cert)]}}]


def assetlinks(address, cert, fetcher=fetch):
    origin = urlsplit(address)
    if origin.scheme != 'https' or not origin.hostname or origin.username or origin.path not in ('', '/') \
            or origin.query or origin.fragment:
        raise Stop('Give the origin of the site, such as https://host.')
    expected = association(cert)
    received_cookie = False
    for path in (LINKS, LINKS + '?check=1'):
        for method in ('GET', 'HEAD'):
            status, headers, body = fetcher(origin, method, path)
            where = method + (' with a query' if '?' in path else '')
            if status != 200:
                raise Stop('%s answers %d instead of 200.' % (where, status), FAILED)
            if headers.get('content-type', '').split(';')[0].strip().lower() != 'application/json':
                raise Stop('%s is not served as JSON.' % where, FAILED)
            # A gateway can issue an unsolicited cookie even to anonymous visitors.
            # No request in this test stores, sends or requires it.
            received_cookie |= 'set-cookie' in headers
            if method == 'HEAD':
                if body:
                    raise Stop('%s returns a body.' % where, FAILED)
                continue
            try:
                published = json.loads(body)
            except ValueError:
                raise Stop('%s is not valid JSON.' % where, FAILED)
            if published != expected:
                raise Stop('%s does not publish exactly the expected association.' % where, FAILED)
    if fetcher(origin, 'GET', LINKS + '.other')[0] == 200:
        raise Stop('A neighbouring path is public too.', FAILED)
    return ['Site publishes exactly this association, anonymously'] + (
        ['Gateway issued a cookie. All probes succeeded independently without it.'] if received_cookie else [])


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    commands = parser.add_subparsers(dest='command', required=True)
    for name in ('ready', 'open', 'observe', 'diagnose'):
        command = commands.add_parser(name)
        command.add_argument('--serial', required=True, help='device chosen in "adb devices"')
        if name == 'ready':
            command.add_argument('--apk', help='distributed file the installed one must equal')
        if name in ('ready', 'observe'):
            command.add_argument('--origin', help='compare the installed domain or visible address with the expected HTTPS origin')
    command = commands.add_parser('apk')
    command.add_argument('file')
    command.add_argument('--version', required=True)
    command.add_argument('--code', type=int)
    command.add_argument('--cert', help='expected public fingerprint')
    command.add_argument('--previous', help='APK distributed before')
    command.add_argument('--origin', help='also check that this site publishes the certificate')
    command = commands.add_parser('assetlinks')
    command.add_argument('origin')
    command.add_argument('--cert', required=True)
    args = parser.parse_args(argv)
    try:
        if args.command == 'ready':
            lines = ready(Phone(args.serial), args.apk, args.origin)
        elif args.command == 'open':
            lines = launch(Phone(args.serial))
        elif args.command == 'observe':
            lines = observe(Phone(args.serial), args.origin)
        elif args.command == 'diagnose':
            lines = diagnose(Phone(args.serial))
        elif args.command == 'assetlinks':
            lines = assetlinks(args.origin, args.cert)
        else:
            info = inspect(args.file)
            previous = inspect(args.previous) if args.previous else None
            lines = check_apk(info, args.version, args.cert, previous, args.code)
            if args.origin:
                lines += assetlinks(args.origin, info['cert'])
    except Stop as stop:
        print(stop, file=sys.stderr)
        return stop.code
    print('\n'.join(lines))
    return PASSED


if __name__ == '__main__':
    sys.exit(main())
