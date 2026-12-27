# @author Florent HAZARD <f.hazard@sowapps.com>
"""Forge observer integration. Disposable database, validated private pipe, no credentials or Docker."""
import json
import os
from pathlib import Path
import runpy
import select
import socket
import subprocess as sp
import sys
import tempfile
import time
import uuid


def new_id():
    return str(uuid.uuid4())


def query(sql):
    return sp.check_output(['psql', '-XAtq', '-v', 'ON_ERROR_STOP=1', '-d', 'sohub_test', '-c', sql], text=True).strip()


def relay():
    folder, organization, deadline = sys.argv[1:]
    previous = sys.stdin.buffer.readline()
    point = new_id() if previous == b'fixture\n' else json.loads(previous)['contact']
    pipe = int(os.environ['SOHUB_DISCOVERY_FD'])
    with socket.socket(socket.AF_UNIX) as registration:
        path = Path(folder)/(point+'.sock')
        registration.bind(str(path))
        info = path.stat()
        frame = dict(contact=point, instance=new_id(), recipient=new_id(), host='sh_'+'0'*64,
                     session='sh_'+'1'*64, resume_thread='a'*64, socket=[info.st_dev, info.st_ino], deadline=deadline)
        os.write(int(os.environ['SOHUB_RECOVERY_FD']), json.dumps(frame).encode()+b'\n')
        if previous == b'fixture\n':
            # The first listener exits. During backoff the relay remains alive.
            assert not select.select([pipe], [], [], 5)[0]
            assert select.select([pipe], [], [], 20)[0] and os.read(pipe, 1024) == b'!'
            print('Listener restored after an outage. Restarting only the relay.', flush=True)
            sys.exit(76)
        # A first fresh poll closes the registration gap.
        assert select.select([pipe], [], [], 5)[0] and os.read(pipe, 1024) == b'!'
        assert query("SELECT count(*) FROM pg_stat_activity WHERE application_name='sohub-delivery-wake'") == '1'
        notify = "SELECT sohub_signal_points('{}','{}','{}');"
        query(notify.format(new_id(), point, new_id())+notify.format(organization, new_id(), new_id()))
        assert not select.select([pipe], [], [], .25)[0], 'Another binding caused traffic'
        # A rolled back change must not wake discovery.
        statement = notify.format(organization, new_id(), point)
        query("BEGIN;"+statement+"ROLLBACK;")
        assert not select.select([pipe], [], [], .25)[0]
        samples = []
        for _ in range(20):
            before = time.monotonic()
            query(statement)
            assert select.select([pipe], [], [], 1)[0] and os.read(pipe, 1024) == b'!'
            samples.append(round((time.monotonic()-before)*1000))
        print('Committed change to private pipe including psql startup (ms)', samples)


if sys.argv[1:2] == ['--observer']:
    marker = Path(sys.argv[2])/'attempts'
    if not marker.exists():
        marker.touch()
        sys.exit(1)
    os.execlp('php', 'php', 'scripts/delivery-wake.php')
elif len(sys.argv) == 4:
    relay()
    sys.exit(0)

assert len(sys.argv) == 1
with tempfile.TemporaryDirectory(prefix='sohub-wake-') as name:
    db = Path(name)/'db'
    os.environ.update(PGHOST=name, SOHUB_DSN='pgsql:host='+name+';dbname=sohub_test')
    sp.run(['initdb', '-D', db, '--auth-local=trust', '--auth-host=reject', '--locale=C.UTF-8'],
           check=True, stdout=sp.DEVNULL)
    control = ['pg_ctl', '-D', db, '-w']
    sp.run([*control, '-o', "-c listen_addresses='' -k "+name, '-l', Path(name)/'server.log', 'start'], check=True)
    try:
        sp.run(['createdb', 'sohub_test'], check=True)
        query('CREATE TABLE message(dummy uuid); CREATE TABLE delivery(state text, revision bigint);')
        query(Path('database/027_realtime.sql').read_text())
        supervise = runpy.run_path('scripts/dev/driver.py')['supervise']
        org = new_id()
        until = int(time.time()) + 600
        command = [sys.executable, '-IB', __file__, name, org, time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(until))]
        observer = [sys.executable, '-IB', __file__, '--observer', name]
        assert supervise([], os.environ, command, os.environ, sys.stderr.buffer, lambda: None, lambda: None,
                         until, b'fixture\n', wake=(observer, org)) == 0
        assert query("SELECT count(*) FROM pg_stat_activity WHERE application_name='sohub-delivery-wake'") == '0'
        print('Foreign contacts, rollback, private frame, commit and retirement passed.')
    finally:
        sp.run([*control, '-m', 'fast', 'stop'], check=True)
