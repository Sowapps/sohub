#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Describe committed product sources. This makes no claim about installed binaries."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess


ROOT = Path(__file__).resolve().parents[2]
VERSION_FILE = b'src/Http/Web.php'
VERSION = re.compile(rb"(?m)^\s*private const (?:string )?VERSION = '(v\d+\.\d+\.\d+(?:-r\d+)?)';$")
# Components can share files. Packaging inputs count, checks and documentation do not.
SHARED = (b'src/Link/', b'src/Protocol/', b'composer.json', b'composer.lock')
SOURCES = {
    'android': (b'android/', b'scripts/dev/android.sh'),
    'web': (b'web/', VERSION_FILE),
    'server': (b'src/', b'public/', b'database/', b'docker/', b'composer.json', b'composer.lock', b'scripts/'),
    'connector': SHARED + (b'scripts/remote/', b'scripts/link.php', b'scripts/publish.php', b'scripts/dev/links.py',
                          b'scripts/dev/driver.py', b'scripts/dev/forge-link.py',
                          b'scripts/dev/agent.py', b'scripts/dev/sohub-mcp.py'),
}
# The signed package at handover. Record this only when the commit is in the selected history.
R4 = '0de5d2be283b44f54ea654abe9c1b2579e79f9a3'


def git(*args):
    return subprocess.check_output(['git', *args], cwd=ROOT)


def revisions(head):
    """Replay first-parent tree changes, including removals and mode changes."""
    data = git('log', '--first-parent', '--reverse', '--format=%H', '--raw', '--no-abbrev',
               '--no-renames', '-z', head, '--')
    fields = iter(data.removesuffix(b'\0').split(b'\0'))
    revision = None
    for field in fields:
        if field.lstrip().startswith(b':'):
            _, mode, _, digest, action = field.split()
            path = next(fields)
            changes[path] = None if action == b'D' else (mode, digest)
        else:
            if revision:
                yield revision, changes
            revision, changes = field.decode('ascii'), {}
    if revision:
        yield revision, changes


def normalize(source):
    matches = list(VERSION.finditer(source))
    if len(matches) != 1:
        return None, source
    value = matches[0]
    return value[1].decode('ascii'), source[:value.start(1)] + b'<version>' + source[value.end(1):]


def belongs(name, path):
    if name == 'server' and path.startswith((b'scripts/dev/', b'scripts/remote/')):
        return False
    return any(path.startswith(item) if item.endswith(b'/') else path == item for item in SOURCES[name])


def fingerprint(files):
    if not files:
        return None
    result = hashlib.sha256()
    for path, (mode, digest) in sorted(files.items()):
        result.update(b'\0'.join((path, mode, digest, b'')))
    return result.hexdigest()


def manifest(commits, read, history=False):
    trees = {name: {} for name in SOURCES}
    components = {name: {'fingerprint': None, 'lastChange': None} for name in SOURCES}
    version = baseline = None
    snapshots = []
    for revision, changes in commits:
        if VERSION_FILE in changes:
            entry = changes[VERSION_FILE]
            if entry:
                mode, digest = entry
                version, normalized = normalize(read(digest))
                changes = {**changes, VERSION_FILE: (mode, hashlib.sha256(normalized).hexdigest().encode())}
            else:
                version = None
        for name in SOURCES:
            tree = trees[name]
            for path, entry in changes.items():
                if belongs(name, path):
                    if entry:
                        tree[path] = entry
                    else:
                        tree.pop(path, None)
            digest = fingerprint(tree)
            if digest != components[name]['fingerprint']:
                components[name] = {'fingerprint': digest, 'lastChange': {'revision': revision, 'version': version}}
        if not version:
            continue
        if revision == R4:
            baseline = dict(version=version, code=414, revision=revision, fingerprint=components['android']['fingerprint'])
        # A release marker can precede its last fix. Keep the final tree of each version.
        snapshot = dict(version=version, revision=revision, components=components.copy())
        if snapshots and snapshots[-1]['version'] == version:
            snapshots[-1] = snapshot
        else:
            snapshots.append(snapshot)
    if not version:
        raise ValueError('Missing or ambiguous product version at the selected revision.')
    result = snapshots[-1]
    previous = snapshots[-2] if len(snapshots) > 1 else None
    result['components'] = {
        name: dict(component, changedSincePrevious=(
            component['fingerprint'] != previous['components'][name]['fingerprint'] if previous else None))
        for name, component in components.items()
    }
    result['previousVersion'] = previous['version'] if previous else None
    if baseline:
        result['androidBaseline'] = dict(baseline, changed=baseline['fingerprint'] != components['android']['fingerprint'])
    if history:
        result['history'] = snapshots[:-1]
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('revision', nargs='?', default='HEAD')
    parser.add_argument('--history', action='store_true', help='include earlier version snapshots')
    args = parser.parse_args()
    try:
        head = git('rev-parse', '--verify', '--end-of-options', args.revision + '^{commit}').decode().strip()
        if git('rev-parse', '--is-shallow-repository').strip() != b'false':
            raise ValueError('A complete history is required for last-change evidence.')
        result = manifest(revisions(head), lambda oid: git('cat-file', 'blob', oid), args.history)
    except (ValueError, subprocess.CalledProcessError) as error:
        parser.error(str(error))
    print(json.dumps(result, indent=2))


if __name__ == '__main__':
    main()
