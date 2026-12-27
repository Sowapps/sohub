# @author Florent HAZARD <f.hazard@sowapps.com>
"""Single-session delivery and linked publication. The caller owns I/O and retries."""
import datetime
import hashlib
import json
import re
import time
import unicodedata
import uuid


def check(condition):
    if not condition:
        raise ValueError('Invalid or unconfirmed SoHub exchange.')


def identifier(value):
    check(isinstance(value, str) and str(uuid.UUID(value)) == value)
    return value


def revision(value):
    check(type(value) is int and value > 0)
    return value


def stamp(seconds):
    return time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(seconds))


def seconds(value):
    check(isinstance(value, str))
    date = datetime.datetime.strptime(value, '%Y-%m-%dT%H:%M:%SZ')
    result = int(date.replace(tzinfo=datetime.timezone.utc).timestamp())
    check(stamp(result) == value)
    return result


def write(deadline, data, expected=None):
    intent = dict(request_id=str(uuid.uuid4()), expires_at=stamp(deadline), input=data)
    if expected is not None:
        intent['expected_revision'] = expected
    return intent


def text(value):
    check(isinstance(value, str) and value.strip() and len(value.encode()) <= 16384
          and not re.search(r'[\x00-\x08\x0b-\x1f\x7f-\x9f]', value))
    return value


def line(value, limit):
    check(len(text(value)) <= limit and all(unicodedata.category(c) not in
          ('Cc', 'Cf', 'Zl', 'Zp') for c in value))


ACTION_KEY = '^[a-z][a-z0-9_-]{0,31}$'
FORM = {'type': 'array', 'minItems': 1, 'maxItems': 8, 'items': {
    'type': 'object', 'additionalProperties': False, 'required': ['id', 'label', 'kind', 'required'],
    'properties': {
        'id': {'type': 'string', 'minLength': 1, 'maxLength': 32,
               'pattern': '^[a-z][a-z0-9_]{0,31}$', 'description': 'Unique field name.'},
        'label': {'type': 'string', 'minLength': 1, 'maxLength': 200},
        'kind': {'type': 'string', 'enum': ['text', 'single', 'multiple']},
        'required': {'type': 'boolean'},
        'options': {'type': 'array', 'minItems': 1, 'maxItems': 20, 'uniqueItems': True,
                    'items': {'type': 'string', 'minLength': 1, 'maxLength': 100},
                    'description': 'Omit for text. Use at least two choices unless declaring an action.'},
        'action': {'type': 'object', 'additionalProperties': False, 'required': ['key', 'version'],
                   'description': 'First field only. Set id to action, kind to single, required to true and '
                                  'one button label up to 80 characters in options. GO is reserved for plans.',
                   'properties': {'key': {'type': 'string', 'pattern': ACTION_KEY},
                                  'version': {'type': 'integer', 'minimum': 1, 'maximum': 9999}}},
    }
}}


def questions(form):
    check(isinstance(form, list) and 1 <= len(form) <= 8)
    ids = set()
    for index, field in enumerate(form):
        check(isinstance(field, dict) and set(field) - {'options', 'action'} == {'kind', 'id', 'label', 'required'})
        check(isinstance(field['id'], str) and re.fullmatch('[a-z][a-z0-9_]{0,31}', field['id'])
              and field['id'] not in ids and type(field['required']) is bool)
        ids.add(field['id'])
        line(field['label'], 200)
        check(field['label'].lstrip()[0] not in '!/#?@')
        options = field.get('options')
        if 'action' in field:
            action = field['action']
            check(index == 0 and field['id'] == 'action' and field['kind'] == 'single' and field['required'])
            check(isinstance(action, dict) and set(action) == {'key', 'version'}
                  and isinstance(action['key'], str) and re.fullmatch(ACTION_KEY, action['key'])
                  and revision(action['version']) <= 9999)
            check(isinstance(options, list) and len(options) == 1)
            line(options[0], 80)
            check(options[0].strip().casefold() != 'go')
            continue
        if field['kind'] == 'text':
            check('options' not in field)
            continue
        check(field['kind'] in ('single', 'multiple') and isinstance(options, list) and 2 <= len(options) <= 20)
        for option in options:
            line(option, 100)
        check(len(set(options)) == len(options))
    return form


def lifetime(form):
    """Only a validated plan or declared action can stay open for a day."""
    return 86400 if form and ('plan' in form[0] or 'action' in form[0]) else 300


PLAN_GUIDE = (
    'Use sohub_plan once. Put the proposal only in plan for one card and one GO. '
    'Omit message unless adding separate commentary. Never repeat the plan in a post or final answer.'
)
TERMINAL_PLAN = (
    PLAN_GUIDE + ' For a mobile answer set reply to the outer [SoHub UUID] (first ID of an ordered group), '
    'never a quoted ID. A confirmed link suppresses the automatic final for that parent only. '
    'Omit reply only for an authorized independent proposal.'
)
CHANNEL_PLAN = (
    PLAN_GUIDE + ' For mobile answers set reply to the outer mobile event message UUID. '
    'Check the linked receipt. This channel has no automatic final.'
)


def plan_receipt(parent, channel):
    """Describe the verified return path only after the publisher has confirmed the card."""
    link = f'Plan linked to {identifier(parent)}.' if parent else 'Unlinked plan.'
    if channel:
        route = 'This channel has no automatic final.'
    elif parent:
        route = 'Automatic final suppressed for this parent only.'
    else:
        route = 'No automatic final suppressed. Verify the card if you intended a mobile reply.'
    return f'{link} {route} Do not send the plan again.'


def proposal(plan, commentary=None):
    fields = dict(key=32, title=120, duration=40, progress=60)
    check(isinstance(plan, dict) and set(plan) - {'objective'} == set(fields) | {'version', 'lots'})
    if 'objective' in plan:
        fields['objective'] = 300
    for name, limit in fields.items():
        line(plan[name], limit)
    version = revision(plan['version'])
    check(version <= 9999 and isinstance(plan['lots'], list) and 1 <= len(plan['lots']) <= 12)
    suffix = f' · version {version}' if version > 1 else ''
    lines = [f"**{plan['title']}{suffix}**"]
    if 'objective' in plan:
        lines.append(plan['objective'])
    for lot in plan['lots']:
        check(isinstance(lot, dict) and set(lot) == {'name', 'result', 'duration'})
        for name, limit in dict(name=80, result=240, duration=40).items():
            line(lot[name], limit)
        lines.append(f"- **{lot['name']}** · {lot['duration']} : {lot['result']}")
    lines.append(f"**{plan['duration']} · {plan['progress']}**")
    field = dict(id='decision', label=f"Plan {plan['key']} · version {version}", kind='single',
                 required=True, options=['GO'], plan=plan)
    fallback = '\n\n'.join(lines)
    if commentary is not None and text(commentary).strip() == fallback:
        raise ValueError('The card already contains the plan. Omit message or add separate commentary.')
    return [field], fallback


def content(kind, args):
    check(isinstance(args, dict) and kind in ('reply', 'question', 'plan'))
    fields = {'reply', 'message'}
    result = dict(type='text', version=1)
    message = args.get('message')
    if kind == 'plan':
        check(set(args) - {'message'} == {'reply', 'plan'})
        result['form'], fallback = proposal(args['plan'], message)
        message = args.get('message', fallback)
    elif kind == 'question':
        check(set(args) == fields | {'form'})
        result['form'] = questions(args['form'])
    else:
        check(set(args) == fields)
    if 'form' in result:
        result.update(parts=['interaction'], caption='message' in args)
    result['text'] = text(message)
    return result


def incoming(body):
    data = body.get('content')
    check(isinstance(data, dict) and data.get('type') == 'text' and revision(data.get('version')) == 1
          and 'images' not in data and body.get('channel') in ('phone', 'web'))
    # Keep the server's parent ID separate from untrusted text, even at the text limit.
    event = dict(kind='message', id=identifier(body.get('message_id')), text=text(data.get('text')))
    if 'reply_context' in body:
        context = body['reply_context']
        check(isinstance(context, dict))
        event['quoted_message'] = identifier(context.get('id'))
        if 'excerpt' in context:
            line(context['excerpt'], 73)
            quote = json.dumps(dict(excerpt=context['excerpt']), ensure_ascii=False)
            if len((event['text'] + '\n' + quote).encode()) <= 16384:
                event['text'] += '\n' + quote
    # Dispatch never supplies a sender ID. Only the server can resolve the original author.
    return event


class Exchange:
    """Serialize step and publish on a pinned binding. Persist metadata only, never message bodies."""

    def __init__(self, call, contact, instance, recipient, *, state=None, save=None):
        self.call = call
        self.contact = identifier(contact)
        self.instance = identifier(instance)
        self.recipient = identifier(recipient)
        self.state = {} if state is None else state
        self.save = save or (lambda: None)
        binding = [contact, instance, recipient]
        if self.state:
            check(self.state.get('binding') == binding)
        else:
            self.state['binding'] = binding
        self.cursor = None
        self.peer_after = 0
        self.notices = {}

    def _result(self, operation, params):
        envelope = self.call(operation, params)
        check(isinstance(envelope, dict) and isinstance(envelope.get('result'), dict)
              and envelope.get('request_id') == params.get('request_id'))
        return envelope['result']

    def _ack(self):
        pending = self.state['pending']
        ack = pending['ack']
        data = ack['input']
        if seconds(ack['expires_at']) > time.time():
            try:
                result = self._result('deliveries.ack.v1', ack)
                check(result.get('id') == data['delivery_id'] and result.get('attempt_id') == data['attempt_id']
                      and revision(result.get('revision')) > ack['expected_revision'])
                if data['evidence'] == 'transmitted':
                    check(result.get('state') in ('transmitted', 'received', 'read'))
                    replies = self.state.get('replies', [])
                    self.state['replies'] = replies[-255:] + [pending['message']]
            except ValueError:
                # Definitive refusal. Network failures leave exactly the same proof pending.
                del self.state['pending']
                self.save()
                raise
        del self.state['pending']
        self.save()

    def _dispatch(self, item, deadline, on_event):
        delivery = identifier(item.get('id'))
        expected = revision(item.get('revision'))
        request = write(deadline, dict(delivery_id=delivery, instance=self.instance), expected)
        body = self._result('deliveries.dispatch.v1', request)
        check(body.get('id') == delivery and revision(body.get('revision')) == expected + 1
              and body.get('instance') == self.instance and body.get('contact_point_id') == self.contact
              and 'state' not in body and 'following' not in body and body.get('operation') == 'messages.send'
              and revision(body.get('version')) == 1 and seconds(body.get('submit_before')) <= deadline)
        attempt = identifier(body.get('attempt_id'))
        message = identifier(body.get('message_id'))
        outcome = 'failed'
        try:
            event = incoming(body)
            check(seconds(body['submit_before']) > time.time())
            attempted = self.state.get('attempted', [])
            if message in attempted:
                outcome = 'unknown'
                return
            # A partial stdio write or an exception can never establish safe redelivery.
            self.state['attempted'] = attempted[-255:] + [message]
            self.save()
            check(seconds(body['submit_before']) > time.time())
            outcome = 'unknown'
            if on_event(event) is True:
                outcome = 'transmitted'
        finally:
            data = dict(delivery_id=delivery, attempt_id=attempt, evidence=outcome)
            self.state['pending'] = dict(message=message, ack=write(time.time() + 3600, data, body['revision']))
            self.save()
            self._ack()

    def step(self, on_event):
        if 'pending' in self.state:
            self._ack()
            return True
        params = dict(cursor=self.cursor) if self.cursor else {}
        self.cursor = None
        page = self._result('deliveries.poll.v1', params)
        items = page.get('items')
        check(isinstance(items, list) and len(items) <= 100)
        for item in items:
            check(isinstance(item, dict))
            if item.get('contact_point_id') != self.contact or item.get('instance') != self.instance:
                continue
            deadline = min(int(time.time()) + 30, seconds(item.get('expires_at')))
            if deadline > time.time():
                self._dispatch(item, deadline, on_event)
                return True
        if 'next_cursor' in page:
            self.cursor = identifier(page['next_cursor'])
            return True
        return self._peer(on_event)

    def _peer(self, on_event):
        now = time.monotonic()
        if now < self.peer_after:
            return False
        self.peer_after = now + 60
        try:
            page = self._result('agents.list.v1', dict(notices=True))
            items = page.get('items')
            check(isinstance(items, list) and len(items) <= 100 and page.get('messages') == [])
            for item in items:
                check(isinstance(item, dict))
                if 'notice_id' not in item:
                    continue
                dialogue, author, message = (identifier(item.get(key)) for key in ('id', 'peer_id', 'notice_id'))
                if author == self.contact or self.notices.get(dialogue) == message:
                    continue
                if len(self.notices) >= 100:
                    self.notices.pop(next(iter(self.notices)))
                self.peer_after = now + 10
                if on_event(dict(kind='peer', id=message, author=author, dialogue_id=dialogue)) is True:
                    self.notices[dialogue] = message
                    return True
                return False
            self.peer_after = now + 15
        except Exception:
            # An optional peer service outage cannot interrupt phone traffic.
            pass
        return False

    def publish(self, kind, arguments):
        data = content(kind, arguments)
        reply = identifier(arguments['reply'])
        # A tool call may arrive during the poller's backoff after a lost acknowledgement.
        pending = self.state.get('pending')
        if pending and pending['message'] == reply and pending['ack']['input']['evidence'] == 'transmitted':
            self._ack()
        check(reply in self.state.get('replies', []))
        payload = dict(in_reply_to=reply, content=data)
        # A lost receipt may only be recovered with the original ID, payload and deadline.
        key = hashlib.sha256(json.dumps(payload, sort_keys=True).encode()).hexdigest()
        now = time.time()
        recent = {k: v for k, v in self.state.get('recent', {}).items() if seconds(v['expires_at']) > now}
        if key not in recent:
            check(len(recent) < 256)
            intent = write(now + lifetime(data.get('form')), payload)
            recent[key] = dict(request_id=intent['request_id'], expires_at=intent['expires_at'])
        self.state['recent'] = recent
        self.save()
        request = dict(input=payload, **recent[key])
        receipt = self._result('messages.send.v1', request)
        check(receipt.get('in_reply_to') == reply and receipt.get('state') == 'recorded'
              and receipt.get('expires_at') == request['expires_at'])
        revision(receipt.get('revision'))
        identifier(receipt.get('conversation_id'))
        deliveries = receipt.get('deliveries')
        check(isinstance(deliveries, list) and len(deliveries) == 1 and isinstance(deliveries[0], dict))
        delivery = deliveries[0]
        check(delivery.get('state') in ('recorded', 'transmitted', 'received', 'read'))
        identifier(delivery.get('id'))
        revision(delivery.get('revision'))
        return 'Recorded reply ' + identifier(receipt.get('id')) + '.'
