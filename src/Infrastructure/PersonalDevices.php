<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Application\{Context, DeviceProfiles};
use Sowapps\SoHub\Protocol\Fault;
use stdClass;

final readonly class PersonalDevices implements DeviceProfiles
{
    public function __construct(private Database $db) {}

    public function replace(Context $caller, stdClass $report): void
    {
        // The authenticated source selects the device. Hold the grant and device until commit.
        $device = $this->db->run(<<<'SQL'
            SELECT d.id FROM contact_point p JOIN device d ON d.id=p.device_id
            JOIN allowed_device g ON g.device_id=d.id
            WHERE p.id=? AND p.actor_id=? AND p.ended_at IS NULL AND d.organization_id=?
                AND d.owner_id=p.actor_id AND d.revoked_at IS NULL AND g.context_id=? FOR SHARE
            SQL, [$caller->source, $caller->actor, $caller->organization, $caller->id])->fetchColumn();
        if (!$device) throw Fault::denied();
        $this->db->run(<<<'SQL'
            INSERT INTO device_profile (device_id, report)
            VALUES (?, ?::jsonb || jsonb_build_object('push_registered',
                EXISTS (SELECT 1 FROM web_push WHERE context_id=?)))
            ON CONFLICT (device_id) DO UPDATE SET report=excluded.report, synced_at=clock_timestamp()
            SQL, [$device, json_encode($report, JSON_THROW_ON_ERROR), $caller->id]);
    }
}
