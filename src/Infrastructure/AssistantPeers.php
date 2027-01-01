<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\{Access, AssistantRights, Context};
use Sowapps\SoHub\Protocol\{Fault, Operation};

/** Owner decisions for a shared assistant. The OAuth offer is never edited here. */
final readonly class AssistantPeers
{
    public function __construct(private Database $db, private Access $access) {}

    private const string ELIGIBLE = <<<'SQL'
        FROM assistant_channel ch JOIN assistant_registration r USING (client_id)
        JOIN assistant_consent a ON a.id=ch.consent_id
        JOIN app_grant g ON g.consent_id=a.id AND g.revoked_at IS NULL AND g.client_id=r.client_id
        JOIN contact_point p ON p.id=ch.contact_id AND p.ended_at IS NULL
        JOIN allowed_contact v ON v.contact_id=p.id AND v.context_id=?
        WHERE r.owner_id=? AND r.organization_id=? AND r.phone_id=?
            AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=p.id)
        SQL;

    private function scope(Context $owner): array
    {
        return [$owner->id,$owner->actor,$owner->organization,$owner->source];
    }

    public function choices(Context $owner): array
    {
        if (!in_array(Operation::Configure,$owner->operations,true)) return [];
        return $this->db->run('SELECT p.id,p.name,ch.peer_revision AS revision '.self::ELIGIBLE.' ORDER BY p.id',
            $this->scope($owner))->fetchAll(PDO::FETCH_ASSOC);
    }

    // Called inside the same transaction as pair insertion. Consume the view
    // once so replay after withdrawal cannot create a fresh grant.
    public function authorize(Context $owner, string $contact, string $revision): string
    {
        if (!in_array(Operation::Configure,$owner->operations,true)) throw Fault::denied();
        $row = $this->db->run('SELECT a.id,a.context_id '.self::ELIGIBLE.'
            AND p.id=? AND ch.peer_revision=? FOR UPDATE OF ch FOR SHARE OF g,r',
            [...$this->scope($owner),$contact,$revision])->fetch(PDO::FETCH_ASSOC) ?: throw Fault::hidden();
        $caller = $this->access->current($row['context_id']);
        if ($caller->source!==$contact || $caller->delegation!==$row['id']
            || !in_array(Operation::Inbox,$caller->operations,true)) throw Fault::denied();
        foreach (AssistantRights::PEER as $op) {
            $this->db->run('INSERT INTO allowed_operation (context_id,operation,major)
                VALUES (?,?,?) ON CONFLICT DO NOTHING',[$caller->id,$op->operation(),$op->major()]);
        }
        $this->db->run('UPDATE assistant_channel SET peer_revision=gen_random_uuid() WHERE consent_id=?',[$row['id']]);
        return $row['id'];
    }
}
