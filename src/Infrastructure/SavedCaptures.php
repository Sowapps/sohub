<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\SavedCaptures as Captures;
use Sowapps\SoHub\Protocol\{Fault, Operation};

/** A session asks its original browser for a list or one saved image. No live capture is triggered. */
final readonly class SavedCaptures implements Captures
{
    private CurrentAccess $access;

    public function __construct(private Database $db)
    {
        $this->access = new CurrentAccess($db);
    }

    /** Rebuild both sides under the transaction, including the browser's current terminal permissions. */
    private function window(string $session, ?array $pinned=null): array
    {
        $caller = $this->access->current($session);
        if ($caller->channel!=='session' || !$caller->source || !in_array(Operation::Send,$caller->operations,true)) {
            throw Fault::hidden();
        }
        $row = $this->db->run(<<<'SQL'
            SELECT b.target_id AS contact_id, b.instance_id, b.context_id AS host_id, h.issuer_id
            FROM managed_credential s JOIN host_binding b ON b.context_id=s.issuer_id
            JOIN managed_credential h ON h.context_id=b.context_id AND h.kind='host'
            WHERE s.context_id=? AND s.kind='session' AND b.target_id=? AND b.organization_id=?
                AND b.revoked_at IS NULL FOR SHARE OF s,b,h
            SQL,[$session,$caller->source,$caller->organization])->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw Fault::hidden();
        $row['viewer_id'] = SessionWindow::viewer($this->db,$row['issuer_id'],$caller->source);
        if ($pinned && ($pinned['contact_id']!==$caller->source || $pinned['instance_id']!==$row['instance_id']
            || $pinned['viewer_id']!==$row['viewer_id'])) throw Fault::hidden();
        $viewer = $this->access->current($row['viewer_id']);
        (new TerminalControl($this->db,$this->access))->viewer($viewer,$row);
        $this->access->target($caller,$viewer->source);
        return $row;
    }

    public function request(string $session, string $request, ?string $image): ?array
    {
        return $this->db->transaction(function () use ($session,$request,$image) {
            $window = $this->window($session);
            $contact = $window['contact_id'];
            $this->db->run(<<<'SQL'
                INSERT INTO saved_capture (contact_id,instance_id,context_id,viewer_id,request_id,image_id)
                VALUES (?,?,?,?,?,?) ON CONFLICT (contact_id) DO NOTHING
                SQL,[$contact,$window['instance_id'],$session,$window['viewer_id'],$request,$image]);
            $row = $this->db->run(<<<'SQL'
                SELECT instance_id,context_id,viewer_id,request_id,image_id,state,items,
                    deadline>clock_timestamp() AS live, ?::uuid=ANY(recent) AS previous, cardinality(recent) AS used
                FROM saved_capture WHERE contact_id=? FOR UPDATE
                SQL,[$request,$contact])->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['previous']) throw Fault::hidden();
            if ($row['request_id']!==$request) {
                // A new request may follow consumption immediately. Keep spent IDs, never previous answers.
                if ($row['live'] && (!in_array($row['state'],['denied','consumed'],true) || $row['used']>=64)) {
                    throw new Fault('rate_limited',429,'Another saved capture request is active.',1);
                }
                $this->db->run(<<<'SQL'
                    UPDATE saved_capture SET instance_id=?,context_id=?,viewer_id=?,request_id=?,image_id=?,
                        state='pending',items=NULL,image=NULL,deadline=clock_timestamp()+interval '20 seconds',
                        recent=CASE WHEN deadline>clock_timestamp() THEN array_append(recent,request_id) ELSE '{}' END
                    WHERE contact_id=?
                    SQL,[$window['instance_id'],$session,$window['viewer_id'],$request,$image,$contact]);
                return null;
            }
            if (!$row['live'] || $row['context_id']!==$session || $row['instance_id']!==$window['instance_id']
                || $row['viewer_id']!==$window['viewer_id'] || $row['image_id']!==$image) throw Fault::hidden();
            if ($row['state']==='pending') return null;
            if ($row['state']!=='ready') throw Fault::hidden();
            if ($image!==null) return [];
            $this->consume($contact,$request);
            return json_decode($row['items'],true,flags:JSON_THROW_ON_ERROR);
        });
    }

    private function consume(string $contact, string $request): void
    {
        if (!$this->db->run(<<<'SQL'
            UPDATE saved_capture SET state='consumed',image=NULL,items=NULL
            WHERE contact_id=? AND request_id=? AND state='ready' AND deadline>clock_timestamp()
            SQL,[$contact,$request])->rowCount()) throw Fault::hidden();
    }

    public function take(string $session, string $request): string
    {
        return $this->db->transaction(function () use ($session,$request) {
            $row = $this->db->run(<<<'SQL'
                SELECT contact_id,instance_id,viewer_id,encode(image,'base64') AS bytes
                FROM saved_capture WHERE context_id=? AND request_id=? AND state='ready'
                    AND image IS NOT NULL AND deadline>clock_timestamp() FOR UPDATE
                SQL,[$session,$request])->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw Fault::hidden();
            $this->window($session,$row);
            $this->consume($row['contact_id'],$request);
            return base64_decode($row['bytes'],true);
        });
    }

    // The authenticated view gets only an opaque wake hint. Recheck grants before showing any ID.
    public function waiting(string $viewer): bool
    {
        return (bool)$this->db->run("SELECT 1 FROM saved_capture WHERE viewer_id=?
            AND state='pending' AND deadline>clock_timestamp() LIMIT 1",[$viewer])->fetchColumn();
    }

    public function pending(string $viewer): array
    {
        return $this->db->transaction(function () use ($viewer) {
            $this->access->current($viewer);
            $rows = $this->db->run(<<<'SQL'
                SELECT contact_id,instance_id,context_id,viewer_id,request_id,image_id FROM saved_capture
                WHERE viewer_id=? AND state='pending' AND deadline>clock_timestamp() ORDER BY deadline FOR SHARE
                SQL,[$viewer])->fetchAll(PDO::FETCH_ASSOC);
            $items = [];
            foreach ($rows as $row) {
                try {
                    $this->window($row['context_id'],$row);
                } catch (Fault $error) {
                    if (!in_array($error->status,[403,404],true)) throw $error;
                    continue;
                }
                $items[] = array_filter(['contact'=>$row['contact_id'],'request'=>$row['request_id'],'image_id'=>$row['image_id']]);
            }
            return $items;
        });
    }

    public function withdraw(string $viewer, string $contact): void
    {
        $this->db->transaction(function () use ($viewer,$contact) {
            $this->access->current($viewer);
            // The original viewer can always retract an unconsumed response. No access is granted.
            $this->db->run("UPDATE saved_capture SET state='denied',image=NULL,items=NULL
                WHERE viewer_id=? AND contact_id=? AND state IN ('pending','ready')", [$viewer,$contact]);
        });
    }

    public function answer(string $viewer, string $contact, string $request, ?array $items, ?string $png): void
    {
        $this->db->transaction(function () use ($viewer,$contact,$request,$items,$png) {
            $row = $this->db->run(<<<'SQL'
                SELECT contact_id,instance_id,context_id,viewer_id,image_id FROM saved_capture
                WHERE contact_id=? AND request_id=? AND viewer_id=? AND state='pending' AND deadline>clock_timestamp()
                FOR UPDATE
                SQL,[$contact,$request,$viewer])->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw Fault::hidden();
            $this->window($row['context_id'],$row);
            if (($png!==null && $row['image_id']===null) || ($items!==null && $row['image_id']!==null)) {
                throw Fault::invalid();
            }
            $state = $items===null && $png===null ? 'denied' : 'ready';
            if (!$this->db->run(<<<'SQL'
                UPDATE saved_capture SET state=?,items=?,image=decode(?,'base64')
                WHERE contact_id=? AND request_id=? AND deadline>clock_timestamp()
                SQL,[$state,$items===null ? null : json_encode($items,JSON_THROW_ON_ERROR),
                    $png===null ? null : base64_encode($png),$contact,$request])->rowCount()) throw Fault::hidden();
        });
    }
}
