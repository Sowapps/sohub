<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\{Context, ReceptionSettings};
use Sowapps\SoHub\Protocol\{Fault, ReceptionPolicy};
use stdClass;

final readonly class ReceptionChoices implements ReceptionSettings
{
    public function __construct(private Database $db) {}

    /** One read per poll regardless of the number of offers, including an idle host. */
    public function forHost(Context $host, string $contact): ?array
    {
        $row = $this->db->run(<<<'SQL'
            SELECT p.instance_id, COALESCE(s.settings,'{}') || COALESCE(d.settings,'{}') || COALESCE(c.settings,'{}') AS settings
            FROM host_binding b
            JOIN contact_point p ON p.id=b.target_id AND p.instance_id=b.instance_id AND p.organization_id=b.organization_id
            JOIN membership m ON m.actor_id=p.actor_id AND m.organization_id=p.organization_id AND m.enabled
            LEFT JOIN reception_choice s ON s.scope='server'
            LEFT JOIN reception_choice d ON d.scope='device' AND d.device_id=p.device_id
            LEFT JOIN reception_choice c ON c.scope='contact' AND c.contact_id=p.id
            WHERE b.context_id=? AND b.organization_id=? AND p.id=? AND b.revoked_at IS NULL AND p.ended_at IS NULL
              AND NOT EXISTS (SELECT 1 FROM device WHERE id=p.device_id AND revoked_at IS NOT NULL)
            SQL, [$host->id,$host->organization,$contact])->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        return ['contact_point_id'=>$contact,'instance'=>$row['instance_id'],
            'settings'=>json_decode($row['settings'],true,8,JSON_THROW_ON_ERROR) + ReceptionPolicy::defaults()];
    }

    /** Source ownership is separate from permission to write to another person's session. */
    public function view(Context $caller, ?string $contact, ?stdClass $change): array
    {
        $server = (bool) $this->db->run('SELECT 1 FROM person_access
            WHERE actor_id=? AND usable AND super_administrator FOR SHARE', [$caller->actor])->fetchColumn();
        $device = null;
        $canDevice = false;
        if ($contact === null) {
            if (!$server) throw Fault::denied();
        } else {
            if (!CurrentAccess::canGuide($this->db, $caller, $contact)) throw Fault::denied();
            $target = $this->db->run(<<<'SQL'
                SELECT d.id, d.owner_id FROM contact_point p JOIN device d ON d.id=p.device_id AND d.organization_id=p.organization_id
                JOIN allowed_device g ON g.device_id=d.id AND g.context_id=?
                WHERE p.id=? AND p.organization_id=? AND d.revoked_at IS NULL AND p.ended_at IS NULL
                FOR SHARE OF p,d,g
                SQL, [$caller->id,$contact,$caller->organization])->fetch(PDO::FETCH_ASSOC);
            if (!$target) throw Fault::hidden();
            $device = $target['id'];
            $canDevice = $target['owner_id'] === $caller->actor || (!$target['owner_id'] && $caller->administrator);
        }
        $allowed = ['server'=>$server, 'device'=>$canDevice, 'contact'=>$contact !== null];
        if ($change) {
            if (!$allowed[$change->scope]) throw Fault::denied();
            $this->save($change, $contact, $device);
        }
        $levels = [];
        foreach ($allowed as $scope=>$editable) {
            if (!$contact && $scope !== 'server') continue;
            $levels[$scope] = ['revision'=>0, 'settings'=>new stdClass(), 'editable'=>$editable];
        }
        $rows = $this->db->run("SELECT scope,revision,settings FROM reception_choice
            WHERE scope='server' OR device_id=? OR contact_id=?", [$device,$contact]);
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $levels[$row['scope']]['revision'] = $row['revision'];
            $levels[$row['scope']]['settings'] = json_decode($row['settings'],false,8,JSON_THROW_ON_ERROR);
        }
        return ['defaults'=>ReceptionPolicy::defaults(),'levels'=>$levels,'maximum'=>ReceptionPolicy::MAX_BYTES];
    }

    private function save(stdClass $change, ?string $contact, ?string $device): void
    {
        $key = [$change->scope, $change->scope==='device' ? $device : null, $change->scope==='contact' ? $contact : null];
        $data = json_encode($change->settings, JSON_THROW_ON_ERROR);
        $row = $change->expected_revision === 0
            ? $this->db->run('INSERT INTO reception_choice (scope,device_id,contact_id,settings,revision)
                VALUES (?,?,?,?,1) ON CONFLICT DO NOTHING RETURNING revision', [...$key,$data])
            : $this->db->run('UPDATE reception_choice SET settings=?, revision=revision+1
                WHERE scope=? AND device_id IS NOT DISTINCT FROM ? AND contact_id IS NOT DISTINCT FROM ?
                    AND revision=? RETURNING revision', [$data,...$key,$change->expected_revision]);
        if (!$row->fetchColumn()) throw new Fault('revision_conflict',409,'Reception settings have changed.');
    }
}
