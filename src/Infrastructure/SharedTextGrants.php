<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\{Access, SharedFolders};
use Sowapps\SoHub\Protocol\{Fault, Operation};

final readonly class SharedTextGrants implements SharedFolders
{
    public function __construct(private Database $db, private Access $access) {}

    public function binding(string $context, string $contact): array
    {
        return $this->db->within(function () use ($context,$contact) {
            $viewer = $this->access->current($context);
            if (!$viewer->source || $viewer->represented || $viewer->delegation
                || !in_array($viewer->channel,['web','phone'],true)) throw Fault::hidden();
            foreach ([Operation::History, Operation::Contacts, Operation::Launches] as $required) {
                if (!in_array($required,$viewer->operations,true)) throw Fault::hidden();
            }
            $this->access->target($viewer,$contact);
            return $this->db->run(<<<'SQL'
                SELECT s.id,s.profile_id,s.host_id,s.definition,s.profile_revision
                FROM shared_text_grant s
                JOIN launch_access a USING (context_id,profile_id)
                JOIN launch_profile p ON p.id=s.profile_id AND p.revision=s.profile_revision
                JOIN launch_target t ON t.profile_id=p.id AND t.host_id=s.host_id AND t.definition=s.definition
                WHERE s.context_id=? AND s.contact_id=? AND p.organization_id=? AND p.owner_id=?
                  AND p.contract='inspect.files.v1' AND p.scope='target'
                  AND p.expires_at>clock_timestamp() AND t.online_until>clock_timestamp()
                FOR SHARE
                SQL,[$context,$contact,$viewer->organization,$viewer->actor])->fetch(PDO::FETCH_ASSOC) ?: throw Fault::hidden();
        });
    }
}
