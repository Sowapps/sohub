# @author Florent HAZARD <f.hazard@sowapps.com>
"""Supervise the enrollment pipe and the live driver. Never replay a message."""
import json
import os
import re
import stat
import signal
import sys
import subprocess as sp
import time
import uuid
from pathlib import Path

EMPTY_PIPE = 75
BACKOFF = (1, 2, 4, 8, 15, 20, 30)
RECONNECT = 76


class Interrupted(SystemExit):
    """Stop the local controller but retain an already verified pairing."""


def checkpoint(raw, ledger, until, *, live=False):
    """Only accept one complete frame from the child, never a path from the wire."""
    if not raw.endswith(b'\n') or len(raw)>2048 or raw.count(b'\n')!=1:
        return None
    try:
        data = json.loads(raw)
        if set(data) != {'host','session','contact','instance','recipient','resume_thread','deadline','socket'}:
            return None
        if not re.fullmatch('[a-f0-9]{64}',data['resume_thread']):
            return None
        if not all(re.fullmatch('sh_[0-9a-f]{64}',data[key]) for key in ('host','session')):
            return None
        for key in ('contact','instance','recipient'):
            if str(uuid.UUID(data[key])) != data[key]:
                return None
        if data['deadline'] != time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(until)):
            return None
        socket = data.pop('socket')
        if not isinstance(socket,list) or len(socket)!=2 or not all(type(v) is int and v>=0 for v in socket):
            return None
        path = Path(ledger)/(data['contact']+'.sock')
        try:
            info = path.lstat()
        except FileNotFoundError:
            if live: return None
        else:
            if not stat.S_ISSOCK(info.st_mode) or info.st_uid != os.getuid() or [info.st_dev,info.st_ino] != socket:
                return None
            if not live: path.unlink()
        return json.dumps(data).encode()+b'\n'
    except (ValueError,TypeError,AttributeError,OSError):
        return None


def renew_lease(compose, env, path, verify, previous, packet):
    # A server decision is required for every extension. Keep credentials
    # off argv, the settings file and logs, including on an uncertain retry.
    verify()
    before = path.read_bytes()
    if path.name == 'link.conf':
        fields = before.decode().splitlines()
        if int(fields[-1]) != previous: raise ValueError('Different lease')
    else:
        settings = json.loads(before)
        if settings['until'] != previous: raise ValueError('Different lease')
    try:
        result = sp.run([*compose,'php','scripts/lease.php'],env=env,input=packet,
                        stdout=sp.PIPE,stderr=sp.DEVNULL,timeout=12)
    except (OSError,sp.TimeoutExpired):
        return None
    renewed = previous + 28800
    if result.returncode or result.stdout != f'{renewed}\n'.encode() or time.time() >= previous:
        return None
    verify()
    tmp = path.with_name(str(uuid.uuid4()))
    try:
        with tmp.open('xb') as f:
            os.fchmod(f.fileno(),0o600)
            if path.name == 'link.conf':
                f.write(('\n'.join(fields[:-1]+[str(renewed)])+'\n').encode())
            else:
                f.write((json.dumps(dict(settings,until=renewed),ensure_ascii=False,indent=2)+'\n').encode())
            f.flush()
            os.fsync(f.fileno())
        if path.read_bytes() != before: raise ValueError('Lease settings changed')
        os.replace(tmp,path)
    finally:
        tmp.unlink(missing_ok=True)
    return renewed


def vault(name):
    """A private folder of the user's memory-only file system. It disappears with the host."""
    base = Path('/run/user')/str(os.getuid())
    info = base.lstat()
    if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077 or not _memory(base):
        raise ValueError('No private memory folder')
    for path in (base/'sohub-links', base/'sohub-links'/name):
        path.mkdir(mode=0o700, exist_ok=True)
        info = path.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
            raise ValueError('Private folder required')
    return path


def _memory(path):
    kinds = {row.split()[1]: row.split()[2] for row in Path('/proc/self/mounts').read_text().splitlines()}
    return kinds.get(str(path)) == 'tmpfs'


def keep(folder, frame, name='frame'):
    pending = folder/(name+'.new')
    pending.unlink(missing_ok=True)
    with open(os.open(pending, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600), 'wb') as out:
        out.write(frame)
    os.replace(pending, folder/name)


def forget(folder):
    for name in ('frame', 'frame.new', 'turns', 'target', 'target.new', 'rotation', 'rotation.new'):
        (folder/name).unlink(missing_ok=True)


def recall(folder, ledger, until):
    """The pairing left by a supervisor that died, checked like any other frame. None when it cannot be resumed."""
    try:
        path = folder/'frame'
        info = path.lstat()
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
            return None
        return checkpoint(path.read_bytes(), ledger, until)
    except OSError:
        return None


def supervise(command, env, link, host, messages, monitor, recheck, until, package=None, *, renew=None, resume_turns=None,
              folder=None, wake=None):
    if folder is not None and resume_turns is None:
        # Same content as the anonymous buffer, still in memory only, so that a dead supervisor loses no reply.
        path = folder/'turns'
        if package is None:
            path.unlink(missing_ok=True)
        fd = os.open(path, os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600)
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077 or info.st_nlink != 1:
            os.close(fd)
            raise ValueError('Private turn buffer required')
        retain = False
        try:
            with os.fdopen(fd, 'r+b') as turns:
                return _drive(command, env, link, host, messages, monitor, recheck, until, package, turns.fileno(), renew, folder, wake)
        except (Interrupted, sp.TimeoutExpired):
            # A stalled local probe says nothing about an authorized pairing.
            # The guard still has to revalidate the process, server and frame.
            retain = (folder/'frame').is_file()
            raise
        finally:
            if not retain:
                forget(folder)
    # Only a verified handover of the same running session may retain its
    # anonymous turn buffer. Never load a named file or attach it to an offer.
    if resume_turns is not None:
        info = os.fstat(resume_turns)
        if (not package or not json.loads(package).get('resume_thread') or info.st_uid != os.getuid()
                or info.st_nlink or os.readlink(f'/proc/self/fd/{resume_turns}') != '/memfd:sohub-turns (deleted)'):
            raise ValueError('Not a live turn buffer')
        recheck()
    fd = os.memfd_create('sohub-turns') if resume_turns is None else os.dup(resume_turns)
    with os.fdopen(fd, 'r+b') as turns:
        return _drive(command, env, link, host, messages, monitor, recheck, until, package, turns.fileno(), renew, None, wake)


def _drive(command, env, link, host, messages, monitor, recheck, until, package, turns, renew, folder, wake):
    approved = False
    failures = 0
    last_frame = (folder/'frame').read_bytes() if folder and package and (folder/'frame').is_file() else None
    while True:
        offer = driver = listener = None
        read, write = os.pipe()
        clock, notify = os.pipe()
        hints, pulse = os.pipe() if wake else (None, None)
        retry_wake = 0
        live_frame = b''
        attempt_at = 0
        warned = False
        try:
            if package is None:
                offer = sp.Popen(command, env=env, stdin=sp.PIPE, stdout=sp.PIPE, stderr=messages)
            child = dict(host, SOHUB_RECOVERY_FD=str(write), SOHUB_TURNS_FD=str(turns))
            if folder is not None:
                child['SOHUB_RECOVER_SIGNALS'] = '1'
            if renew:
                child['SOHUB_LEASE_FD'] = str(clock)
            descriptors = [write, turns, clock] if renew else [write, turns]
            if wake:
                child['SOHUB_DISCOVERY_FD'] = str(hints)
                descriptors.append(hints)
            if approved:
                child['SOHUB_DRIVER_HANDOVER'] = '1'
            started = time.monotonic()
            driver = sp.Popen(link, env=child, stdin=offer.stdout if offer else sp.PIPE,
                              pass_fds=descriptors, stdout=messages, stderr=messages)
            os.close(write)
            write = None
            if offer:
                offer.stdout.close()
            else:
                driver.stdin.write(package)
                driver.stdin.close()
                package = None
            os.set_blocking(read,False)
            while driver.poll() is None:
                now = time.time()
                if (folder is not None or wake) and not live_frame:
                    try:
                        live_frame = os.read(read,2049)
                    except BlockingIOError:
                        pass
                    if folder is not None and live_frame and checkpoint(live_frame,link[-3],until,live=True):
                        keep(folder,live_frame)
                monitor()
                if wake and live_frame:
                    if listener and listener.poll() is not None:
                        listener.stdin.close()
                        listener = None
                        retry_wake = time.monotonic() + 15
                    elif not listener and time.monotonic() >= retry_wake:
                        # The optional observer receives only a validated pair, never the frame.
                        retry_wake = time.monotonic() + 15
                        pin = checkpoint(live_frame,link[-3],until,live=True)
                        if pin:
                            try:
                                listener = sp.Popen(wake[0], env=env, stdin=sp.PIPE, stdout=pulse,
                                                    stderr=sp.DEVNULL, bufsize=0)
                                listener.stdin.write(json.dumps([wake[1],json.loads(pin)['contact']]).encode()+b'\n')
                            except OSError:
                                if listener:
                                    listener.stdin.close()
                if renew and now >= attempt_at and 75 < until-now <= 57600:
                    if not live_frame:
                        try:
                            live_frame = os.read(read,2049)
                        except BlockingIOError:
                            pass
                    if live_frame:
                        attempt_at = now + min(60,max(5,(until-now)/4))
                        pin = checkpoint(live_frame,link[-3],until,live=True)
                        next_until = renew(until,pin) if pin else None
                        if next_until:
                            if next_until != until+28800: raise ValueError('Inconsistent extension')
                            until = next_until
                            link[-1] = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(until))
                            live_frame = json.dumps(dict(json.loads(live_frame),deadline=link[-1])).encode()+b'\n'
                            if folder is not None:
                                keep(folder,live_frame)
                            try:
                                os.write(notify, f'{until}\n'.encode())
                            except BrokenPipeError:
                                # The child exited while the server committed.
                                # Its replacement must inherit the NEW deadline.
                                driver.wait(timeout=8)
                                continue
                            warned = False
                            messages.write(b'Continued the verified live pairing.\n')
                            messages.flush()
                        elif not warned:
                            warned = True
                            messages.write(b'Continuation unavailable. Original deadline retained.\n')
                            messages.flush()
                if folder and renew and live_frame and until-now <= 65 and (folder/'frame').is_file():
                    # Preserve the registration before PHP's local deadline expires.
                    # The guard will ask the service for a new pair, never a new grant.
                    raise Interrupted(0)
                time.sleep(1)
            code = driver.returncode
            if code == 0:
                return 0
            os.set_blocking(read,False)
            try:
                raw = live_frame or os.read(read,2049)
            except BlockingIOError:
                return 1
            if code == EMPTY_PIPE and not approved and offer and not raw:
                try:
                    if offer.wait(timeout=8)==0:
                        return 1
                except sp.TimeoutExpired:
                    return 1
                if failures >= len(BACKOFF):
                    return 1
                status = b'Waiting for the web service to return.\n'
            elif code == RECONNECT or code < 0:
                # The child has exited. No second reader can claim a delivery.
                recheck()
                if raw:
                    package = checkpoint(raw,link[-3],until)
                    last_frame = raw if package else None
                elif last_frame and (code < 0 or code == RECONNECT):
                    # Killed before the new child's frame. A different socket
                    # still prevents reuse of the previous registration.
                    package = checkpoint(last_frame,link[-3],until)
                if not package:
                    return 1
                approved = True
                status = b'Reconnecting the same session.\n'
                if time.monotonic()-started >= 60:
                    failures = 0
            else:
                messages.write(b'Local driver exited unsuccessfully.\n')
                return 1 if code == EMPTY_PIPE else code
        finally:
            if wake:
                os.close(hints)
                os.close(pulse)
            if listener:
                listener.stdin.close()
            os.close(clock)
            os.close(notify)
            os.close(read)
            if write is not None:
                os.close(write)
            if offer and offer.stdin:
                offer.stdin.close()
            for process in (driver, offer, listener):
                if process and process.poll() is None:
                    if process is listener:
                        # Allow the container to observe EOF, without delaying a driver stop.
                        try:
                            listener.wait(timeout=2)
                            continue
                        except sp.TimeoutExpired:
                            pass
                    if process is driver and folder is not None and not isinstance(sys.exception(), (Interrupted, sp.TimeoutExpired)):
                        process.send_signal(signal.SIGINT)
                    else:
                        process.terminate()
                    try:
                        process.wait(timeout=8)
                    except sp.TimeoutExpired:
                        process.kill()
                        process.wait(timeout=8)
        delay = BACKOFF[min(failures,len(BACKOFF)-1)]
        if folder and renew and approved and time.time()+delay+65 >= until and (folder/'frame').is_file():
            raise Interrupted(0)
        if time.time()+delay+(0 if approved else 60) >= until:
            return 1
        messages.write(status)
        messages.flush()
        failures += 1
        time.sleep(delay)
        recheck()
