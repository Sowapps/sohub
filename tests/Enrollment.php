<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Application\DeviceEnrollment;
use Sowapps\SoHub\Infrastructure\CurrentAccess;
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Infrastructure\DeviceChallenge;
use Sowapps\SoHub\Protocol\Fault;

final class Enrollment implements DeviceEnrollment
{
    private Database $db;
    public bool $fail = false;
    public bool $allowed = true;

    public function __construct(private Fixture $f)
    {
        $this->db = new Database($f->db);
    }

    public function service(): DeviceChallenge
    {
        return new DeviceChallenge($this->db, new CurrentAccess($this->db), $this, 300, 3);
    }

    public function authorize(Context $requester): void
    {
        if (!$this->allowed || $requester->id !== $this->f->id('phone')) {
            throw Fault::denied();
        }
    }

    public function attach(Context $requester, string $candidate, string $name): void
    {
        if ($candidate !== $this->f->id('test-candidate')) {
            throw Fault::denied();
        }
        $params = ['org' => $requester->organization, 'owner' => $requester->actor, 'name' => $name];
        $device = $this->db->insert('INSERT INTO device (id, organization_id, owner_id, name)
            VALUES (:id, :org, :owner, :name)', $params);
        if ($this->fail) {
            throw Fault::unavailable();
        }
        $this->db->insert('INSERT INTO contact_point (id, organization_id, actor_id, device_id, name, instance_id)
            VALUES (:id, :org, :owner, :device, :name, :instance)', $params + ['device' => $device, 'instance' => $candidate]);
    }
}
