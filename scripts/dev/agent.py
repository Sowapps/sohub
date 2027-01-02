#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check the calling agent's paired channel or publish through its existing private MCP link."""
import base64
import datetime
import hashlib
import json
import os
from pathlib import Path
import runpy
import shutil
import socket
import stat
import subprocess as sp
import sys
import time
import uuid

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
MAIN = runpy.run_path(str(HERE/'forge-link.py'))
LINKS = runpy.run_path(str(HERE/'links.py'))
EXCHANGE = runpy.run_path(str(HERE.parent/'remote/exchange.py'))
GUIDE = ROOT/'docs/agent.md'
# Set for calls from the MCP bridge, which a client or its daemon launches on its own.
MCP = False


def parent_of(pid):
    return int(Path('/proc',str(pid),'stat').read_text().rpartition(')')[2].split()[1])


def parents():
    pid = os.getppid()
    found = set()
    while pid > 1 and pid not in found and len(found) < 64:
        found.add(pid)
        try:
            pid = parent_of(pid)
        except FileNotFoundError:
            break
    return found


def nearest_client():
    """The closest client above this process. A nested client or a daemon must not borrow an outer pairing."""
    pid = os.getppid()
    for _ in range(64):
        if pid <= 1:
            break
        binary = Path(os.readlink('/proc/%d/exe' % pid).removesuffix(' (deleted)'))
        if binary.name in ('codex','claude') or binary.parent == Path.home()/'.local/share/claude/versions':
            return pid
        pid = parent_of(pid)
    raise ValueError('No client ancestor')


def candidates():
    try:
        if MAIN['active']():
            check = MAIN['CHECKS']
            pin = check['check_target'](allow_paused=True)
            yield pin, MAIN['PRIVATE']/'ledger', check['binding']()[3], 'codex'
    except (OSError,ValueError,sp.SubprocessError):
        pass
    for directory in LINKS['BASE'].glob('*'):
        try:
            cfg = LINKS['load'](directory.name)
            if LINKS['state'](directory.name) == 'registered':
                yield LINKS['identity'](cfg), directory/'ledger', cfg['log'], cfg['client']
        except (OSError,ValueError,sp.SubprocessError):
            continue


def workstation(folder, tree):
    """No Forge profile or credentials. The selected owner-only directory must have one live relay."""
    ledger = Path(folder)
    if not ledger.is_absolute() or ledger.resolve() != ledger:
        raise ValueError('Direct ledger required')
    LINKS['owned'](ledger, stat.S_ISDIR, 0o700)
    listening = LINKS['listening']()
    endpoint, = [item for item in ledger.glob('*.sock') if str(item) in listening]
    info = LINKS['owned'](endpoint, stat.S_ISSOCK)
    route = endpoint.with_suffix('.sock.route')
    metadata = LINKS['owned'](route, stat.S_ISREG, 0o600)
    if metadata.st_nlink != 1 or metadata.st_size > 1024:
        raise ValueError()
    record = json.loads(route.read_text())
    pid, client = record['pid'], record['client']
    contact = LINKS['uuid_of'](endpoint.stem)
    thread = LINKS['uuid_of'](record['thread'])
    if (client not in ('codex', 'claude') or type(pid) is not int or pid not in tree
            or pid != nearest_client() or record['start'] != LINKS['proc'](pid)[21]
            or record['contact'] != contact or record['socket'] != [info.st_dev, info.st_ino]
            or (client == 'codex' and os.getenv('CODEX_THREAD_ID', thread) != thread)):
        raise ValueError('Different workstation session')
    pin = (info.st_dev, info.st_ino, thread, record['start'], record['channel'], pid)
    return ledger, contact, client, pin


def resolve():
    tree = parents()
    if 'SOHUB_REMOTE_LEDGER' in os.environ:
        return workstation(os.environ['SOHUB_REMOTE_LEDGER'], tree)
    pin, ledger, log, client = select(tree)
    if MCP and int(pin[5]) != nearest_client():
        raise ValueError('Another client hosts this bridge')
    if client == 'codex':
        thread = Path(log).stem[-36:]
        if os.getenv('CODEX_THREAD_ID',thread) != thread:
            raise ValueError('Different thread')
    LINKS['owned'](ledger,stat.S_ISDIR)
    # A relay that died leaves its socket behind. Only a listening one can publish.
    heard = LINKS['listening']()
    socket, = [item for item in ledger.glob('*.sock') if str(item) in heard]
    if socket.is_symlink() or not socket.is_socket() or socket.stat().st_uid != os.getuid():
        raise ValueError('No publisher')
    return ledger, LINKS['uuid_of'](socket.stem), client, pin


def select(tree):
    bound, = [item for item in candidates() if int(item[0][5]) in tree]
    return bound


def proposal(raw):
    """Keep the plan and any read-only reason intact for clients without the card."""
    plan = json.loads(raw.decode('utf-8'))
    extra = {}
    if isinstance(plan,dict) and 'plan' in plan:
        if set(plan)-{'plan','message','reply','images'}:
            raise ValueError('Unexpected proposal fields')
        extra, plan = plan, plan['plan']
        if 'message' in extra and (not isinstance(extra['message'],str) or not extra['message'].strip()):
            raise ValueError('Empty report')
        if 'reply' in extra:
            LINKS['uuid_of'](extra['reply'])
        if 'images' in extra:
            images = extra['images']
            if ('reply' not in extra or not isinstance(images,list) or not 1 <= len(images) <= 4
                    or len({LINKS['uuid_of'](image) for image in images}) != len(images)):
                raise ValueError('Expected distinct image IDs from the original message')
    form, fallback = EXCHANGE['proposal'](plan, extra.get('message'))
    body = dict(text=extra.get('message',fallback),form=form)
    if extra:
        body['caption'] = 'message' in extra
        body.update({key:extra[key] for key in ('reply','images') if key in extra})
    return json.dumps(body,ensure_ascii=False).encode()


def dialogue(ledger, contact, data, request=None, expires=None, *, verified=None):
    if not isinstance(data, dict):
        raise ValueError()
    writing = request is not None
    if writing:
        if not {'dialogue_id','text'} <= set(data) <= {'dialogue_id','text','in_reply_to'}:
            raise ValueError()
        if not isinstance(data['text'],str) or not data['text'].strip():
            raise ValueError()
        for key in ('dialogue_id','in_reply_to'):
            if key in data:
                if not isinstance(data[key],str):
                    raise ValueError()
                LINKS['uuid_of'](data[key])
    if not writing and verified is None:
        raise ValueError()
    arguments = dict(request_id=request, expires_at=expires, input=data) if writing else EXCHANGE['peer_query'](data)
    wire = json.dumps(dict(contact=contact, peer='send' if writing else 'list', arguments=arguments),
                      ensure_ascii=False).encode()+b'\n'
    return exchange(ledger, contact, wire, {'id'} if writing else None,
                    peer_read=None if writing else (arguments, verified))


def finish_interaction(ledger, contact, data, request, expires):
    if (not isinstance(data, dict) or set(data) != {'message_id', 'resolution'}
            or data['resolution'] not in ('handled', 'closed')):
        raise ValueError()
    LINKS['uuid_of'](data['message_id'])
    intent = dict(request_id=request, expires_at=expires, input=data)
    wire = json.dumps(dict(contact=contact, resolve=intent)).encode()+b'\n'
    return exchange(ledger, contact, wire, {'id','resolution'}, data)


def task(ledger, contact, kind, data, request=None, expires=None):
    intent = EXCHANGE['task_request'](kind,data,request,expires)
    wire = json.dumps(dict(contact=contact,task=kind,arguments=intent),ensure_ascii=False).encode()+b'\n'
    return exchange(ledger,contact,wire,None,task_call=(kind,intent))


def reaction(ledger, contact, kind, data):
    intent = EXCHANGE['reaction_request'](kind, data)
    wire = json.dumps(dict(contact=contact, reaction=kind, arguments=intent), ensure_ascii=False).encode()+b'\n'
    return exchange(ledger, contact, wire, None, reaction_call=intent)


def photo_fields(pairs):
    fields = dict(pairs)
    if len(fields) != len(pairs):
        raise ValueError()
    return fields


def checked_file(path, digest, maximum):
    """Only the pinned relay supplies a path. Never follow a substituted leaf."""
    if not isinstance(path, str) or not Path(path).is_absolute():
        raise ValueError()
    with open(path, 'rb', opener=lambda name, flags: os.open(name, flags | os.O_NONBLOCK | os.O_NOFOLLOW)) as source:
        info = os.fstat(source.fileno())
        if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or stat.S_IMODE(info.st_mode) != 0o600
                or info.st_nlink != 1 or not 0 < info.st_size <= maximum):
            raise ValueError()
        body = source.read(info.st_size + 1)
    if len(body) != info.st_size or hashlib.sha256(body).hexdigest() != digest:
        raise ValueError()
    return body


def checked_data(answer, maximum):
    if not isinstance(answer['data'], str):
        raise ValueError()
    body = base64.b64decode(answer['data'], validate=True)
    if not 0 < len(body) <= maximum or hashlib.sha256(body).hexdigest() != answer['digest']:
        raise ValueError()
    return body


def photo_content(answer, message_id, image_id):
    """A legacy path is internal. Only a file explicitly selected by the relay may be shown."""
    if (not isinstance(answer, dict) or answer.get('id') != message_id or answer.get('image_id') != image_id):
        raise ValueError()
    fields = {'id', 'image_id', 'digest'}
    if set(answer) == fields | {'data', 'extension'}:
        body = checked_data(answer, 8388608)
        extension = answer['extension']
    elif set(answer) == fields | {'path'} or (set(answer) == fields | {'path', 'mode'} and answer['mode'] == 'file'):
        body = checked_file(answer['path'], answer['digest'], 8388608)
        extension = Path(answer['path']).suffix.lower()[1:]
    else:
        raise ValueError()
    media = {'png':'image/png', 'jpg':'image/jpeg', 'jpeg':'image/jpeg', 'webp':'image/webp'}.get(extension)
    if not media:
        raise ValueError()
    if answer.get('mode') == 'file':
        return json.dumps(answer)
    return json.dumps(dict(mimeType=media, data=base64.b64encode(body).decode('ascii')))


def private_reader(binding, check, receipt):
    """Pin the client, routing receipt and socket across a blocking private read."""
    ledger, contact = binding[:2]
    endpoint = ledger/(contact+'.sock')
    original = LINKS['owned'](endpoint, stat.S_ISSOCK)

    def verified():
        LINKS['owned'](check, stat.S_ISREG, 0o600)
        return (resolve() == binding and json.loads(check.read_text()) == receipt
                and os.path.samestat(original, LINKS['owned'](endpoint, stat.S_ISSOCK)))

    if not verified():
        raise ValueError()
    return endpoint, verified


def remind_author(binding, check, receipt):
    """Best effort after a verified tool result. Never change its outcome or notify the phone."""
    try:
        endpoint, verified = private_reader(binding,check,receipt)
        wire = dict(contact=binding[1], task='tasks', arguments={'work':True})
        with socket.socket(socket.AF_UNIX) as channel:
            channel.settimeout(1)
            channel.connect(str(endpoint))
            channel.sendall(json.dumps(wire).encode()+b'\n')
            with channel.makefile('rb') as reply:
                line = reply.readline(131073)
        if line.endswith(b'\n') and len(line)<=131072 and verified():
            hint = EXCHANGE['reminder_text'](json.loads(line))
            if hint:
                print(hint)
    except (OSError,ValueError,TypeError,KeyError,RecursionError,sp.SubprocessError):
        pass


def saved_captures(endpoint, verified, contact, process, request, image):
    """Wait in the tool process, releasing the shared relay between observations."""
    wire = json.dumps(dict(contact=contact, process=process, capture_request=request, image_id=image)).encode()+b'\n'
    until = time.monotonic() + 18
    while time.monotonic() < until and verified():
        with socket.socket(socket.AF_UNIX) as channel:
            channel.settimeout(4)
            channel.connect(str(endpoint))
            channel.sendall(wire)
            with channel.makefile('rb') as reply:
                line = reply.readline(1400000)
        if not line.endswith(b'\n'):
            raise ValueError()
        answer = json.loads(line.decode(), object_pairs_hook=photo_fields)
        if answer == {'status':'pending'}:
            time.sleep(1.5)
            continue
        if not isinstance(answer, dict) or answer.get('status') != 'ready' or not verified():
            raise ValueError()
        if image is None:
            items = answer['items']
            if not isinstance(items, list) or len(items) > 50:
                raise ValueError()
            for item in items:
                if (not isinstance(item, dict) or set(item) != {'id','at'} or type(item['at']) is not int
                        or not 0 < item['at'] < 10**14 or EXCHANGE['identifier'](item['id']) != item['id']):
                    raise ValueError()
            print(json.dumps(dict(items=items)), flush=True)
        else:
            print(json.dumps(dict(mimeType='image/png', data=answer['data'])), flush=True)
        return 0
    raise ValueError()


def permission_evidence(binding, check, receipt):
    """Local evidence after remote binding verification. No message receipt or command replay."""
    _, contact, _, pin = binding
    endpoint, verified = private_reader(binding, check, receipt)
    pid = int(pin[5])
    query = dict(contact=contact, process=[pid, LINKS['proc'](pid)[21]], permission='latest')
    with socket.socket(socket.AF_UNIX) as channel:
        channel.settimeout(5)
        channel.connect(str(endpoint))
        channel.sendall(json.dumps(query).encode()+b'\n')
        with channel.makefile('rb') as reply:
            line = reply.readline(513)
    if not line.endswith(b'\n') or len(line)>512:
        raise ValueError()
    answer = json.loads(line.decode(), object_pairs_hook=photo_fields)
    if not isinstance(answer,dict) or set(answer) != {'permission'} or not verified():
        raise ValueError()
    row = answer['permission']
    if row is not None:
        if (not isinstance(row,dict) or set(row) != {'at_ms','choice','key','signal','observation','report'}
                or type(row['at_ms']) is not int or not 0 < row['at_ms'] < 10**14
                or type(row['choice']) is not int or not 1 <= row['choice'] <= 9
                or (row['key'] is not None and (type(row['key']) is not int or row['key'] != row['choice']))
                or row['signal'] not in (None,'key_attempt','tmux_accepted','tmux_refused','tmux_unknown')
                or row['observation'] not in (None,'not_sent','unconfirmed','editor_observed',
                                              'identical_menu','different_menu','successor_menu')
                or row['report'] not in (None,'reported','report_lost')):
            raise ValueError()
    print(json.dumps(answer), flush=True)
    return 0


def incoming(binding, check, receipt, message_id, page=None, *, image_id=None, saved=False, structured=True,
             references=True, simulation=None):
    """Keep the socket until the original has passed the second pin check."""
    ledger, contact, client, pin = binding
    pid = int(pin[5])
    process = [pid, LINKS['proc'](pid)[21]]
    endpoint, verified = private_reader(binding, check, receipt)
    if saved:
        return saved_captures(endpoint, verified, contact, process, message_id, image_id)
    selector = dict(page=page) if image_id is None else dict(image_id=image_id)
    if image_id is None and references:
        selector['references'] = True
    if page == 1 and structured:
        selector['structured'] = True
    if simulation:
        selector = dict(reception=simulation[0], bytes=simulation[1])
    else:
        selector['message_id'] = message_id
    wire = json.dumps(dict(contact=contact, process=process, **selector)).encode()+b'\n'
    with socket.socket(socket.AF_UNIX) as channel:
        channel.settimeout(15)
        channel.connect(str(endpoint))
        channel.sendall(wire)
        with channel.makefile('rb') as reply:
            maximum = 11200000 if image_id is not None else 131072
            line = reply.readline(maximum + 1)
        if not line and ('references' in selector or 'structured' in selector) and verified():
            # A pre-upgrade publisher closes on an unknown selector. Never retry a partial result.
            return incoming(binding, check, receipt, message_id, page, structured=references, references=False)
        if not line.endswith(b'\n') or len(line) > maximum:
            raise ValueError()
        if simulation:
            answer = json.loads(line.decode(), object_pairs_hook=photo_fields)
            if (not isinstance(answer, dict) or set(answer) != {'kind','bytes','limit','key','requested','mode','supported'}
                    or (answer['kind'], answer['bytes']) != simulation or not verified()):
                raise ValueError()
            print(json.dumps(answer), flush=True)
            return 0
        if image_id is not None:
            answer = json.loads(line.decode(), object_pairs_hook=photo_fields)
            output = photo_content(answer, message_id, image_id)
            if not verified():
                raise ValueError()
            print(output, flush=True)
            return 0
        answer = json.loads(line.decode(), object_pairs_hook=photo_fields)
        if (not isinstance(answer, dict) or set(answer) != {'id', 'messages', 'page', 'pages'}
                or answer['id'] != message_id or type(answer['page']) is not int or answer['page'] != page
                or type(answer['pages']) is not int or not 1 <= page <= answer['pages'] <= 5):
            raise ValueError()
        items = answer['messages']
        if not isinstance(items, list) or not 1 <= len(items) <= 5:
            raise ValueError()
        seen = set()
        for item in items:
            fields = {'id', 'images'}
            if isinstance(item, dict) and 'file' in item:
                file = item['file']
                if not isinstance(file, dict) or set(file) != {'path', 'digest'}:
                    raise ValueError()
                checked_file(file['path'], file['digest'], 4096)
                fields.add('file')
            elif isinstance(item, dict) and isinstance(item.get('text'), str) and item['text']:
                fields.add('text')
            else:
                raise ValueError()
            if isinstance(item, dict) and 'reply_context' in item:
                context = item['reply_context']
                if ('references' not in selector or not isinstance(context, dict) or set(context) - {'id', 'excerpt'}
                        or EXCHANGE['identifier'](context.get('id')) == item.get('id')
                        or item.get('in_reply_to', context['id']) != context['id']):
                    raise ValueError()
                if 'excerpt' in context:
                    EXCHANGE['line'](context['excerpt'], 73)
                fields.add('reply_context')
            if isinstance(item, dict) and 'answers' in item:
                if 'structured' not in selector or len(items) != 1 or item.get('images') != [] or 'documents' in item:
                    raise ValueError()
                EXCHANGE['form_answer'](message_id, item.get('in_reply_to'), item['answers'])
                fields |= {'in_reply_to', 'answers'}
            if 'documents' in item:
                EXCHANGE['document_ids'](item['documents'], item['images'])
                fields.add('documents')
            if (not isinstance(item, dict) or set(item) != fields
                    or EXCHANGE['identifier'](item['id']) in seen or not isinstance(item['images'], list)):
                raise ValueError()
            seen.add(item['id'])
            for image in item['images']:
                EXCHANGE['identifier'](image)
        if ((page == 1 and items[0]['id'] != message_id) or sum(len(item.get('text','').encode()) for item in items) > 4096
                or sum(len(item['images']) + len(item.get('documents', ())) for item in items) > 4 or not verified()):
            raise ValueError()
        print(json.dumps(answer, ensure_ascii=False), flush=True)
        channel.sendall(f'{message_id}/{page}\n'.encode())
    return 0


def exchange(ledger, contact, wire, expected, resolved=None, download=None, task_call=None, reaction_call=None,
             peer_read=None):
    if len(wire) >= 65535:
        raise ValueError()
    with socket.socket(socket.AF_UNIX) as channel:
        channel.settimeout(15)
        channel.connect(str(ledger/(contact+'.sock')))
        channel.sendall(wire)
        with channel.makefile('rb') as reply:
            line = reply.readline(131073)
    if not line.endswith(b'\n') or len(line)>131072:
        raise ValueError()
    if line == b'stop\n':
        if reaction_call:
            print(EXCHANGE['REACTION_UNKNOWN'], file=sys.stderr)
            return 3
        if download:
            print('File unavailable for this session.', file=sys.stderr)
            return 3
        if task_call:
            print('Task operation unconfirmed. Verify the task. Do not execute or replay.',file=sys.stderr)
            return 3
        print('Closure refused or already decided.' if resolved else 'Dialogue unavailable or refused. Check the grant with sohub_peers before retrying.',file=sys.stderr)
        return 3
    if line.startswith(b'wait ') and line[5:-1].isdigit():
        print('Rate limited. Wait',int(line[5:-1]),'seconds and check the original deadline.',file=sys.stderr)
        return 3
    answer = json.loads(line)
    if peer_read is not None:
        peer_query, verified = peer_read
        EXCHANGE['dialogue_page'](answer, contact, peer_query)
        if not verified():
            raise ValueError()
        print(json.dumps(answer, ensure_ascii=False), flush=True)
        return 0
    if reaction_call:
        EXCHANGE['reaction_receipt'](reaction_call, answer)
        print(json.dumps(answer, ensure_ascii=False))
        return 0
    if task_call:
        EXCHANGE['task_receipt'](*task_call,answer)
        print(json.dumps(answer,ensure_ascii=False))
        return 0
    if download and isinstance(answer, dict) and 'data' in answer:
        expected = {'id','name','media','digest','size','data'}
    if not isinstance(answer,dict) or set(answer)!=expected:
        raise ValueError()
    if resolved and (answer['id']!=resolved['message_id'] or answer['resolution']!=resolved['resolution']):
        raise ValueError()
    if 'id' in expected:
        LINKS['uuid_of'](answer['id'])
    if download:
        file_id, verified, message = download
        if answer['id'] != file_id or not verified():
            raise ValueError()
        if (answer['media'] == 'application/octet-stream') != (message is not None):
            raise ValueError()
        if message is not None:
            EXCHANGE['attachment_name'](answer['name'], 200)
        body = checked_data(answer, 65536) if 'data' in answer else checked_file(answer['path'], answer['digest'], 8388608)
        if len(body) != answer['size'] or not verified():
            raise ValueError()
    print(json.dumps(answer,ensure_ascii=False))
    return 0


def main(args):
    if args == ['startup']:
        print('When a [SoHub UUID] request arrives, read',GUIDE)
        print('Check sohub_status then sohub_route. For approved long mobile tasks use sohub_start once.')
        print('Answer ordinary terminal messages normally. The matching final is automatic.')
        print(EXCHANGE['TERMINAL_PLAN'])
        return 0
    ledger, contact, client, pin = resolve()
    directory = ledger if 'SOHUB_REMOTE_LEDGER' in os.environ else ledger.parent
    check = directory / ('agent-'+contact+'.json')
    receipt = {'client':client,'contact':contact,'process':list(pin),'guide':GUIDE.stat().st_mtime_ns}
    channel = 'SOHUB_REMOTE_LEDGER' in os.environ and pin[4] is True
    if args == ['status']:
        confirmed = False
        if check.exists():
            LINKS['owned'](check,stat.S_ISREG,0o600)
            confirmed = json.loads(check.read_text()) == receipt
        print(client, 'foreground binding and local publisher found.')
        # Only the process-verified MCP client needs its own contact to confirm the route.
        if MCP:
            print('Paired contact:', contact)
        print('Channel requests require an explicit linked reply. Separate update routing' if channel
              else 'Final reply automatic on a matching turn. Separate update routing',
              'confirmed.' if confirmed else 'requires the local check.')
        if MCP:
            print('Read', GUIDE, 'and confirm this contact with sohub_route using final=' + ('post.' if channel else 'automatic.'))
        print(EXCHANGE['CHANNEL_PLAN' if channel else 'TERMINAL_PLAN'])
        return 0
    if args == ['check']:
        print(client, 'paired contact', contact)
        print('Channel reply mode requires confirm CONTACT post post.' if channel else
              'Confirm locally with confirm CONTACT FINAL UPDATE. Choose automatic or post for FINAL, and post or duplicate for a separate authorized UPDATE.')
        return 0
    if args == ['confirm',contact,'post' if channel else 'automatic','post']:
        if resolve() != (ledger,contact,client,pin):
            raise ValueError()
        tmp = check.with_suffix('.'+str(uuid.uuid4()))
        with tmp.open('x') as out:
            json.dump(receipt,out)
        os.replace(tmp,check)
        print('Routing confirmed for this process and contact. No message sent.')
        if MCP:
            remind_author((ledger,contact,client,pin),check,receipt)
        return 0
    if MCP and not channel and args == ['permission',contact]:
        return permission_evidence((ledger,contact,client,pin), check, receipt)
    if MCP and not channel and len(args) == 4 and args[:2] == ['reception', contact]:
        return incoming((ledger,contact,client,pin), check, receipt, None, simulation=(args[2], int(args[3])))
    if MCP and not channel and len(args) == 4 and args[:2] == ['message', contact] and args[3] in ('1','2','3','4','5'):
        return incoming((ledger,contact,client,pin), check, receipt, EXCHANGE['identifier'](args[2]), int(args[3]))
    if MCP and not channel and len(args) == 4 and args[:2] == ['captures', contact]:
        image = None if args[3] == 'list' else EXCHANGE['identifier'](args[3])
        return incoming((ledger,contact,client,pin), check, receipt, EXCHANGE['identifier'](args[2]),
                        image_id=image, saved=True)
    if MCP and not channel and len(args) == 4 and args[:2] == ['photo', contact]:
        return incoming((ledger,contact,client,pin), check, receipt, EXCHANGE['identifier'](args[2]),
                        image_id=EXCHANGE['identifier'](args[3]))
    document = len(args) == 4 and args[:2] == ['document',contact]
    if document or (len(args) == 3 and args[:2] == ['form-file',contact]):
        file_id = EXCHANGE['identifier'](args[2])
        _, verified = private_reader((ledger,contact,client,pin), check, receipt)
        request = dict(contact=contact, form_file=file_id)
        message = None
        if document:
            message = request['document_message'] = EXCHANGE['identifier'](args[3])
        if MCP and not channel:
            pid = int(pin[5])
            request['process'] = [pid, LINKS['proc'](pid)[21]]
        wire = json.dumps(request).encode()+b'\n'
        return exchange(ledger, contact, wire, {'id','name','media','digest','size','path','until'},
                        download=(file_id, verified, message))
    if args == ['peers',contact]:
        data = json.loads(sys.stdin.buffer.read(512))
        _, verified = private_reader((ledger,contact,client,pin), check, receipt)
        return dialogue(ledger,contact,data,verified=verified)
    reacting = len(args) == 2 and args[0] in EXCHANGE['REACTION_ROUTES'] and args[1] == contact
    if (reacting or args==['tasks',contact] or (len(args)==4 and args[0] in ('declare','task-update') and args[1]==contact)):
        LINKS['owned'](check,stat.S_ISREG,0o600)
        raw = sys.stdin.buffer.read(65536)
        if (len(raw)>=65536 or json.loads(check.read_text()) != receipt
                or resolve() != (ledger,contact,client,pin)):
            raise ValueError()
        if reacting:
            return reaction(ledger, contact, args[0], json.loads(raw))
        return task(ledger,contact,args[0],json.loads(raw),*args[2:])
    closing = len(args)==4 and args[:2]==['resolve',contact]
    writing = len(args)==4 and args[:2]==['peer-send',contact]
    question = len(args)==4 and args[:2]==['question',contact]
    actions = len(args)==4 and args[:2]==['actions',contact]
    operation = len(args)==4 and args[:2]==['operation',contact]
    tree = len(args)==4 and args[:2]==['tree',contact]
    starting = len(args)==4 and args[:2]==['start',contact]
    planning = len(args)==4 and args[:2]==['plan',contact]
    # A fifth argument identifies an incoming channel message or continues our own update.
    reply = LINKS['uuid_of'](args[4]) if len(args)==5 and args[0]=='post' else None
    if len(args)!=(5 if reply else 4) or (not any((closing, starting, planning, writing, question, actions, operation, tree)) and args[:2]!=['post',contact]) or sys.stdin.isatty():
        raise ValueError()
    request = LINKS['uuid_of'](args[2])
    expires = datetime.datetime.strptime(args[3],'%Y-%m-%dT%H:%M:%SZ').replace(tzinfo=datetime.timezone.utc)
    # Validate a question's duration against its form before dispatch.
    now = time.time()
    if not now < expires.timestamp() <= now + (86400 if planning or question or actions else 300):
        raise ValueError()
    LINKS['owned'](check,stat.S_ISREG,0o600)
    if json.loads(check.read_text()) != receipt:
        raise ValueError()
    # The operation wrapper and JSON escapes must leave the entire text allowance available.
    limit = 65534 if operation or tree else 16384
    body = sys.stdin.buffer.read(limit+1)
    if starting:
        # Keep the original text and key stable on an identical MCP retry.
        # The calling agent supplies the operator-facing objective and estimate.
        title, separator, estimate = body.decode('utf-8').strip().partition('\n')
        if not title.strip() or not separator or not estimate.strip() or len(body)>1000:
            raise ValueError()
        body = ('**'+title.strip()+'**\n\n'+estimate.strip()).encode()
    if planning:
        body = proposal(body)
    if not body.strip() or len(body)>limit or resolve() != (ledger,contact,client,pin):
        raise ValueError()
    if closing:
        return finish_interaction(ledger,contact,json.loads(body),request,args[3])
    if writing:
        return dialogue(ledger,contact,json.loads(body),request,args[3])
    if operation or tree:
        payload = json.loads(body)
        if not isinstance(payload, dict) or set(payload) - {'text',args[0],'reply'}:
            raise ValueError()
        EXCHANGE['text'](payload['text'])
        if tree:
            EXCHANGE['message_tree'](payload['tree'])
        else:
            EXCHANGE['operation_report'](payload['operation'], opening='reply' not in payload)
        if 'reply' in payload:
            EXCHANGE['identifier'](payload['reply'])
    if question:
        payload = json.loads(body)
        if not isinstance(payload, dict) or 'plan' in payload:
            raise ValueError()
        fields = EXCHANGE['questions'](payload['form'])
        if expires.timestamp() > now + EXCHANGE['lifetime'](fields):
            raise ValueError()
    command = ['bash','-ec','if [[ -f local/runtime/env.sh ]]; then source local/runtime/env.sh; fi; '
               'exec php scripts/publish.php "$@"','sohub-agent',str(ledger),contact,request,args[3],
               *(['--'+args[0]] if operation or tree or actions else ['--question'] if planning or question else ['--reply',reply] if reply else [])]
    env = dict(SOHUB_MANAGED_POST='1',PATH='/usr/local/bin:/usr/bin:/bin',HOME=str(Path.home()))
    if 'SOHUB_REMOTE_LEDGER' in os.environ:
        # Use the workstation CLI, without assuming the development host's runtime directory.
        php = shutil.which('php')
        if not php or not Path(php).is_absolute():
            raise ValueError('Workstation PHP unavailable')
        command = [php, 'scripts/publish.php', *command[4:]]
        env.update({k: os.environ[k] for k in ('PHPRC','PHP_INI_SCAN_DIR','LD_LIBRARY_PATH') if k in os.environ})
    # One bounded retry only for the same authorized start or update. A lost
    # acknowledgement reuses the server key, deadline and exact payload.
    for attempt in range(2):
        try:
            status = sp.run(command, cwd=ROOT,env=env,input=body,timeout=18).returncode
        except sp.TimeoutExpired:
            status = 1
        delay = status-10 if 11 <= status <= 70 else .4 if status == 1 else None
        if delay is None or attempt or expires.timestamp() <= time.time()+delay+18:
            if 11 <= status <= 70:
                print('Rate limited. Wait',status-10,'seconds and check the deadline.',file=sys.stderr)
                return 3
            if planning and status == 0:
                card = json.loads(body)
                print(EXCHANGE['plan_receipt'](card.get('reply'), channel, 'preview' in card['form'][0]['plan']))
            if MCP and status == 0:
                remind_author((ledger,contact,client,pin),check,receipt)
            return status
        time.sleep(delay)
        if expires.timestamp() <= time.time():
            raise ValueError('Publication expired while waiting')
        LINKS['owned'](check,stat.S_ISREG,0o600)
        if resolve() != (ledger,contact,client,pin) or json.loads(check.read_text()) != receipt:
            raise ValueError()


if __name__ == '__main__':
    os.umask(0o077)
    arguments = sys.argv[1:]
    if arguments[:1] == ['--mcp']:
        MCP, arguments = True, arguments[1:]
    try:
        sys.exit(main(arguments))
    except (OSError,ValueError,KeyError,TypeError,RecursionError,sp.SubprocessError):
        sys.exit('Channel unconfirmed. Verify the paired process and routing check. Never resubmit blindly.')
