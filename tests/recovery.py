# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise native archive recovery on private, disposable PostgreSQL clusters."""
import json
import os
from pathlib import Path
import secrets
import subprocess as sp
import tempfile
import time
import uuid

def drill(root):
    source, target, archive, socket = [root / n for n in ('source', 'copy', 'archive', 'socket')]
    socket.mkdir()
    archive.mkdir()
    env = {k: os.environ[k] for k in ('PATH', 'PHPRC', 'PHP_INI_SCAN_DIR', 'LD_LIBRARY_PATH', 'HOME') if k in os.environ}
    env.update(PGHOST=str(socket), PGDATABASE='sohub_drill', LC_ALL='C.UTF-8',
               SOHUB_DSN='pgsql:host='+str(socket)+';dbname=sohub_drill',
               SOHUB_BACKUP_KEY_FILE=str(root / 'key'))
    (root / 'key').write_bytes(secrets.token_bytes(32))
    (root / 'key').chmod(0o600)
    def run(*cmd, expect=0, data=None):
        proc = sp.run(cmd, text=True, capture_output=True, input=data, env=env, timeout=60)
        if proc.returncode != expect:
            raise RuntimeError(str(cmd[:2])+' '+proc.stderr[-380:]+proc.stdout[-160:])
        return proc.stdout.strip()

    def sql(statement):
        return run('psql', '-XAtq', '-v', 'ON_ERROR_STOP=1', '-c', statement)

    def start(path):
        run('pg_ctl', '-D', path, '-l', root / 'pg.log', '-w', '-t', '20', 'start')

    def stop(path):
        run('pg_ctl', '-D', path, '-m', 'fast', '-w', 'stop')

    def wait(check):
        end = time.monotonic() + 15
        while not check():
            if time.monotonic() >= end:
                raise RuntimeError('Timed out waiting for archive or recovery')
            time.sleep(.15)

    run('initdb', '-D', source, '--auth-local=trust', '--auth-host=reject', '--locale=C.UTF-8')
    with (source / 'postgresql.conf').open('a') as f:
        f.write(f"""
listen_addresses = ''
unix_socket_directories = '{socket}'
archive_mode = on
archive_command = 'test ! -f {archive}/%f && cp %p {archive}/%f'
jit = off
""")
    try:
        start(source)
        run('createdb', 'sohub_drill')
        run('php', 'scripts/migrate.php')
        if run('php', 'scripts/recovery.php', 'resume', str(uuid.uuid4()), expect=1):
            raise RuntimeError('Primary accepted recovery')
        actor = str(uuid.uuid4())
        # A committed login in the old copy is withdrawn later.
        sql(f"""BEGIN;
            INSERT INTO installation(id,registration_closed,device_addition_closed)
                VALUES (gen_random_uuid(),false,false);
            INSERT INTO person_access VALUES ('{actor}',true,true);
            INSERT INTO account VALUES ('{actor}','operator@example.org','Operator','fixture');
            INSERT INTO login_session(id,digest,actor_id,deadline)
                VALUES(gen_random_uuid(),'fixture','{actor}',now()+interval '1 hour');
            COMMIT""")
        person, org, second, device, contact, other, conversation, msg, response, context = [
            str(uuid.uuid4()) for _ in range(10)]
        sql(f"""BEGIN;
            INSERT INTO organization(id) VALUES ('{org}'), ('{second}');
            INSERT INTO person_access VALUES ('{person}',true,false);
            INSERT INTO account VALUES ('{person}','closed@example.org','Private name','private hash');
            INSERT INTO membership(organization_id,actor_id)
                SELECT id, '{actor}'::uuid FROM organization UNION ALL SELECT id, '{person}'::uuid FROM organization;
            INSERT INTO organization_administrator SELECT id,'{actor}' FROM organization;
            INSERT INTO device(id,organization_id,owner_id,name) VALUES ('{device}','{org}','{person}','Private phone');
            INSERT INTO contact_point(id,organization_id,device_id,actor_id,name) VALUES
                ('{contact}','{org}','{device}','{person}','Private contact'),
                ('{other}','{org}',null,'{actor}','Other contact');
            INSERT INTO access_context(id,organization_id,actor_id,client_id,session_id,source_id,channel,expires_at)
                VALUES ('{context}','{org}','{person}',gen_random_uuid(),gen_random_uuid(),'{contact}','web',now()+interval '1 hour');
            INSERT INTO web_push(fingerprint,context_id,sealed_endpoint) VALUES ('sample','{context}','private endpoint');
            INSERT INTO message_timing VALUES ('{person}',null,null,'queue',1), ('{person}','{org}','{other}','steer',1),
                ('{actor}',null,null,'queue',1);
            INSERT INTO conversation VALUES ('{conversation}','{org}');
            INSERT INTO message(id,organization_id,conversation_id,request_id,actor_id,client_id,source_id,
                target_id,channel,operation,major,content,expires_at)
                SELECT message_id,'{org}','{conversation}',gen_random_uuid(),author,gen_random_uuid(),src,dest,'web',
                'messages.send',1,jsonb_build_object('type','text','version',1,'text',body),now()+interval '1 hour'
                FROM (VALUES ('{msg}'::uuid,'{person}'::uuid,'{contact}'::uuid,'{other}'::uuid,'private text'),
                    ('{response}','{actor}','{other}','{contact}','other text')) AS rows(message_id,author,src,dest,body);
            UPDATE message SET in_reply_to='{msg}' WHERE id='{response}';
            INSERT INTO delivery(id,organization_id,message_id) VALUES (gen_random_uuid(),'{org}','{msg}');
            INSERT INTO delivery_work(delivery_id) SELECT id FROM delivery;
            COMMIT""")
        def erase(policy, status=1, mode='--apply'):
            return run('php','scripts/erase.php',mode,expect=status,
                       data=json.dumps(dict(actor_id=person,message_retention_days=policy)))
        allowed = {org:0, second:0}
        erase(allowed)
        run('php', 'scripts/backup.php', 'create', root / 'logical')
        run('php', 'scripts/backup.php', 'verify', root / 'logical')
        run('createdb', 'isolated')
        env['PGDATABASE'] = 'isolated'
        run('php', 'scripts/backup.php', 'restore', root / 'logical')
        env['SOHUB_DSN'] = 'pgsql:host='+str(socket)+';dbname=isolated'
        assert sql('SELECT count(*) FROM login_session WHERE revoked_at IS NULL') == '1'
        run('php', 'scripts/health.php', expect=1)
        run('php', 'scripts/worker.php', '--once', expect=1)
        print('Old logical copy held offline')
        env.update(PGDATABASE='sohub_drill', SOHUB_DSN='pgsql:host='+str(socket)+';dbname=sohub_drill')
        run('dropdb','isolated')
        run('pg_basebackup', '-D', target, '-c', 'fast', '-X', 'stream', '--no-password')
        run('pg_verifybackup', target)
        sql('UPDATE login_session SET revoked_at=clock_timestamp()')
        sql(f"UPDATE person_access SET usable=false WHERE actor_id='{person}'")
        for denied in [{}, {org:0}, {org:1, second:0}, {org:-1, second:0}, {org:0, second:False}]:
            erase(denied)
        assert 'Eligible' in erase(allowed,0,'--review')
        assert sql(f"SELECT content->>'text' FROM message WHERE id='{msg}'") == 'private text'
        assert 'Erased' in erase(allowed,0)
        erase(allowed)
        def verify_erasure():
            assert sql(f"SELECT count(*) FROM account WHERE actor_id='{person}'") == '0'
            assert sql(f"SELECT count(*) FROM account WHERE actor_id='{actor}'") == '1'
            assert sql(f"SELECT content->>'text' FROM message WHERE id='{msg}'") == '…'
            assert sql(f"SELECT content->>'text' FROM message WHERE in_reply_to='{msg}'") == 'other text'
            assert sql(f"SELECT count(*) FROM message_timing WHERE actor_id='{person}'") == '0'
            assert sql(f"SELECT count(*) FROM message_timing WHERE actor_id='{actor}'") == '1'
            assert sql("SELECT count(*) FROM web_push") == '0'
            assert sql("SELECT count(*) FROM delivery_work") == '0'
            assert sql("SELECT state FROM delivery") == 'rejected'
            assert sql(f"SELECT ended_at IS NOT NULL AND name='…' FROM contact_point WHERE id='{contact}'") == 't'
        verify_erasure()
        print('Active, partial and held erasure refused. Review preserved data and apply spared other text')
        mark = run('php', 'scripts/recovery.php', 'mark')
        assert str(uuid.UUID(mark)) == mark
        wait(lambda: not list((source/'pg_wal/archive_status').glob('*.ready')))
        stop(source)
        with (target / 'postgresql.conf').open('a') as f:
            f.write(f"""
archive_mode = off
restore_command = 'cp {archive}/%f %p'
recovery_target_name = 'sohub-{mark}'
recovery_target_action = 'pause'
""")
        (target / 'recovery.signal').touch()
        start(target)
        wait(lambda: sql('SELECT pg_get_wal_replay_pause_state()') == 'paused')
        run('php', 'scripts/health.php', expect=1)
        run('php', 'scripts/recovery.php', 'resume', str(uuid.uuid4()), expect=1)
        assert sql('SELECT pg_is_in_recovery()') == 't'
        run('php', 'scripts/recovery.php', 'resume', mark)
        run('php', 'scripts/health.php')
        assert sql('SELECT count(*) FROM login_session WHERE revoked_at IS NULL') == '0'
        assert sql('SELECT count(*) FROM login_session WHERE revoked_at IS NOT NULL') == '1'
        run('php', 'scripts/recovery.php', 'resume', mark, expect=1)
        verify_erasure()
        print('Wrong checkpoint rejected, authorized recovery preserved logout, no second promotion')
    except Exception:
        if (root / 'pg.log').exists():
            print((root / 'pg.log').read_text()[-900:])
        raise
    finally:
        for path in (source, target):
            if (path / 'postmaster.pid').exists():
                stop(path)

if __name__ == '__main__':
    with tempfile.TemporaryDirectory(prefix='sohub-drill-', dir='/tmp') as tmp:
        drill(Path(tmp))
