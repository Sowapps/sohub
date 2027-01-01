<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Access;
use Sowapps\SoHub\Application\AssistantRights;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Operation;

final readonly class CurrentAccess implements Access
{
    public function __construct(private Database $db) {}

    public function admit(string $contextId, bool $poll = false): int
    {
        return $this->charge($contextId, $poll, 10);
    }

    // Leave room for chat and activity before starting another picture. An
    // issued ticket can still finish, but never on the last tenth of the budget.
    public function admitLive(string $contextId, bool $start): int
    {
        return $this->charge($contextId, true, $start ? 7 : 9);
    }

    private function charge(string $contextId, bool $poll, int $tenths): int
    {
        $window = $this->db->run(<<<'SQL'
            UPDATE request_budget b SET
                used = CASE WHEN b.resets_at <= statement_timestamp() THEN 1
                            ELSE least(b.used + 1, b.capacity::bigint + 1) END,
                resets_at = CASE WHEN b.resets_at <= statement_timestamp()
                            THEN statement_timestamp() + make_interval(secs => b.window_seconds)
                            ELSE b.resets_at END
            FROM access_context a
            WHERE a.id = ? AND a.budget_id = b.id AND a.revoked_at IS NULL AND a.expires_at > statement_timestamp()
            RETURNING CASE WHEN b.used::bigint * 10 > b.capacity::bigint * ?
                THEN greatest(1, ceil(extract(epoch FROM b.resets_at - statement_timestamp()))::bigint) ELSE 0 END AS wait_seconds,
                b.id, b.used, b.capacity
            SQL, [$contextId, $tenths])->fetch(PDO::FETCH_ASSOC);
        if ($window && $window['wait_seconds']) {
            throw new Fault('rate_limited', 429, 'Request limit reached.', (int) $window['wait_seconds']);
        }
        $this->db->run(<<<'SQL'
            UPDATE managed_credential k SET last_used_at = clock_timestamp()
            FROM access_context c WHERE c.id = ? AND k.context_id = c.id AND k.kind = 'personal'
                AND c.revoked_at IS NULL AND c.expires_at > clock_timestamp()
            SQL, [$contextId]);
        if (!$poll || !$window) return 1;
        // A browser and its derived connectors share one admission window.
        // Count only live owners of bindings, without disclosing their identities.
        $hosts = (int) $this->db->run(<<<'SQL'
            SELECT count(DISTINCT h.id) FROM access_context h
            JOIN host_binding b ON b.context_id=h.id AND b.revoked_at IS NULL
            JOIN contact_point p ON p.id=b.target_id AND p.ended_at IS NULL
            WHERE h.budget_id=? AND h.revoked_at IS NULL AND h.expires_at>statement_timestamp()
            SQL, [$window['id']])->fetchColumn();
        // A live frame also costs a host upload and at least one read. Slow
        // the viewer first. Active message batches still drain immediately.
        if ($tenths < 10) {
            if ($hosts >= 3 || $window['used'] * 2 >= $window['capacity']) return 6;
            if ($hosts === 2) return 4;
            if ($window['used'] * 4 >= $window['capacity']) return 3;
        }
        if ($window['used'] * 10 >= $window['capacity'] * 7) return 6;
        if ($hosts<=1 && $window['used'] * 2 >= $window['capacity']) return 2;
        return match (true) {
            $hosts <= 1 => 1,
            $hosts === 2 => 2,
            $hosts === 3 => 4,
            default => 6,
        };
    }

    public function current(string $contextId): Context
    {
        return $this->load($contextId, 'a.revoked_at IS NULL AND a.expires_at > clock_timestamp()', []);
    }

    // Only the consent's operation subset can outlive a phone browser.
    // Never return the expired human context to a caller.
    public function chatRights(string $phone, bool $peer): array
    {
        return AssistantRights::select($this->phoneOwner($phone), $peer);
    }

    private function phoneOwner(string $phone): Context
    {
        return $this->load($phone, 'EXISTS (SELECT FROM assistant_phone WHERE id=a.id FOR SHARE)', []);
    }

    public function sender(string $contextId, string $acceptedAt, ?string $messageId = null): Context
    {
        $message = '(SELECT CAST(:accepted AS timestamptz) AS created_at, CAST(:original AS uuid) AS id)';
        return $this->load($contextId, self::alive('a', $message), ['accepted'=>$acceptedAt, 'original'=>$messageId]);
    }

    /**
     * SQL condition for the sender of an accepted message. Natural sign-in expiry does not cancel an
     * accepted ordinary message. Longer retention requires the exact audited message and context.
     * Bounded legacy records keep their previous window. Explicit withdrawal never qualifies.
     */
    public static function alive(string $context, string $message = 'm'): string
    {
        $sent = str_starts_with($message, '(') ? "(SELECT x.created_at FROM $message x)" : "$message.created_at";
        $id = str_starts_with($message, '(') ? "(SELECT x.id FROM $message x)" : "$message.id";
        return "($context.revoked_at IS NULL AND ($context.expires_at > clock_timestamp()
            OR ($context.channel IN ('web', 'phone') AND $sent <= $context.expires_at AND (
                $sent > clock_timestamp() - interval '24 hours' OR EXISTS (
                    SELECT FROM message original JOIN message_audit audit ON audit.message_id=original.id
                    WHERE original.id=$id AND audit.context_id=$context.id AND original.created_at=$sent
                        AND (NOT isfinite(original.expires_at) OR original.message_expires_at>clock_timestamp())
                        AND original.expires_at>clock_timestamp()))
                AND NOT EXISTS (SELECT 1 FROM web_login w JOIN login_session l ON l.id = w.login_id
                    WHERE w.context_id = $context.id AND l.revoked_at IS NOT NULL))))";
    }

    private function load(string $contextId, string $condition, array $params): Context
    {
        $row = $this->db->run(<<<SQL
            SELECT a.*
            FROM access_context a
            JOIN organization o ON o.id = a.organization_id AND o.enabled
            JOIN membership m ON m.organization_id = a.organization_id AND m.actor_id = a.actor_id AND m.enabled
            WHERE a.id = :id AND $condition
            FOR SHARE OF a, o, m
            SQL, ['id' => $contextId] + $params)->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw Fault::denied();
        }
        $people = $this->db->run(
            'SELECT usable FROM person_access WHERE actor_id IN (?, ?) FOR SHARE',
            [$row['actor_id'], $row['represented_id']],
        )->fetchAll(PDO::FETCH_COLUMN);
        if (in_array(false, $people, true)) {
            throw Fault::denied();
        }
        if ($row['represented_id'] !== null && !$this->db->run(
            'SELECT 1 FROM membership WHERE organization_id = ? AND actor_id = ? AND enabled FOR SHARE',
            [$row['organization_id'], $row['represented_id']],
        )->fetchColumn()) {
            throw Fault::denied();
        }
        if ($row['source_id'] !== null) {
            $source = $this->livePoint($row['organization_id'], $row['source_id']);
            if (!$source || $source['actor_id'] !== $row['actor_id']) {
                throw Fault::denied();
            }
        }
        $grants = $this->db->run(
            'SELECT operation, major FROM allowed_operation WHERE context_id = ? FOR SHARE',
            [$contextId],
        )->fetchAll(PDO::FETCH_ASSOC);
        $rights = array_map(static fn ($grant) => Operation::resolve($grant['operation'], $grant['major']), $grants);
        $host = (bool) $this->db->run(
            'SELECT 1 FROM host_binding WHERE context_id = ? AND revoked_at IS NULL LIMIT 1 FOR SHARE',
            [$contextId],
        )->fetchColumn();
        $kind = $this->db->run('SELECT kind FROM managed_credential WHERE context_id = ?', [$contextId])->fetchColumn();
        $chat = $row['channel'] === 'assistant' && $row['source_id'];
        if ($row['channel'] === 'assistant') {
            $consent = $this->db->run("SELECT owner_id, account_login_id FROM assistant_consent a JOIN relying_party r ON r.id = ?
                WHERE a.context_id = ? AND a.id = ? AND r.enabled AND r.kind='assistant'
                AND (a.account_login_id IS NULL OR EXISTS (SELECT FROM login_session l
                    WHERE l.id=a.account_login_id AND l.actor_id=? AND l.revoked_at IS NULL FOR SHARE))
                FOR SHARE", [$row['client_id'], $contextId, $row['delegation_id'], $row['represented_id']])->fetch(PDO::FETCH_ASSOC);
            if (!$consent || $consent['owner_id'] === $contextId || ($consent['account_login_id'] && !$chat)) {
                throw Fault::denied();
            }
            $person = $consent['account_login_id']
                ? $this->phoneOwner($consent['owner_id']) : $this->current($consent['owner_id']);
            if ($person->actor !== $row['represented_id'] || $person->organization !== $row['organization_id']) {
                throw Fault::denied();
            }
            if ($chat) {
                $binding = $this->db->run('SELECT ch.forms_allowed, ch.documents_allowed, EXISTS (SELECT FROM active_assistant_dialogue d
                    WHERE d.consent_id=ch.consent_id) AS peer_allowed FROM assistant_channel ch JOIN assistant_registration r USING (client_id)
                    WHERE ch.consent_id=? AND ch.contact_id=? AND ch.client_id=? AND r.owner_id=?
                        AND r.organization_id=? AND r.phone_id=? FOR SHARE',
                    [$row['delegation_id'], $row['source_id'], $row['client_id'], $person->actor,
                        $person->organization, $person->source])->fetch(PDO::FETCH_ASSOC) ?: throw Fault::denied();
                $rights = AssistantRights::effective($person, $rights, $binding['peer_allowed']);
                if ($binding['forms_allowed'] && in_array(Operation::Send,$rights,true)) $rights[] = Operation::Resolve;
                if ($binding['documents_allowed'] && in_array(Operation::Message,$rights,true)) $rights[] = Operation::Document;
                // Independent, versioned project declarations. A generic
                // stored operation or chat consent alone grants neither.
                if ($person->canChooseTiming()) {
                    $offers = new ProjectOffers($this->db);
                    array_push($rights,...$offers->operations($row['delegation_id'],$person));
                }
            } else {
                $rights = array_filter($rights, static fn ($op) => in_array($op, [Operation::Devices, Operation::Contacts], true)
                    && in_array($op, $person->operations, true));
            }
        }
        if ($kind === 'personal') {
            $fixed = (new PersonalTokens($this->db))->permission($contextId);
            $rights = in_array($fixed, $rights, true) ? [$fixed] : [];
        }
        $host = $host || $kind === 'host';
        $human = !$kind && !$host && $people && $row['represented_id'] === null && $row['delegation_id'] === null
            && in_array($row['channel'], ['web', 'phone'], true);
        $admin = $human && $this->db->run('SELECT 1 FROM organization_administrator
            WHERE organization_id = ? AND actor_id = ? FOR SHARE', [$row['organization_id'], $row['actor_id']])->fetchColumn();
        $super = $human && $this->db->run('SELECT 1 FROM person_access
            WHERE actor_id = ? AND usable AND super_administrator FOR SHARE', [$row['actor_id']])->fetchColumn();
        $actions = $human && $row['source_id'] && in_array(Operation::Send, $rights, true)
            && in_array(Operation::History, $rights, true) && in_array(Operation::Contacts, $rights, true);
        $reactions = $row['source_id'] && !$host && in_array(Operation::Send, $rights, true)
            && ($kind === 'session' || ($human && in_array(Operation::History, $rights, true)));
        $launch = !$kind && !$host && $row['source_id'] && !$row['represented_id'] && !$row['delegation_id']
            && in_array($row['channel'], ['web','phone','mcp'], true)
            && in_array(Operation::Launches,$rights,true)
            && $this->db->run('SELECT 1 FROM launch_access WHERE context_id=? FOR SHARE',[$contextId])->fetchColumn();
        // Derived rights cannot be acquired through a stored grant.
        $permitted = static fn (Operation $op): bool => match (true) {
            $chat => in_array($op, $rights, true),
            in_array($op,[Operation::Projects,Operation::ProjectTrial,Operation::Document],true) => false,
            $op === Operation::Original => $host && in_array(Operation::Poll, $rights, true)
                && in_array(Operation::Dispatch, $rights, true),
            in_array($op, [Operation::React, Operation::Reactions], true) => $reactions,
            $op->launch() => $launch && in_array($op,$rights,true),
            $op->action() && $op->sessionOnly() => $kind === 'session' && in_array(Operation::Send, $rights, true),
            $op->action() => $actions,
            $op->sessionOnly() => $kind === 'session',
            default => in_array($op, $rights, true),
        };
        $operations = array_values(array_filter(Operation::cases(), static fn ($op) =>
            $op->hostOnly() === $host && $permitted($op)
            && (!$op->humanOnly() || $human || ($chat && AssistantRights::supports($op)))
            && ($op !== Operation::PairOffer || $row['source_id'] === null)
            && ($row['source_id'] !== null || !in_array($op,
                [Operation::PairStart, Operation::PairReview, Operation::PairConfirm], true))
            && (!in_array($op, [Operation::Enroll, Operation::Membership], true) || $admin)
            && (!in_array($op, [Operation::Members, Operation::Role], true) || $admin || $super)
            && (!in_array($op, [Operation::Locks, Operation::SetLocks], true) || $super)
            && ($row['source_id'] !== null || !in_array($op, [Operation::Send, Operation::Message, Operation::History, Operation::Inbox, Operation::Receive], true))
        ));
        return new Context(
            $contextId, $row['organization_id'], $row['actor_id'], $row['represented_id'],
            $row['client_id'], $row['session_id'], $row['delegation_id'], $row['source_id'],
            $row['channel'], $operations, $admin,
        );
    }

    // Being allowed to send ordinary messages is not permission to guide a turn.
    // The browser directory, preference resource and actual send use the same binding.
    public const string GUIDANCE_TARGETS = <<<'SQL'
        SELECT b.target_id FROM host_binding b JOIN managed_credential k ON k.context_id = b.context_id
        JOIN access_context owner ON owner.id = k.issuer_id
        WHERE b.revoked_at IS NULL AND owner.source_id = :guide_source AND owner.actor_id = :guide_actor
        SQL;

    public const string NATIVE_TARGETS = <<<'SQL'
        SELECT a.contact_id FROM session_activity a
        JOIN host_binding h ON h.target_id=a.contact_id AND h.instance_id=a.instance_id AND h.revoked_at IS NULL
        WHERE a.native_queue AND a.observed_at > statement_timestamp() - interval '15 seconds'
        SQL;

    public static function nativeQueue(Database $db, string $contact): bool
    {
        return (bool) $db->run(self::NATIVE_TARGETS.' AND a.contact_id=?', [$contact])->fetchColumn();
    }

    public static function canGuide(Database $db, Context $caller, string $contact): bool
    {
        return (bool) $db->run(self::GUIDANCE_TARGETS.' AND b.target_id = :contact',
            ['guide_source' => $caller->source, 'guide_actor' => $caller->actor, 'contact' => $contact])->fetchColumn();
    }

    // Virtual capabilities belong to one phone and never to the public contact.
    public const string DOCUMENT_TARGETS = <<<'SQL'
        SELECT ch.contact_id FROM assistant_channel ch JOIN assistant_registration reg USING(client_id)
        WHERE ch.documents_allowed AND reg.phone_id=:guide_source AND reg.owner_id=:guide_actor
        SQL;

    public function target(Context $caller, string $contactId): array
    {
        if ($caller->channel === 'assistant' && $caller->source && !$this->db->run(
            'SELECT 1 FROM assistant_registration WHERE client_id=? AND phone_id=? FOR SHARE',
            [$caller->client, $contactId])->fetchColumn()) throw Fault::hidden();
        if (!$this->db->run(
            'SELECT 1 FROM allowed_contact WHERE context_id = ? AND contact_id = ? FOR SHARE',
            [$caller->id, $contactId],
        )->fetchColumn()) {
            throw Fault::hidden();
        }
        $point = $this->livePoint($caller->organization, $contactId);
        if (!$point) {
            throw Fault::hidden();
        }
        return $point;
    }

    public static function checkSender(Access $access, array $row): void
    {
        $sender = $access->sender($row['context_id'], $row['created_at'], $row['message_id'] ?? $row['id'] ?? null);
        if (Operation::resolve($row['operation'], $row['major']) !== Operation::Send
            || !in_array(Operation::Send, $sender->operations, true) || $sender->source !== $row['source_id']
            || $sender->actor !== $row['actor_id'] || $sender->represented !== $row['represented_id']
            || $sender->session !== $row['session_id'] || $sender->client !== $row['client_id']
            || $sender->channel !== $row['channel'] || $sender->delegation !== $row['delegation_id']) {
            throw Fault::denied();
        }
        $point = $access->target($sender, $row['target_id']);
        if (!in_array('text.receive.v1', $point['capabilities'], true)) {
            throw new Fault('unsupported_capability', 409, 'The target no longer accepts plain text.');
        }
    }

    private function livePoint(string $organization, string $id): ?array
    {
        $point = $this->db->run(<<<'SQL'
            SELECT p.* FROM contact_point p
            JOIN membership m ON m.organization_id = p.organization_id AND m.actor_id = p.actor_id AND m.enabled
            WHERE p.organization_id = ? AND p.id = ? AND p.ended_at IS NULL
            AND NOT EXISTS (SELECT 1 FROM unavailable_session WHERE contact_id = p.id) FOR SHARE OF p, m
            SQL, [$organization, $id])->fetch(PDO::FETCH_ASSOC);
        if (!$point) {
            return null;
        }
        if ($this->db->run('SELECT usable FROM person_access WHERE actor_id = ? FOR SHARE',
            [$point['actor_id']])->fetch(PDO::FETCH_ASSOC) === ['usable' => false]) {
            return null;
        }
        if ($point['device_id'] !== null && !$this->db->run(
            'SELECT 1 FROM device WHERE organization_id = ? AND id = ? AND revoked_at IS NULL FOR SHARE',
            [$organization, $point['device_id']],
        )->fetchColumn()) {
            return null;
        }
        $point['capabilities'] = json_decode($point['capabilities'], flags: JSON_THROW_ON_ERROR);
        return $point;
    }
}
