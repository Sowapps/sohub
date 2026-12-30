#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check the tracked specification and guide conventions against a lot baseline."""
import argparse
from pathlib import Path
import re
import subprocess
import sys
from urllib.parse import unquote, urlsplit

ROOT = Path(__file__).resolve().parents[2]
SPEC = Path('docs/spec')
CURRENT, TARGET = SPEC/'current', SPEC/'target'
GUIDES = Path('docs/guides')
HISTORY = SPEC/'history.md'
INDEX = Path('docs/README.md')
ID = r'[A-Z]{2,12}-[0-9]{3,}'
HEADING = re.compile(r'## (' + ID + r') \S.*')
MARKER = re.compile(r'- (Delivered|Superseded|Withdrawn): (' + ID + r')(?: -> (' + ID + r'(?:, ' + ID + r')*))?')
LINK = re.compile(r'\[([^\]\n]*)\]\(([^()\n]*)\)')
STATUSES = {'approved', 'retained', 'proposed', 'uncertain', 'verification', 'blocked'}


def git(*args):
    return subprocess.check_output(['git', *args], cwd=ROOT, text=True)


def paths(*args):
    return {Path(name) for name in git(*args).split('\0') if name}


def sections(text):
    """Only plain headings and explicit HTML identifiers are fragment destinations."""
    anchors = set(re.findall(r'\bid=["\']([^"\']+)["\']', text))
    for title in re.findall(r'^#{1,6} +(.+)$', text, re.M):
        title = LINK.sub(r'\1', title.strip()).lower()
        slug = re.sub(r'[^\w -]', '', title).replace(' ', '-')
        anchor = slug
        number = 0
        while anchor in anchors:
            number += 1
            anchor = f'{slug}-{number}'
        anchors.add(anchor)
    return anchors


def local_links(text):
    for _, url in LINK.findall(text):
        if not url or re.search(r'\s', url):
            raise ValueError(f'empty or unsupported link {url!r}')
        link = urlsplit(url)
        if link.scheme in ('https', 'http', 'mailto'):
            continue
        if link.scheme or link.netloc or link.path.startswith('/'):
            raise ValueError('use a repository-relative link')
        yield unquote(link.path), unquote(link.fragment)


def destinations(path, text, files):
    links = set()
    for name, anchor in local_links(text):
        other = (path.parent / name) if name else path
        other = (ROOT / other).resolve().relative_to(ROOT)
        if other not in files and other/'README.md' in files:
            other = other/'README.md'
        if other not in files or not (ROOT/other).is_file():
            raise ValueError(f'missing link destination {other}')
        if anchor and anchor not in sections((ROOT/other).read_text()):
            raise ValueError(f'missing fragment {other}#{anchor}')
        links.add(other)
    return links


def target_status(entry, block):
    fields = {}
    for name in ('Status', 'Horizon', 'Source', 'Evidence'):
        values = re.findall(r'^- ' + name + r':(.*)$', block, re.M)
        if len(values) != 1 or not values[0].strip():
            raise ValueError(f'{entry} needs exactly one {name}')
        fields[name] = values[0].strip()
    if fields['Status'] not in STATUSES:
        raise ValueError(f'{entry} unknown status')
    if not re.fullmatch(r'unassigned|short-term|medium-term|long-term|later|v\d+\.\d+\.\d+(?:-r\d+)?', fields['Horizon']):
        raise ValueError(f'{entry} unknown horizon')
    for name in ('Source', 'Evidence'):
        if not list(local_links(fields[name])):
            raise ValueError(f'{entry} needs a local {name} link')
    return fields['Status']


def entries(path, text):
    domain = path.parent == TARGET and path.name != 'README.md'
    if domain:
        blocks = re.split(r'(?=^## )', text, flags=re.M)
        if len(blocks) == 1:
            raise ValueError('missing outstanding entry')
        for block in blocks[1:]:
            heading = block.splitlines()[0]
            match = HEADING.fullmatch(heading)
            if not match:
                raise ValueError(f'invalid target heading {heading!r}')
            entry = match[1]
            yield entry, target_status(entry, block), ()
    for line in text.splitlines():
        if line.startswith(('- Delivered:', '- Superseded:', '- Withdrawn:')):
            match = MARKER.fullmatch(line)
            if not match:
                raise ValueError(f'invalid disposition {line!r}')
            outcome, entry, successors = match.groups()
            if (outcome == 'Delivered' and path.parent != CURRENT
                    or outcome != 'Delivered' and path != HISTORY
                    or bool(successors) != (outcome == 'Superseded')):
                raise ValueError(f'misplaced or incomplete disposition for {entry}')
            replacements = tuple(successors.split(', ')) if successors else ()
            if len(replacements) != len(set(replacements)):
                raise ValueError(f'duplicate replacement for {entry}')
            yield entry, outcome, replacements


def catalogue(pages):
    records = {}
    for path, text in pages.items():
        try:
            for entry, status, successors in entries(path, text):
                if entry in records:
                    raise ValueError(f'duplicate {entry}')
                records[entry] = (status, successors)
        except ValueError as exc:
            raise ValueError(f'{path} {exc}') from exc
    return records


def continuity(previous, records, history):
    for entry, (status, successors) in previous.items():
        if entry not in records:
            raise ValueError(f'lost entry {entry}')
        if status not in STATUSES and (status, successors) != records[entry]:
            raise ValueError(f'rewritten disposition for {entry}')

    checked = set()

    def visit(entry, ancestors):
        if entry in checked:
            return
        if entry in ancestors or entry not in records:
            raise ValueError(f'cyclic or missing replacement {entry}')
        for successor in records[entry][1]:
            visit(successor, ancestors | {entry})
        checked.add(entry)

    for entry in records:
        visit(entry, set())

    # A split must not turn a suggestion into an approved successor by renumbering it.
    def check_proposal(entry, seen):
        if entry in seen:
            return
        seen.add(entry)
        status, successors = records[entry]
        if status in ('approved','Delivered'):
            raise ValueError(f'proposal needs decision evidence for {entry}')
        for successor in successors:
            check_proposal(successor, seen)

    for entry, (status, _) in previous.items():
        if status == 'proposed' and not any(
                line.startswith(f'- Decision: {entry} ') and any(local_links(line)) for line in history.splitlines()):
            check_proposal(entry, set())


def navigation(pages, files):
    required = {INDEX: {GUIDES/'README.md', SPEC/'README.md'},
                SPEC/'README.md': {CURRENT/'README.md', TARGET/'README.md', HISTORY}}
    for folder in (CURRENT, TARGET, GUIDES):
        required[folder/'README.md'] = {p for p in pages if p.parent == folder and p.name != 'README.md'}
    if not required[CURRENT/'README.md'] or not required[GUIDES/'README.md']:
        raise ValueError('missing current specification or guides')
    for path in required.keys() | {HISTORY}:
        if path not in pages:
            raise ValueError(f'missing page {path}')
    for path, text in pages.items():
        try:
            links = destinations(path, text, files)
            missing = required.get(path, set()) - links
            if missing:
                raise ValueError(f'unlisted page {min(missing)}')
        except ValueError as exc:
            raise ValueError(f'{path} {exc}') from exc


def audit(base):
    revision = git('rev-parse', '--verify', '--end-of-options', base + '^{commit}').strip()
    git('merge-base', '--is-ancestor', revision, 'HEAD')
    new = paths('ls-files', '-z', '--others', '--exclude-standard')
    changed = new | paths('diff', '--name-only', '--no-renames', '-z', revision, '--')
    affected = sorted(p for p in changed if p.suffix != '.md' and p.parts[0] != 'notes')
    if affected:
        print(f'Review specification impact for {len(affected)} changes. Update affected pages '
              'or record why observable behavior is unchanged.')
        for path in affected:
            print(f'  {str(path)!r}')

    files = paths('ls-files', '-z', '--cached') | new
    pages = {}
    for path in sorted(files):
        if path == INDEX or (path.suffix == '.md' and (SPEC in path.parents or GUIDES in path.parents)):
            if (ROOT/path).resolve() != ROOT/path:
                raise ValueError(f'unexpected symlink {path}')
            if (ROOT/path).is_file():
                pages[path] = (ROOT/path).read_text()
    navigation(pages, files)
    old = paths('ls-tree', '-r', '-z', '--name-only', revision, '--', str(SPEC))
    previous = catalogue({p: git('show', f'{revision}:{p}') for p in old if p.suffix == '.md'})
    records = catalogue({p: body for p, body in pages.items() if SPEC in p.parents})
    continuity(previous, records, pages[HISTORY])
    for entry in sorted(previous.keys() & records.keys()):
        if previous[entry] != records[entry]:
            print(f'Review evidence for {entry} {previous[entry][0]} -> {records[entry][0]}')
    print(f'Checked {len(pages)} pages and {len(records)} identifiers against {revision[:10]}.')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--base', default='HEAD', help='commit before the lot (default HEAD)')
    try:
        audit(parser.parse_args().base)
    except (OSError, ValueError, subprocess.CalledProcessError) as error:
        sys.exit(f'Specification audit failed. {error}')
