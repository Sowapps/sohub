<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\{Context, GuideChoices};
use Sowapps\SoHub\Protocol\Fault;

final readonly class PersonalGuides implements GuideChoices
{
    public function __construct(private Database $db) {}

    public function open(Context $caller, string $device): array
    {
        $source = $this->db->run(<<<'SQL'
            SELECT s.id FROM contact_point p
            JOIN device s ON s.id=p.device_id AND s.organization_id=p.organization_id
            JOIN allowed_device a ON a.device_id=s.id AND a.context_id=?
            JOIN device d ON d.id=? AND d.organization_id=s.organization_id
            JOIN allowed_device b ON b.device_id=d.id AND b.context_id=a.context_id
            WHERE p.id=? AND p.actor_id=? AND p.organization_id=? AND p.ended_at IS NULL
              AND s.owner_id=p.actor_id AND d.owner_id=p.actor_id
              AND s.revoked_at IS NULL AND d.revoked_at IS NULL FOR SHARE
            SQL, [$caller->id, $device, $caller->source, $caller->actor, $caller->organization])->fetchColumn();
        if (!$source) throw Fault::hidden();
        $rows = $this->db->run('SELECT module,revision,decision,version,active_version FROM device_guide WHERE device_id=?',
            [$device])->fetchAll(PDO::FETCH_ASSOC);
        return ['current'=>$source === $device, 'choices'=>array_column($rows, null, 'module')];
    }

    public function save(string $device, string $module, int $previous, string $decision, int $version, ?int $active): void
    {
        $result = $previous === 0
            ? $this->db->run('INSERT INTO device_guide (device_id,module,decision,version,active_version,revision)
                VALUES (?,?,?,?,?,1) ON CONFLICT DO NOTHING RETURNING revision',
                [$device,$module,$decision,$version,$active])
            : $this->db->run('UPDATE device_guide SET decision=?,version=?,active_version=?,revision=revision+1
                WHERE device_id=? AND module=? AND revision=? RETURNING revision',
                [$decision,$version,$active,$device,$module,$previous]);
        if (!$result->fetchColumn()) throw new Fault('revision_conflict', 409, 'Review the current guide choice.');
    }
}
