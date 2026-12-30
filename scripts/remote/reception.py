# @author Florent HAZARD <f.hazard@sowapps.com>
"""Workstation adapter for the negotiated delivery policy. Never take a path from the hub."""
import os
from pathlib import Path
import secrets
import stat

from exchange import check

KINDS = ('text', 'code', 'image', 'form_file')
MODES = ('auto', 'file', 'reference', 'inline', 'refuse')
MAX_BYTES = 8388608


def classify(text):
    source = text.strip(' \t\n\r\0\v')
    lines = source.split('\n')
    fence = lines[0][:3]
    return 'code' if (len(lines) >= 2 and fence in ('~~~', chr(96)*3) and lines[-1] == fence
                      and not any(line.strip(' \t\r\0\v') == fence for line in lines[1:-1])) else 'text'


def policy(page, contact, instance):
    received = page.get('reception')
    check(isinstance(received, dict) and received.get('contact_point_id') == contact
          and received.get('instance') == instance)
    settings = received.get('settings')
    check(isinstance(settings, dict))
    required = {key+suffix for key in KINDS if key != 'code' for suffix in ('', '_limit', '_large')}
    check(required <= settings.keys() <= required | {'code', 'code_limit', 'code_large'})
    for field, value in settings.items():
        check((type(value) is int and 0 <= value <= MAX_BYTES) if field.endswith('_limit') else value in MODES)
    return settings


def explain(settings, kind, size, opening=False, images=True):
    check(kind in KINDS and type(size) is int and 0 <= size <= MAX_BYTES)
    fallback = 'text' if kind == 'code' else kind
    limit = settings.get(kind+'_limit', settings[fallback+'_limit'])
    suffix = '_large' if size > limit else ''
    key = kind+suffix if kind+suffix in settings else fallback+suffix
    supported = ['inline','file']
    if kind == 'form_file':
        supported = ['file','inline'] if size <= 65536 else ['file']
    if not opening:
        supported.append('reference')
    if kind == 'image' and not images:
        supported = []
    requested = settings[key]
    auto = requested == 'auto' or (requested == 'reference' and opening)
    mode = supported[0] if auto and supported else requested if requested in supported else 'refuse'
    return dict(kind=kind, bytes=size, limit=limit, key=key, requested=requested, mode=mode, supported=supported)


class Transfer:
    """Hold the directory and file descriptors until expiry. Never unlink a replacement."""

    def __init__(self, path, body, extension):
        default = path is None
        path = Path('/tmp') if default else path
        check(path.is_absolute() and path.resolve(strict=True) == path)
        self.directory = os.open(path, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        self.fd = None
        try:
            info = os.fstat(self.directory)
            check(bool(info.st_mode & stat.S_ISVTX) if default else
                  info.st_uid == os.geteuid() and stat.S_IMODE(info.st_mode) == 0o700)
            self.leaf = 'sohub-'+secrets.token_hex(16)+'.'+extension
            self.name = str(path/self.leaf)
            self.fd = os.open(self.leaf, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW,
                              0o600, dir_fd=self.directory)
            with os.fdopen(os.dup(self.fd), 'wb') as stream:
                check(stream.write(body) == len(body))
            check(os.path.samestat(info, path.stat(follow_symlinks=False)) and
                  os.path.samestat(os.fstat(self.fd), os.stat(self.name, follow_symlinks=False)))
        except BaseException:
            self.close()
            raise

    def close(self):
        if self.directory is None:
            return
        try:
            if self.fd is not None:
                item = os.stat(self.leaf, dir_fd=self.directory, follow_symlinks=False)
                if os.path.samestat(item, os.fstat(self.fd)):
                    os.unlink(self.leaf, dir_fd=self.directory)
        except FileNotFoundError:
            pass
        finally:
            if self.fd is not None:
                os.close(self.fd)
            os.close(self.directory)
            self.directory = self.fd = None
