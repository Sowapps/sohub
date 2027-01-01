<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\{CancelRequests, Context};
use Sowapps\SoHub\Protocol\{Fault, Operation};
use Symfony\Component\Uid\Uuid;

final readonly class TerminalCancel implements CancelRequests
{
    private CurrentAccess $access;
    private TerminalControl $control;

    public function __construct(private Database $db)
    {
        $this->access = new CurrentAccess($db);
        $this->control = new TerminalControl($db, $this->access);
    }

    public function poll(string $context, string $contact, string $instance, string $link,
        string $client, bool $automatic, bool $drafts = false, bool $resume = false,
        ?int $contextUsed = null, bool $compact = false): ?string
    {
        return $this->db->transaction(function () use ($context, $contact, $instance, $link, $client, $automatic,
            $drafts, $resume, $contextUsed, $compact) {
            $host = $this->access->current($context);
            if (!in_array(Operation::Poll, $host->operations, true)) throw Fault::hidden();
            $binding = $this->db->run(<<<'SQL'
                SELECT owner.id, EXISTS (SELECT FROM automatic_cancel a WHERE a.organization_id=owner.organization_id
                    AND a.actor_id=owner.actor_id AND a.client=?) AS enabled
                FROM host_binding b JOIN contact_point p ON p.id=b.target_id AND p.instance_id=b.instance_id
                JOIN managed_credential k ON k.context_id=b.context_id AND k.kind='host'
                JOIN access_context owner ON owner.id=k.issuer_id
                WHERE b.context_id=? AND b.target_id=? AND b.instance_id=? AND b.organization_id=?
                    AND b.revoked_at IS NULL AND p.ended_at IS NULL FOR SHARE OF b
                SQL, [$client, $context, $contact, $instance, $host->organization])->fetch(PDO::FETCH_ASSOC);
            if (!$binding) throw Fault::hidden();

            // A failed exchange, process handover or missed heartbeat invalidates all unclaimed input.
            $row = $this->db->run(<<<'SQL'
                INSERT INTO terminal_cancel AS t (contact_id, instance_id, host_id, link, client,
                    auto_supported, draft_supported, resume_supported, context_used, compact_supported)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT (contact_id) DO UPDATE SET
                    resume_supported=excluded.resume_supported,
                    context_used=excluded.context_used, compact_supported=excluded.compact_supported,
                    announced_at=clock_timestamp(), draft_supported=excluded.draft_supported, link=excluded.link, client=excluded.client,
                    auto_supported=excluded.auto_supported, host_id=excluded.host_id, instance_id=excluded.instance_id,
                    generation=CASE WHEN t.link=excluded.link AND t.client=excluded.client
                        AND t.instance_id=excluded.instance_id AND t.host_id=excluded.host_id
                        AND t.announced_at>clock_timestamp()-interval '10 seconds'
                        THEN t.generation ELSE excluded.generation END,
                    challenge=CASE WHEN t.link=excluded.link AND t.client=excluded.client
                        AND t.resume_supported=excluded.resume_supported
                        AND t.compact_supported=excluded.compact_supported
                        AND t.instance_id=excluded.instance_id AND t.host_id=excluded.host_id
                        AND t.announced_at>clock_timestamp()-interval '10 seconds' THEN t.challenge END,
                    state=CASE WHEN t.link=excluded.link AND t.client=excluded.client
                        AND t.instance_id=excluded.instance_id AND t.host_id=excluded.host_id
                        AND t.announced_at>clock_timestamp()-interval '10 seconds' THEN t.state
                        WHEN t.state IN ('pending','resume_pending','compact_pending') THEN 'failed'
                        WHEN t.state IN ('claimed','resume_claimed','compact_claimed') THEN 'unknown' ELSE t.state END
                RETURNING *, deadline>clock_timestamp() AS fresh, next_press>clock_timestamp() AS cooling
                SQL, [$contact, $instance, $context, $link, $client, (int) $automatic, (int) $drafts,
                    (int) $resume, $contextUsed, (int)$compact])->fetch(PDO::FETCH_ASSOC);
            $action = match ($row['state']) {
                'compact_pending' => 'compact',
                'resume_pending' => 'resume',
                'pending' => 'cancel',
                default => null,
            };
            if (($action==='resume' && !$resume) || ($action==='compact' && !$compact)) {
                $this->db->run("UPDATE terminal_cancel SET state='failed' WHERE ticket=?", [$row['ticket']]);
                return null;
            }
            if ($action && $row['fresh']) {
                try {
                    $this->control->viewer($this->access->current($row['viewer_id']), $row);
                } catch (Fault $error) {
                    if (!in_array($error->status, [403,404], true)) throw $error;
                    $this->db->run("UPDATE terminal_cancel SET state='failed' WHERE ticket=?", [$row['ticket']]);
                    return null;
                }
                $claimed = $this->db->run(<<<'SQL'
                    UPDATE terminal_cancel SET state=?, deadline=clock_timestamp()+interval '5 seconds'
                    WHERE ticket=? AND deadline>clock_timestamp() RETURNING ticket
                    SQL, [$action==='cancel' ? 'claimed' : $action.'_claimed', $row['ticket']])->fetchColumn();
                return $claimed ? ($action==='cancel' ? '' : $action.'/').$claimed : null;
            }
            if (!$automatic || !$binding['enabled'] || $row['cooling']
                || (in_array($row['state'], ['claimed','resume_claimed','compact_claimed'], true) && $row['fresh'])) return null;
            $this->control->viewer($this->access->current($binding['id']), $row);
            return 'auto';
        });
    }

    private function live(Context $viewer, string $contact, ?string $challenge = null): array
    {
        $row = $this->db->run(<<<'SQL'
            SELECT *, valid_until>clock_timestamp() AS valid,
                floor(extract(epoch FROM announced_at+interval '10 seconds'-clock_timestamp())*1000)::int AS context_ms,
                (state IN ('pending','claimed','resume_pending','resume_claimed','compact_pending','compact_claimed') AND deadline>clock_timestamp())
                    OR next_press>clock_timestamp() AS busy
            FROM terminal_cancel WHERE contact_id=? AND announced_at>clock_timestamp()-interval '10 seconds' FOR UPDATE
            SQL, [$contact])->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw Fault::hidden();
        $this->control->viewer($viewer, $row);
        if ($challenge !== null && (!$row['valid'] || $row['challenger'] !== $viewer->id
            || $row['challenge'] !== $challenge)) throw Fault::hidden();
        return $row;
    }

    private function describe(Context $viewer, array $row): array
    {
        $live = (string) Uuid::v4();
        $this->db->run("UPDATE terminal_cancel SET challenge=?, challenger=?, valid_until=clock_timestamp()
            +interval '10 seconds' WHERE contact_id=?", [$live, $viewer->id, $row['contact_id']]);
        return ['live'=>$live] + $this->settings($viewer, $row);
    }

    private function settings(Context $viewer, array $row): array
    {
        $enabled = $row['auto_supported'] && $this->db->run('SELECT 1 FROM automatic_cancel
            WHERE organization_id=? AND actor_id=? AND client=?',
            [$viewer->organization, $viewer->actor, $row['client']])->fetchColumn();
        return ['client'=>$row['client'], 'automatic'=>$enabled, 'auto_supported'=>$row['auto_supported'],
            'resume_supported'=>$row['resume_supported']] + ($row['context_used']===null ? [] :
                ['context_used'=>(int)$row['context_used'], 'compact_supported'=>$row['compact_supported'],
                    'context_ms'=>(int)$row['context_ms']]);
    }

    public function preferences(string $context, string $contact): array
    {
        // Opening session details cannot invalidate an action already in flight.
        return $this->db->transaction(function () use ($context, $contact) {
            $viewer = $this->access->current($context);
            return $this->settings($viewer, $this->live($viewer, $contact));
        });
    }

    public function inspect(string $context, string $contact): array
    {
        return $this->db->transaction(function () use ($context, $contact) {
            $viewer = $this->access->current($context);
            return $this->describe($viewer, $this->live($viewer, $contact));
        });
    }

    public function configure(string $context, string $contact, string $live, bool $automatic): array
    {
        return $this->db->transaction(function () use ($context, $contact, $live, $automatic) {
            $viewer = $this->access->current($context);
            $row = $this->live($viewer, $contact, $live);
            if (!$row['auto_supported']) throw Fault::hidden();
            $this->db->run($automatic ? 'INSERT INTO automatic_cancel VALUES (?, ?, ?) ON CONFLICT DO NOTHING'
                : 'DELETE FROM automatic_cancel WHERE organization_id=? AND actor_id=? AND client=?',
                [$viewer->organization, $viewer->actor, $row['client']]);
            return $this->describe($viewer, $row);
        });
    }

    public function request(string $context, string $contact, string $live, string $action = 'cancel'): string
    {
        $state = match ($action) {
            'cancel' => 'pending',
            'resume' => 'resume_pending',
            'compact' => 'compact_pending',
            default => throw Fault::invalid(),
        };
        return $this->db->transaction(function () use ($context, $contact, $live, $state) {
            $viewer = $this->access->current($context);
            $row = $this->live($viewer, $contact, $live);
            if ($state === 'resume_pending' && !$row['resume_supported']) throw Fault::hidden();
            if ($state === 'compact_pending' && !$row['compact_supported']) throw Fault::hidden();
            if ($row['busy']) throw new Fault('rate_limited', 429, 'Terminal control busy.', 2);
            $ticket = (string) Uuid::v4();
            $this->db->run(<<<'SQL'
                UPDATE terminal_cancel SET challenge=NULL, viewer_id=?, ticket=?, state=?,
                    deadline=least(announced_at+interval '10 seconds',clock_timestamp()+interval '8 seconds'),
                    next_press=clock_timestamp()+interval '2 seconds' WHERE contact_id=?
                SQL, [$viewer->id, $ticket, $state, $contact]);
            return $ticket;
        });
    }

    // A native widget is only a candidate. Serialize authorization with a simultaneous phone press
    // and refuse a different sender, a withdrawn delivery or a repeated attempt after handover.
    public function confirmAutomatic(string $context, string $delivery, string $link): void
    {
        $this->db->transaction(function () use ($context, $delivery, $link) {
            $host = $this->access->current($context);
            if (!in_array(Operation::Poll, $host->operations, true)) throw Fault::hidden();
            $row = $this->db->run(<<<'SQL'
                SELECT t.*, audit.context_id AS sender FROM terminal_cancel t
                JOIN message m ON m.target_id=t.contact_id AND m.target_instance_id=t.instance_id
                JOIN delivery d ON d.message_id=m.id AND d.organization_id=m.organization_id
                JOIN message_audit audit ON audit.message_id=m.id
                JOIN automatic_cancel a ON a.organization_id=m.organization_id AND a.actor_id=m.actor_id AND a.client=t.client
                WHERE t.host_id=? AND t.link=? AND t.auto_supported AND d.id=? AND d.state='recorded'
                    AND m.channel IN ('web','phone')
                    AND m.expires_at>clock_timestamp() AND t.announced_at>clock_timestamp()-interval '3 seconds'
                    AND (t.next_press IS NULL OR t.next_press<=clock_timestamp())
                    AND (t.state IS NULL OR t.state NOT IN ('pending','claimed','resume_pending','resume_claimed','compact_pending','compact_claimed')
                        OR t.deadline<=clock_timestamp())
                    AND EXISTS (SELECT FROM delivery_work q WHERE q.delivery_id=d.id)
                    AND NOT EXISTS (SELECT FROM delivery_attempt x WHERE x.delivery_id=d.id
                        AND x.outcome IS DISTINCT FROM 'deferred')
                FOR UPDATE OF t FOR SHARE OF d, m, a
                SQL, [$context, $link, $delivery])->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw Fault::hidden();
            $this->control->viewer($this->access->current($row['sender']), $row);
            if (!$this->db->run('INSERT INTO automatic_cancel_used (delivery_id) VALUES (?)
                ON CONFLICT DO NOTHING RETURNING delivery_id', [$delivery])->fetchColumn()) throw Fault::hidden();
            $this->db->run("UPDATE terminal_cancel SET next_press=clock_timestamp()
                +interval '2 seconds' WHERE contact_id=?", [$row['contact_id']]);
        });
    }

    public function report(string $context, string $ticket, string $link, string $state): void
    {
        if (!in_array($state, ['sent','failed','unknown','dismissed','resumed','compacted'], true)) throw Fault::invalid();
        $this->db->transaction(function () use ($context, $ticket, $link, $state) {
            $host = $this->access->current($context);
            if (!in_array(Operation::Poll, $host->operations, true)) throw Fault::hidden();
            $row = $this->db->run(<<<'SQL'
                UPDATE terminal_cancel SET state=?, next_press=clock_timestamp()+interval '2 seconds'
                WHERE ticket=? AND host_id=? AND link=? AND deadline>clock_timestamp()
                    AND ((state='claimed' AND ? IN ('sent','dismissed','failed','unknown'))
                        OR (state='resume_claimed' AND ? IN ('resumed','failed','unknown'))
                        OR (state='compact_claimed' AND ? IN ('compacted','failed','unknown')))
                RETURNING *
                SQL, [$state, $ticket, $context, $link, $state, $state, $state])->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw Fault::hidden();
            $this->control->viewer($this->access->current($row['viewer_id']), $row);
        });
    }

    public function purge(): void
    {
        $this->db->run("DELETE FROM terminal_cancel WHERE announced_at<clock_timestamp()-interval '90 seconds'");
    }

    public function result(string $context, string $ticket): string
    {
        return $this->db->transaction(function () use ($context, $ticket) {
            $viewer = $this->access->current($context);
            $row = $this->db->run(<<<'SQL'
                SELECT *, deadline>clock_timestamp() AS fresh FROM terminal_cancel
                WHERE ticket=? AND viewer_id=? AND deadline>clock_timestamp()-interval '60 seconds'
                SQL, [$ticket, $viewer->id])->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw Fault::hidden();
            $this->control->viewer($viewer, $row);
            return match ($row['state']) {
                'pending', 'resume_pending', 'compact_pending' => $row['fresh'] ? 'pending' : 'failed',
                'claimed', 'resume_claimed', 'compact_claimed' => $row['fresh'] ? 'pending' : 'unknown',
                default => $row['state'],
            };
        });
    }
}
