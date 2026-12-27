<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\DraftRequests;
use Sowapps\SoHub\Protocol\{Fault, Operation};
use Symfony\Component\Uid\Uuid;

/** A single short-lived handoff per editor. No durable message, retries or automatic action. */
final readonly class TerminalDraft implements DraftRequests
{
    private CurrentAccess $access;
    private TerminalControl $control;

    public function __construct(private Database $db)
    {
        $this->access = new CurrentAccess($db);
        $this->control = new TerminalControl($db, $this->access);
    }

    private function live(string $contact, string $viewer): array
    {
        $row = $this->db->run(<<<'SQL'
            SELECT * FROM terminal_cancel WHERE contact_id=? AND draft_supported
                AND announced_at>clock_timestamp()-interval '10 seconds' FOR UPDATE
            SQL, [$contact])->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw Fault::hidden();
        $this->control->viewer($this->access->current($viewer), $row);
        return $row;
    }

    public function request(string $viewer, string $contact, ?string $preview): string
    {
        return $this->db->transaction(function () use ($viewer, $contact, $preview) {
            $row = $this->live($contact, $viewer);
            $ticket = (string) Uuid::v4();
            $args = [$ticket, $contact, $row['link'], $viewer];
            if ($preview === null) {
                $issued = $this->db->run(<<<'SQL'
                    INSERT INTO terminal_draft AS d (ticket, contact_id, link, viewer_id, state, deadline)
                    VALUES (?, ?, ?, ?, 'pending', clock_timestamp()+interval '8 seconds')
                    ON CONFLICT (contact_id) DO UPDATE SET ticket=excluded.ticket, link=excluded.link,
                        viewer_id=excluded.viewer_id, state='pending', deadline=excluded.deadline, preview=NULL, content=NULL
                    WHERE d.deadline<=clock_timestamp() OR d.link<>excluded.link OR d.state NOT IN ('pending','claimed')
                    SQL, $args);
                if (!$issued->rowCount()) throw new Fault('rate_limited', 429, 'Editor busy.', 2);
            } else {
                $issued = $this->db->run(<<<'SQL'
                    UPDATE terminal_draft SET ticket=?, preview=ticket, state='pending',
                        deadline=clock_timestamp()+interval '6 seconds'
                    WHERE contact_id=? AND link=? AND viewer_id=? AND ticket=? AND state='shown'
                        AND deadline>clock_timestamp()
                    SQL, [...$args, $preview]);
                if (!$issued->rowCount()) throw Fault::hidden();
            }
            return $ticket;
        });
    }

    public function poll(string $host, string $contact, string $instance, string $link): ?string
    {
        return $this->db->transaction(function () use ($host, $contact, $instance, $link) {
            $item = $this->db->run("SELECT * FROM terminal_draft WHERE contact_id=? AND link=?
                AND state='pending' AND deadline>clock_timestamp()", [$contact,$link])->fetch(PDO::FETCH_ASSOC);
            if (!$item) return null;
            try {
                $row = $this->live($contact, $item['viewer_id']);
            } catch (Fault $error) {
                if (!in_array($error->status,[403,404],true)) throw $error;
                $this->db->run("DELETE FROM terminal_draft WHERE ticket=? AND state='pending'",[$item['ticket']]);
                return null;
            }
            if ($row['instance_id'] !== $instance || $row['host_id'] !== $host || $row['link'] !== $link
                || !in_array(Operation::Poll, $this->access->current($host)->operations, true)) throw Fault::hidden();
            $claimed = $this->db->run("UPDATE terminal_draft SET state='claimed', deadline=clock_timestamp()+interval '5 seconds'
                WHERE ticket=? AND state='pending' AND deadline>clock_timestamp()", [$item['ticket']]);
            if (!$claimed->rowCount()) return null;
            return $item['ticket'].($item['preview'] ? '/'.$item['preview'] : '');
        });
    }

    private function lookup(string $ticket): array
    {
        $item = $this->db->run("SELECT contact_id,viewer_id FROM terminal_draft WHERE ticket=?", [$ticket])->fetch(PDO::FETCH_ASSOC);
        if (!$item) throw Fault::hidden();
        $row = $this->live($item['contact_id'], $item['viewer_id']);
        $data = $this->db->run("SELECT * FROM terminal_draft WHERE ticket=? AND link=?
            AND deadline>clock_timestamp() FOR UPDATE", [$ticket,$row['link']])->fetch(PDO::FETCH_ASSOC);
        if (!$data) throw Fault::hidden();
        return $data + ['host_id'=>$row['host_id']];
    }

    public function report(string $host, string $ticket, string $link, string $state, ?string $text): void
    {
        $this->db->transaction(function () use ($host, $ticket, $link, $state, $text) {
            $data = $this->lookup($ticket);
            if ($data['host_id'] !== $host || $data['link'] !== $link || $data['state'] !== 'claimed'
                || !in_array(Operation::Poll, $this->access->current($host)->operations, true)) throw Fault::hidden();
            $allowed = $data['preview'] ? ['cleared','failed','unknown'] : ['ready','failed'];
            if (!in_array($state, $allowed, true) || ($state === 'ready') !== ($text !== null)
                || ($text !== null && ($text === '' || strlen($text)>4096 || preg_match('/[\p{Cc}\p{Cf}]/u',$text)))) {
                throw Fault::invalid();
            }
            $this->db->run("UPDATE terminal_draft SET state=?, content=?, deadline=clock_timestamp()+interval '20 seconds'
                WHERE ticket=?", [$state,$text,$ticket]);
        });
    }

    public function result(string $viewer, string $ticket): array
    {
        return $this->db->transaction(function () use ($viewer, $ticket) {
            $data = $this->lookup($ticket);
            if ($data['viewer_id'] !== $viewer || $data['state']==='shown') throw Fault::hidden();
            if ($data['state'] === 'ready') {
                $this->db->run("UPDATE terminal_draft SET content=NULL, state='shown' WHERE ticket=?", [$ticket]);
                return ['state'=>'ready','text'=>$data['content']];
            }
            return ['state'=>$data['state']==='claimed' ? 'pending' : $data['state']];
        });
    }

    public function purge(): void
    {
        $this->db->run("DELETE FROM terminal_draft WHERE deadline<=clock_timestamp()");
    }
}
