<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

enum Operation: string
{
    case Devices = 'devices.list.v1';
    case Contacts = 'contacts.list.v1';
    case Send = 'messages.send.v1';
    case History = 'messages.list.v1';
    case Message = 'messages.get.v1';

    case Inbox = 'messages.inbox.v1';
    case Receive = 'messages.receive.v1';
    case PairStart = 'devices.challenge.v1';
    case PairOffer = 'devices.prove.v1';
    case PairReview = 'devices.review.v1';
    case PairConfirm = 'devices.confirm.v1';

    case Tokens = 'tokens.list.v1';
    case IssueToken = 'tokens.issue.v1';
    case WithdrawToken = 'tokens.withdraw.v1';
    case Members = 'members.list.v1';
    case Membership = 'members.status.v1';
    case Role = 'members.role.v1';
    case Locks = 'installation.locks.v1';
    case SetLocks = 'installation.configure.v1';
    case RemoveDevice = 'devices.remove.v1';
    case Enroll = 'services.enroll.v1';

    case Preferences = 'sessions.preferences.v1';
    case Configure = 'sessions.configure.v1';
    case Observe = 'sessions.observe.v1';
    case Publish = 'sessions.publish.v1';
    case Activity = 'sessions.activity.v1';
    case Register = 'sessions.register.v1';
    case End = 'sessions.end.v1';
    case Poll = 'deliveries.poll.v1';
    case Original = 'deliveries.original.v1';
    case Dispatch = 'deliveries.dispatch.v1';
    case Acknowledge = 'deliveries.ack.v1';

    case Peers = 'agents.list.v1';
    case PeerSend = 'agents.send.v1';
    case Resolve = 'agents.resolve.v1';

    case Launches = 'launches.list.v1';
    case Launch = 'launches.request.v1';
    case ControlRun = 'launches.respond.v1';

    case Declare = 'actions.declare.v1';
    case Tasks = 'tasks.list.v1';
    case UpdateTask = 'tasks.update.v1';
    case Actions = 'actions.list.v1';
    case Execute = 'actions.execute.v1';
    case Respond = 'tasks.respond.v1';

    case Reactions = 'messages.reactions.v1';
    case React = 'messages.react.v1';

    case Projects = 'projects.list.v1';
    case ProjectTrial = 'projects.trial.v1';
    case Document = 'documents.get.v1';

    private const array RESOLUTION = ['enum' => ['handled', 'closed']];

    public const int PROTOCOL = 1;

    public function operation(): string
    {
        return substr($this->value, 0, strrpos($this->value, '.v'));
    }

    public function major(): int
    {
        return (int) substr($this->value, strrpos($this->value, '.v') + 2);
    }

    public static function resolve(string $operation, int $major): ?self
    {
        return self::tryFrom($operation.'.v'.$major);
    }

    public function hostOnly(): bool
    {
        return in_array($this, [self::Activity, self::Observe, self::Publish, self::Register, self::End,
            self::Poll, self::Original, self::Dispatch, self::Acknowledge], true);
    }

    // Default session boundary. Only the two peer operations have an explicit,
    // separately consented exception in AssistantRights.
    public function sessionOnly(): bool
    {
        return in_array($this, [self::Peers, self::PeerSend, self::Resolve, self::Declare, self::Tasks, self::UpdateTask], true);
    }

    public function launch(): bool
    {
        return in_array($this,[self::Launches,self::Launch,self::ControlRun],true);
    }

    public function action(): bool
    {
        return in_array($this, [self::Declare, self::Tasks, self::UpdateTask, self::Actions, self::Execute, self::Respond], true);
    }

    public function path(): string
    {
        return '/api/v'.self::PROTOCOL.'/'.$this->value;
    }

    public function tool(): string
    {
        return 'sohub_'.self::PROTOCOL.'_'.str_replace('.', '_', $this->value);
    }

    public function managed(): bool
    {
        return in_array($this, [self::Activity, self::Preferences, self::Configure, self::Observe, self::Publish, self::Inbox, self::Receive, self::PairStart, self::PairOffer, self::PairReview, self::PairConfirm,
            self::Tokens, self::IssueToken, self::WithdrawToken,
            self::Members, self::Membership, self::Role, self::Locks, self::SetLocks,
            self::RemoveDevice, self::Enroll, self::Register, self::End], true);
    }

    public function humanOnly(): bool
    {
        return ($this->managed() && !$this->hostOnly()) || ($this->action() && !$this->sessionOnly());
    }

    public function writes(): bool
    {
        return ($this->managed() && !in_array($this, [self::Preferences, self::Observe, self::Inbox, self::PairReview, self::Tokens, self::Members, self::Locks], true))
            || in_array($this, [self::Send, self::Dispatch, self::Acknowledge, self::PeerSend, self::Resolve, self::React, self::ProjectTrial,
                self::Declare, self::UpdateTask, self::Execute, self::Respond, self::Launch, self::ControlRun], true);
    }

    public function input(): array
    {
        if ($this===self::Document) return DocumentPage::schema(false);
        if ($this===self::Projects || $this===self::ProjectTrial) return ProjectContract::input($this);
        if ($this->launch()) return LaunchContract::input($this);
        if ($this->action()) return ActionContract::input($this);
        if ($this->managed()) {
            return ManagementContract::input($this);
        }
        if ($this->hostOnly()) {
            return DeliveryContract::input($this);
        }
        $uuid = ['type' => 'string', 'format' => 'uuid'];
        return match ($this) {
            self::Devices, self::Contacts, self::History => self::object([
                'query' => ['type' => 'string', 'maxLength' => 256],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25],
                'cursor' => $uuid,
            ] + ($this !== self::Devices ? ['sessions'=>['enum'=>['retained','continuous']]] : [])
                + ($this === self::Contacts ? ['filed' => ['type' => 'boolean'], 'contact_point_id' => $uuid] : [])
                + ($this === self::History ? [
                    'conversation_id' => $uuid, 'contact_point_id' => $uuid,
                    'message_id' => $uuid,
                    'category' => ['enum' => ['interactions', 'media'],
                        'description' => 'Filter one contact by visible forms and plans, or by attached images available to the sender.'],
                ] : [])),
            self::Reactions => self::object(['message_id'=>$uuid], ['message_id']),
            self::React => self::object([
                'request_id'=>$uuid,
                'expires_at'=>['type'=>'string','format'=>'date-time','pattern'=>'Z$'],
                'expected_revision'=>['type'=>'integer','minimum'=>0],
                'input'=>self::object(['message_id'=>$uuid]+Reaction::fields(), ['message_id','emojis']),
            ], ['request_id','expires_at','expected_revision','input']),
            self::Message => self::object(['message_id' => $uuid, 'original_request_id' => $uuid])
                + ['oneOf' => [['required' => ['message_id']], ['required' => ['original_request_id']]]],
            self::Send => self::object([
                'request_id' => $uuid,
                'expires_at' => ['type' => 'string', 'format' => 'date-time', 'pattern' => 'Z$'],
                'input' => self::object([
                    'message_expires_at' => ['type'=>'string', 'format'=>'date-time', 'pattern'=>'Z$',
                        'description'=>'Optional UTC deadline for delivery of ordinary messages. Omit for no deadline.'],
                    'target' => self::object([
                        'kind' => ['const' => 'contact_point'],
                        'id' => $uuid,
                    ], ['kind', 'id']),
                    'in_reply_to' => $uuid,
                    'content' => self::object([
                        'type' => ['const' => 'text'],
                        'version' => ['const' => 1],
                        'timing' => ['enum' => ['steer','native']],
                        'dictation' => ['enum'=>['dictated','mixed']],
                        'images' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 4, 'items' => $uuid],
                        'documents' => ['type'=>'array','minItems'=>1,'maxItems'=>4,'items'=>self::object([
                            'id'=>$uuid, 'name'=>['type'=>'string','minLength'=>1,'maxLength'=>200],
                            'size'=>['type'=>'integer','minimum'=>1,'maximum'=>Document::LIMIT],
                        ],['id','name','size'])],
                        'parts' => ['type'=>'array','minItems'=>1,'maxItems'=>2,'items'=>['enum'=>['images','interaction']]],
                        'caption' => ['type'=>'boolean'],
                        'actions' => MessageActions::schema(),
                        'tree' => MessageTree::schema(),
                        'form' => Form::schema(),
                        'answers' => Form::answersSchema(),
                        'operation' => WorkProgress::report(),
                        'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 16384,
                            'description' => 'Nonblank plain text, at most 16384 UTF-8 bytes.'],
                    ], ['type', 'version', 'text']),
                ], ['content']) + ['oneOf' => [['required' => ['target']], ['required' => ['in_reply_to']]]],
            ], ['request_id', 'expires_at', 'input']),
            self::Peers => self::object(['dialogue_id' => $uuid, 'notices' => ['const' => true],
                'receipts' => ['const' => true], 'paged' => ['const' => true],
                'before_id' => $uuid, 'message_id' => $uuid]),
            self::Resolve => self::object([
                'request_id' => $uuid,
                'expires_at' => ['type' => 'string', 'format' => 'date-time', 'pattern' => 'Z$'],
                'input' => self::object(['message_id' => $uuid, 'resolution' => self::RESOLUTION], ['message_id', 'resolution']),
            ], ['request_id', 'expires_at', 'input']),
            self::PeerSend => self::object([
                'request_id' => $uuid,
                'expires_at' => ['type' => 'string', 'format' => 'date-time', 'pattern' => 'Z$'],
                'input' => self::object([
                    'dialogue_id' => $uuid,
                    'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 8192,
                        'description' => 'Nonblank plain text, at most 8192 UTF-8 bytes.'],
                    'in_reply_to' => $uuid,
                ], ['dialogue_id', 'text']),
            ], ['request_id', 'expires_at', 'input']),
        };
    }

    public function output(): array
    {
        if ($this===self::Document) return DocumentPage::schema(true);
        if ($this===self::Projects || $this===self::ProjectTrial) return ProjectContract::output($this);
        if ($this->launch()) return LaunchContract::output($this);
        if ($this->action()) return ActionContract::output($this);
        if ($this->managed()) {
            return ManagementContract::output($this);
        }
        if ($this->hostOnly()) {
            return DeliveryContract::output($this);
        }
        $uuid = ['type' => 'string', 'format' => 'uuid'];
        $revision = ['type' => 'integer', 'minimum' => 1];
        $string = ['type' => 'string'];
        $time = ['type' => 'string', 'format' => 'date-time', 'pattern' => 'Z$'];
        $activity = self::object(['state'=>$string,'observed_at'=>$time,'client'=>$string,'server'=>$string,
            'project'=>$string,'capture_hint'=>$uuid,'workstation'=>['type'=>'boolean']], ['state','observed_at','client']);
        $object = ['id' => $uuid, 'revision' => $revision];
        if ($this === self::Reactions || $this === self::React) {
            $result = self::object(['id'=>$uuid,'reactions'=>Reaction::list()], ['id','reactions']);
            if ($this === self::React) $result['properties']['superseded'] = ['const'=>true];
        } elseif ($this === self::Resolve) {
            $result = self::object(['id' => $uuid, 'resolution' => self::RESOLUTION], ['id', 'resolution']);
        } elseif ($this->sessionOnly()) {
            $result = $this === self::PeerSend ? self::object(['id' => $uuid], ['id']) : self::object([
                'items' => ['type' => 'array', 'maxItems' => 100, 'items' => self::object(
                    ['id' => $uuid, 'peer_id' => $uuid, 'name' => $string, 'notice_id' => $uuid], ['id', 'peer_id', 'name'])],
                'messages' => ['type' => 'array', 'maxItems' => 100, 'items' => self::object(
                    ['id' => $uuid, 'source_id' => $uuid, 'text' => $string, 'created_at' => $time,
                        'text_bytes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 8192],
                        'in_reply_to' => $uuid, 'requested_at' => $time],
                    ['id', 'source_id', 'text', 'created_at'])],
                'has_more' => ['type' => 'boolean'],
            ], ['items', 'messages']);
        } elseif ($this === self::Devices || $this === self::Contacts) {
            $fields = $object + ['name' => $string];
            if ($this === self::Devices) {
                $fields['owner_kind'] = ['enum' => ['person', 'organization']];
            } else {
                $fields['capabilities'] = ['type' => 'array', 'items' => $string];
                $fields['availability'] = $string;
            }
            $required = array_keys($fields);
            if ($this === self::Devices) {
                $fields['profile'] = DeviceProfile::schema();
                $fields['guides'] = ['type'=>'array', 'items'=>self::object([
                    'module'=>$string, 'version'=>$revision,
                    'text'=>self::object(['en'=>$string, 'fr'=>$string], ['en','fr']),
                ], ['module','version','text'])];
                $fields['session_access'] = ['const' => true];
            }
            if ($this === self::Contacts) {
                $fields['awaiting_workstation'] = ['const' => true];
                $fields['activity'] = $activity;
                $fields['preview'] = self::object([
                    'id' => $uuid, 'created_at' => $time,
                    'direction' => ['enum' => ['incoming', 'outgoing']],
                    'text' => ['type' => 'string', 'maxLength' => 120],
                    'literal' => ['const' => true],
                ], ['id', 'created_at', 'direction']);
                $fields['unread'] = ['type' => 'integer', 'minimum' => 0];
                $fields['first_unread_id'] = $uuid;
                $fields['observed_at'] = $time;
                $fields['session_until'] = $fields['archived_at'] = $time;
                // The caller's own filing. Unrelated to archived_at, which reports a closed session.
                $fields['filed'] = ['const' => true];
            }
            $result = self::object([
                'items' => ['type' => 'array', 'items' => self::object($fields, $required), 'maxItems' => 100],
                'next_cursor' => $uuid,
            ], ['items']);
        } else {
            $delivery = self::object($object + ['state' => ['enum' => [
                'recorded', 'transmitted', 'received', 'read', 'expired', 'rejected', 'failed', 'unknown',
            ]]], ['id', 'revision', 'state']);
            $fields = $object + [
                'conversation_id' => $uuid, 'state' => ['const' => 'recorded'], 'expires_at' => $time,
                'deliveries' => ['type' => 'array', 'items' => $delivery, 'minItems' => 1, 'maxItems' => 1],
            ];
            $required = array_keys($fields);
            if ($this === self::History || $this === self::Message) $fields['reactions'] = Reaction::list();
            $fields['message_expires_at'] = $time;
            $fields['in_reply_to'] = $uuid;
            $fields['created_at'] = $time;
            if ($this === self::History) {
                $fields['contact_point_id'] = $uuid;
                $fields['direction'] = ['enum' => ['incoming', 'outgoing']];
                $fields['original_request_id'] = $uuid;
                $fields['task'] = ActionContract::notice();
                $fields['transmitted_at'] = $time;
                $fields['referenced_at'] = $fields['retrieved_at'] = $time;
                $fields['group_reference'] = $uuid;
                $fields['steer_reason'] = ['enum'=>['editor','queue','unsupported','unconfirmed']];
                $fields['queued_at'] = $fields['started_at'] = $fields['withheld_at'] = $fields['withdrawn_at'] = $fields['forced_at'] = $fields['placed_at'] = $time;
                $fields['answered'] = ['const'=>true];
                $fields['reply_sources'] = ['type'=>'array','minItems'=>2,'maxItems'=>5,'items'=>$uuid];
                $fields['superseded'] = ['const'=>true];
                $fields['received_at'] = $time;
                $fields['recoverable'] = $fields['recovered'] = $fields['unopened'] = ['const'=>true];
                array_push($required, 'contact_point_id', 'direction', 'created_at');
            }
            if ($this === self::Message || $this === self::History) {
                $fields['content'] = self::Send->input()['properties']['input']['properties']['content'];
                $fields['channel'] = $string;
                $fields['observed_as'] = ['enum' => ['local', 'final', 'progress']];
                // Only on a form message: when it closes, and the answer once given.
                $fields['question_until'] = $time;
                $fields['answered_by'] = $uuid;
                $fields['resolution'] = self::RESOLUTION;
            }
            $result = self::object($fields, $required);
            if ($this === self::History) {
                $result = self::object([
                    'items' => ['type' => 'array', 'items' => $result, 'maxItems' => 100],
                    'ongoing' => WorkProgress::ongoing(),
                    'work' => WorkProgress::authored(),
                    'next_cursor' => $uuid, 'history_scope'=>$string, 'successor_id'=>$uuid, 'activity'=>$activity, 'session_until' => $time, 'archived_at' => $time,
                ], ['items']);
            }
        }
        $envelope = ['result' => $result];
        if ($this->writes()) {
            $envelope['request_id'] = $uuid;
        }
        return self::object($envelope, array_keys($envelope));
    }

    private static function object(array $properties, array $required = []): array
    {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }
}
