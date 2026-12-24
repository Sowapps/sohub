# @author Florent HAZARD <f.hazard@sowapps.com>
"""Supervise the enrollment pipe and the live driver. Never replay a message."""
import json
import os
import re
import stat
import subprocess as sp
import time
import uuid
from pathlib import Path

EMPTY_PIPE = 75
BACKOFF = (1, 2, 4, 8, 15, 20, 30)
RECONNECT = 76


def checkpoint(raw, ledger, until):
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
            pass
        else:
            if not stat.S_ISSOCK(info.st_mode) or info.st_uid != os.getuid() or [info.st_dev,info.st_ino] != socket:
                return None
            path.unlink()
        return json.dumps(data).encode()+b'\n'
    except (ValueError,TypeError,AttributeError,OSError):
        return None


def supervise(command, env, link, host, messages, monitor, recheck, until, package=None):
    # A new anonymous buffer for this binding only. The offer never inherits it.
    with os.fdopen(os.memfd_create('sohub-turns'), 'w+b') as turns:
        return _drive(command, env, link, host, messages, monitor, recheck, until, package, turns.fileno())


def _drive(command, env, link, host, messages, monitor, recheck, until, package, turns):
    approved = False
    failures = 0
    last_frame = None
    while True:
        offer = driver = None
        read, write = os.pipe()
        try:
            if package is None:
                offer = sp.Popen(command, env=env, stdin=sp.PIPE, stdout=sp.PIPE, stderr=messages)
            child = dict(host, SOHUB_RECOVERY_FD=str(write), SOHUB_TURNS_FD=str(turns))
            if approved:
                child['SOHUB_DRIVER_HANDOVER'] = '1'
            started = time.monotonic()
            driver = sp.Popen(link, env=child, stdin=offer.stdout if offer else sp.PIPE,
                              pass_fds=(write, turns), stdout=messages, stderr=messages)
            os.close(write)
            write = None
            if offer:
                offer.stdout.close()
            else:
                driver.stdin.write(package)
                driver.stdin.close()
                package = None
            while driver.poll() is None:
                monitor()
                time.sleep(1)
            code = driver.returncode
            if code == 0:
                return 0
            os.set_blocking(read,False)
            try:
                raw = os.read(read,2049)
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
                elif last_frame and code < 0:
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
            os.close(read)
            if write is not None:
                os.close(write)
            if offer and offer.stdin:
                offer.stdin.close()
            for process in (driver, offer):
                if process and process.poll() is None:
                    process.terminate()
                    try:
                        process.wait(timeout=8)
                    except sp.TimeoutExpired:
                        process.kill()
                        process.wait(timeout=8)
        delay = BACKOFF[min(failures,len(BACKOFF)-1)]
        if time.time()+delay+(0 if approved else 60) >= until:
            return 1
        messages.write(status)
        messages.flush()
        failures += 1
        time.sleep(delay)
        recheck()
