<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\CaptureRequests;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Protocol\{CaptureClaim, Fault, Operation};
use Symfony\Component\Uid\Uuid;

/** A single short-lived request for a specific host instance and authenticated view. */
final readonly class TerminalImage implements CaptureRequests
{
    private CurrentAccess $access;

    public function __construct(private Database $db)
    {
        $this->access = new CurrentAccess($db);
    }

    private function viewer(Context $viewer, string $contact, string $instance, string $host): void
    {
        if (!$viewer->canChooseTiming() || !in_array(Operation::Configure, $viewer->operations, true)
            || !in_array(Operation::History, $viewer->operations, true)) {
            throw Fault::hidden();
        }
        $this->access->target($viewer, $contact);
        $authorized = $this->db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
            SELECT 1 FROM owned w JOIN host_binding b ON b.target_id=w.contact AND b.instance_id=w.instance_id
            WHERE w.contact=? AND w.instance_id=? AND w.closed IS NULL AND w.deadline>clock_timestamp()
                AND w.organization_id=? AND w.source_id=? AND w.actor_id=? AND b.context_id=?
                AND b.revoked_at IS NULL FOR SHARE OF b
            SQL, [$contact,$instance,$viewer->organization,$viewer->source,$viewer->actor,$host])->fetchColumn();
        if (!$authorized) throw Fault::hidden();
    }

    // Piggyback on an already authenticated host delivery poll. No extra polling loop.
    public function poll(string $context, string $contact, string $instance): ?CaptureClaim
    {
        return $this->db->transaction(function () use ($context,$contact,$instance) {
            $host = $this->access->current($context);
            if (!in_array(Operation::Poll,$host->operations,true)) throw Fault::hidden();
            $binding = $this->db->run(<<<'SQL'
                SELECT 1 FROM host_binding b JOIN contact_point p ON p.id=b.target_id AND p.instance_id=b.instance_id
                WHERE b.context_id=? AND b.target_id=? AND b.instance_id=? AND b.organization_id=?
                    AND b.revoked_at IS NULL AND p.ended_at IS NULL FOR SHARE OF b
                SQL, [$context,$contact,$instance,$host->organization])->fetchColumn();
            if (!$binding) throw Fault::hidden();
            $this->db->run(<<<'SQL'
                INSERT INTO terminal_image AS i (contact_id, instance_id, host_id) VALUES (?, ?, ?)
                ON CONFLICT (contact_id) DO UPDATE SET announced_at=clock_timestamp(),
                    instance_id=excluded.instance_id, host_id=excluded.host_id,
                    ticket=CASE WHEN i.host_id=excluded.host_id AND i.instance_id=excluded.instance_id THEN i.ticket END,
                    viewer_id=CASE WHEN i.host_id=excluded.host_id AND i.instance_id=excluded.instance_id THEN i.viewer_id END,
                    deadline=CASE WHEN i.host_id=excluded.host_id AND i.instance_id=excluded.instance_id THEN i.deadline END,
                    period_seconds=CASE WHEN i.host_id=excluded.host_id AND i.instance_id=excluded.instance_id THEN i.period_seconds END,
                    image=CASE WHEN i.host_id=excluded.host_id AND i.instance_id=excluded.instance_id THEN i.image END
                WHERE i.host_id<>excluded.host_id OR i.instance_id<>excluded.instance_id
                    OR i.announced_at<clock_timestamp()-interval '6 seconds'
                SQL, [$contact,$instance,$context]);
            $row = $this->db->run(<<<'SQL'
                UPDATE terminal_image SET claimed=true
                WHERE contact_id=? AND instance_id=? AND host_id=? AND NOT claimed
                    AND deadline>clock_timestamp() AND (automatic_episode IS NULL OR EXISTS (
                        SELECT FROM session_activity a WHERE a.contact_id=terminal_image.contact_id
                            AND a.instance_id=terminal_image.instance_id AND a.capture_episode=automatic_episode
                            AND a.state='unknown' AND a.observed_at-a.episode_since>=interval '6 seconds'
                            AND a.observed_at>clock_timestamp()-interval '15 seconds'))
                RETURNING ticket,viewer_id,automatic_episode,period_seconds,
                    greatest(0,floor(extract(epoch FROM deadline-clock_timestamp())*1000))::int AS remaining_ms
                SQL, [$contact,$instance,$context])->fetch(PDO::FETCH_ASSOC);
            if (!$row) return null;
            try {
                $this->viewer($this->access->current($row['viewer_id']),$contact,$instance,$context);
                if ($row['automatic_episode']!==null) return new CaptureClaim('auto/'.$row['ticket']);
                return $row['period_seconds']===null ? new CaptureClaim($row['ticket'])
                    : new CaptureClaim($row['ticket'],(int)$row['period_seconds'],(int)$row['remaining_ms']);
            } catch (Fault $error) {
                if (!in_array($error->status,[403,404],true)) throw $error;
                $this->db->run('UPDATE terminal_image SET ticket=NULL,viewer_id=NULL,deadline=NULL,claimed=false,image=NULL,period_seconds=NULL
                    WHERE ticket=?',[$row['ticket']]);
                return null;
            }
        });
    }

    public function request(Context $caller, string $contact, ?string $episode=null, bool $live=false, ?int $period=null): string
    {
        if ($period !== null && (!$live || $episode !== null || !in_array($period,CaptureClaim::PERIODS,true))) {
            throw Fault::invalid();
        }
        $row = $this->db->run("SELECT host_id,instance_id,viewer_id,automatic_episode,
                deadline>clock_timestamp() AND ticket IS NOT NULL AS waiting,
                CASE WHEN deadline>clock_timestamp() AND image IS NULL THEN ticket END AS current
            FROM terminal_image WHERE contact_id=?
            AND announced_at>clock_timestamp()-interval '20 seconds' FOR UPDATE",[$contact])->fetch(PDO::FETCH_ASSOC);
        if (!$row && $live && $episode===null) {
            // A missing heartbeat can be temporary. Only a verified owner may
            // distinguish a recovering relay from an unknown or retired target.
            $binding = $this->db->run('SELECT context_id, instance_id FROM host_binding
                WHERE target_id=? AND revoked_at IS NULL',[$contact])->fetch(PDO::FETCH_ASSOC);
            if ($binding) {
                $this->viewer($caller,$contact,$binding['instance_id'],$binding['context_id']);
                throw Fault::unavailable();
            }
        }
        if (!$row) throw Fault::hidden();
        $this->viewer($caller,$contact,$row['instance_id'],$row['host_id']);
        if ($episode!==null) {
            if ($row['waiting'] || !$this->db->run(<<<'SQL'
                UPDATE session_activity SET capture_issued=true
                WHERE contact_id=? AND instance_id=? AND capture_episode=? AND NOT capture_issued
                    AND state='unknown' AND observed_at-episode_since>=interval '6 seconds'
                    AND observed_at>clock_timestamp()-interval '15 seconds'
                RETURNING contact_id
                SQL,[$contact,$row['instance_id'],$episode])->fetchColumn()) throw Fault::hidden();
        }
        if ($row['waiting'] && $row['automatic_episode']!==null) {
            throw new Fault('rate_limited',429,'Automatic image in progress.',2);
        }
        if ($row['current'] !== null) {
            // A lost response asks again: same picture in progress, same ticket.
            if ($row['viewer_id'] === $caller->id) {
                return $row['current'];
            }
            // Another window is waiting for its own picture. Take turns instead of cancelling it.
            throw new Fault('rate_limited', 429, 'Another picture is being taken.', 2);
        }
        $ticket = (string) Uuid::v4();
        $this->db->run("UPDATE terminal_image SET ticket=?, viewer_id=?, deadline=clock_timestamp()+interval '30 seconds',
            claimed=false,image=NULL,automatic_episode=?,period_seconds=? WHERE contact_id=?",[$ticket,$caller->id,$episode,$period,$contact]);
        return $ticket;
    }

    public function upload(Context $host, string $ticket, string $png): void
    {
        if (!in_array(Operation::Poll,$host->operations,true)) throw Fault::hidden();
        $row=$this->db->run('SELECT contact_id,instance_id,viewer_id FROM terminal_image
            WHERE ticket=? AND host_id=? AND claimed AND image IS NULL AND deadline>clock_timestamp() FOR UPDATE',
            [$ticket,$host->id])->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw Fault::hidden();
        $this->viewer($this->access->current($row['viewer_id']),$row['contact_id'],$row['instance_id'],$host->id);
        $info=@getimagesizefromstring($png);
        if (!$info || $info[2]!==IMAGETYPE_PNG || !$info[0] || !$info[1] || $info[0]>4096 || $info[1]>3072
            || strlen($png)>1048576 || !str_ends_with($png,"IEND\xaeB\x60\x82")) throw Fault::invalid();
        $this->db->run("UPDATE terminal_image SET image=decode(?,'base64') WHERE ticket=?",[base64_encode($png),$ticket]);
    }

    /** Consume the picture on first read. Refresh always needs a new request. */
    public function take(Context $viewer, string $ticket): ?string
    {
        $row=$this->db->run("SELECT contact_id,instance_id,host_id,encode(image,'base64') AS bytes FROM terminal_image
            WHERE ticket=? AND viewer_id=? AND deadline>clock_timestamp() FOR UPDATE",
            [$ticket,$viewer->id])->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw Fault::hidden();
        $this->viewer($viewer,$row['contact_id'],$row['instance_id'],$row['host_id']);
        if (!$row['bytes']) return null;
        $this->db->run('UPDATE terminal_image SET ticket=NULL,viewer_id=NULL,deadline=NULL,claimed=false,image=NULL,period_seconds=NULL WHERE ticket=?',[$ticket]);
        return base64_decode($row['bytes'],true);
    }

    public function purge(): void
    {
        $this->db->run('DELETE FROM saved_capture WHERE deadline<=clock_timestamp()');
        $this->db->run("DELETE FROM terminal_image WHERE deadline<=clock_timestamp()
            OR announced_at<clock_timestamp()-interval '60 seconds'");
    }
}
