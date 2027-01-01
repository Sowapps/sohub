<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\{PermissionPrompt, PermissionRequests};
use Sowapps\SoHub\Protocol\{Fault, Operation};

/** Serialize observation, decision and claim on the same live control as cancellation. */
final readonly class TerminalPermission implements PermissionRequests
{
    private CurrentAccess $access;
    private TerminalControl $control;

    public function __construct(private Database $db)
    {
        $this->access = new CurrentAccess($db);
        $this->control = new TerminalControl($db, $this->access);
    }

    private function live(string $contact, ?string $host = null, ?string $link = null): array
    {
        $row = $this->db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
            SELECT c.*, c.state IN ('pending','claimed','resume_pending','resume_claimed','compact_pending','compact_claimed')
                AND c.deadline>clock_timestamp() AS busy
            FROM terminal_cancel c JOIN owned w ON w.contact=c.contact_id AND w.instance_id=c.instance_id
            JOIN host_binding b ON b.context_id=c.host_id AND b.target_id=c.contact_id AND b.instance_id=c.instance_id
            WHERE c.contact_id=? AND c.announced_at>clock_timestamp()-interval '10 seconds'
                AND w.closed IS NULL AND w.deadline>clock_timestamp() AND b.revoked_at IS NULL
            FOR UPDATE OF c FOR SHARE OF b
            SQL, [$contact])->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($host !== null && ($host !== $row['host_id'] || $link !== $row['link']))
            || !in_array(Operation::Poll, $this->access->current($row['host_id'])->operations, true)) {
            throw Fault::hidden();
        }
        return $row;
    }

    public function inspect(string $viewer, string $contact): ?array
    {
        return $this->db->transaction(function () use ($viewer, $contact) {
            $row = $this->live($contact);
            $this->control->viewer($this->access->current($viewer), $row);
            if ($row['busy']) return null;
            $item = $this->db->run(<<<'SQL'
                SELECT prompt, content FROM terminal_permission WHERE contact_id=? AND generation=?
                    AND state='open' AND deadline>clock_timestamp()
                SQL, [$contact, $row['generation']])->fetch(PDO::FETCH_ASSOC);
            return $item ? ['id'=>$item['prompt']] + json_decode($item['content'], true, flags: JSON_THROW_ON_ERROR) : null;
        });
    }

    public function choose(string $viewer, string $contact, string $prompt, int $choice): string
    {
        return $this->db->transaction(function () use ($viewer, $contact, $prompt, $choice) {
            $row = $this->live($contact);
            $this->control->viewer($this->access->current($viewer), $row);
            if ($row['busy']) throw Fault::hidden();
            $ticket = $this->db->run(<<<'SQL'
                UPDATE terminal_permission SET state='pending', viewer_id=?, ticket=gen_random_uuid(), choice=?,
                    deadline=least(deadline, clock_timestamp()+interval '8 seconds')
                WHERE contact_id=? AND generation=? AND prompt=? AND state='open' AND deadline>clock_timestamp()
                    AND (content::jsonb->'choices') @> jsonb_build_array(jsonb_build_object('id', ?::int))
                RETURNING ticket
                SQL, [$viewer, $choice, $contact, $row['generation'], $prompt, $choice])->fetchColumn();
            if (!$ticket) throw Fault::hidden();
            return $ticket;
        });
    }

    // Keep an opaque, short-lived receipt so a lost response never causes a second claim.
    private const string RETIRE = <<<'SQL'
        UPDATE terminal_permission SET content=NULL, choice=NULL,
            driver_id=CASE WHEN state='claimed' OR deadline>clock_timestamp() THEN driver_id END,
            state=CASE WHEN state='claimed' THEN 'unknown' ELSE 'retired' END
        WHERE state IN ('open','pending','claimed') AND
        SQL;

    public function poll(string $host, string $contact, string $link, ?PermissionPrompt $prompt): ?array
    {
        $decision = $this->db->transaction(function () use ($host, $contact, $link, $prompt) {
            $row = $this->live($contact, $host, $link);
            $item = $this->db->run(<<<'SQL'
                SELECT *, deadline>clock_timestamp() AS fresh FROM terminal_permission
                WHERE contact_id=? AND state IN ('open','pending','claimed') FOR UPDATE
                SQL, [$contact])->fetch(PDO::FETCH_ASSOC);
            $retire = fn () => $this->db->run(self::RETIRE.' contact_id=?', [$contact]);
            if ($item && (!$item['fresh'] || $item['generation'] !== $row['generation']
                || $item['driver_id'] !== $prompt?->id || $row['busy'])) {
                $retire();
                $item = null;
            }
            if (!$prompt || $row['busy'] || $row['last_claimed_prompt'] === $prompt->id) return null;
            if (!$item) {
                $insert = $this->db->run(<<<'SQL'
                    INSERT INTO terminal_permission (contact_id, generation, driver_id, content, state)
                    VALUES (?, ?, ?, ?, 'open') ON CONFLICT (driver_id) DO NOTHING
                    SQL, [$contact, $row['generation'], $prompt->id, $prompt->content()]);
                if (!$insert->rowCount() && $this->db->run("SELECT 1 FROM terminal_permission
                    WHERE contact_id=? AND driver_id=? AND state='retired'", [$contact,$prompt->id])->fetchColumn()) {
                    return false;
                }
                return null;
            }
            if ($item['state'] === 'claimed') return null;
            // Same identifier with a different command, option order or label invalidates the whole occurrence.
            if ($item['content'] !== $prompt->content()) {
                $retire();
                return false;
            }
            if ($item['state'] === 'open') {
                $this->db->run("UPDATE terminal_permission SET deadline=clock_timestamp()+interval '10 seconds'
                    WHERE driver_id=? AND deadline>clock_timestamp()", [$prompt->id]);
                return null;
            }
            try {
                $this->control->viewer($this->access->current($item['viewer_id']), $row);
            } catch (Fault $error) {
                if (!in_array($error->status, [403,404], true)) throw $error;
                $retire();
                return false;
            }
            $claimed = $this->db->run(<<<'SQL'
                UPDATE terminal_permission SET state='claimed', content=NULL, choice=NULL,
                    deadline=clock_timestamp()+interval '5 seconds'
                WHERE ticket=? AND state='pending' AND deadline>clock_timestamp()
                SQL, [$item['ticket']]);
            if (!$claimed->rowCount()) return null;
            $this->db->run('UPDATE terminal_cancel SET last_claimed_prompt=? WHERE contact_id=?', [$prompt->id,$contact]);
            return ['ticket'=>$item['ticket'], 'prompt'=>$prompt->id, 'choice'=>$item['choice']];
        });
        // The driver may re-observe with a new UUID only after retirement before claim.
        if ($decision === false) throw new Fault('stale_prompt', 409, 'Permission prompt retired.');
        return $decision;
    }

    private function receipt(string $ticket, ?string $host = null, ?string $link = null): array
    {
        $contact = $this->db->run('SELECT contact_id FROM terminal_permission WHERE ticket=?', [$ticket])->fetchColumn();
        if (!$contact) throw Fault::hidden();
        $row = $this->live($contact, $host, $link);
        $item = $this->db->run(<<<'SQL'
            SELECT *, deadline>clock_timestamp() AS fresh FROM terminal_permission
            WHERE ticket=? AND deadline>clock_timestamp()-interval '60 seconds'
            SQL, [$ticket])->fetch(PDO::FETCH_ASSOC);
        if (!$item || $row['generation'] !== $item['generation']) throw Fault::hidden();
        $this->control->viewer($this->access->current($item['viewer_id']), $row);
        return $item;
    }

    public function report(string $host, string $ticket, string $link, string $state, ?string $observation = null): void
    {
        if (!in_array($observation, self::OBSERVATIONS[$state] ?? [], true)) throw Fault::invalid();
        $this->db->transaction(function () use ($host, $ticket, $link, $state, $observation) {
            $this->receipt($ticket, $host, $link);
            $saved = $this->db->run("UPDATE terminal_permission SET state=?, observation=?
                WHERE ticket=? AND state='claimed' AND deadline>clock_timestamp()", [$state, $observation, $ticket]);
            if (!$saved->rowCount()) {
                throw Fault::hidden();
            }
        });
    }

    public function result(string $viewer, string $ticket): array
    {
        return $this->db->transaction(function () use ($viewer, $ticket) {
            $item = $this->receipt($ticket);
            if ($item['viewer_id'] !== $viewer) throw Fault::hidden();
            $state = match ($item['state']) {
                'pending' => $item['fresh'] ? 'pending' : 'failed',
                'retired' => 'failed',
                'claimed' => $item['fresh'] ? 'pending' : 'unknown',
                default => $item['state'],
            };
            $result = ['state'=>$state];
            if ($item['state'] === 'unknown' && $item['observation'] !== null) {
                $result['observation'] = $item['observation'];
            }
            return $result;
        });
    }

    public function purge(): void
    {
        $this->db->run(self::RETIRE.' deadline<=clock_timestamp()');
        $this->db->run("DELETE FROM terminal_permission WHERE deadline<=clock_timestamp()-interval '60 seconds'");
    }
}
