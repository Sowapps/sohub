<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\{Fault, Operation};
use Symfony\Component\Uid\Uuid;

/** The deployment owner can delegate local registration for one explicit source.
 * The ordinary Enroll command rechecks access, membership and device policy.
 */
final readonly class LocalPairing
{
    public function __construct(private Registry $registry, private string $source) {}

    public function enroll(string $context, string $actor, string $organization, string $name, int $until, ?array $prior): string
    {
        $owner = $this->registry->view($context);
        if (!$owner->administrator || !$owner->source || $owner->source !== $this->source
            || $owner->actor !== $actor || $owner->organization !== $organization
            || $owner->represented || $owner->delegation || !in_array($owner->channel, ['web','phone'], true)
            || !in_array(Operation::Enroll, $owner->operations, true)
            || ($prior !== null && ($prior['source_id'] ?? null) !== $this->source)
            || $until <= time()+60 || $until > time()+86400) throw Fault::denied();
        $device = $prior === null ? ['create_device'=>true] :
            ['device_id'=>$prior['device_id'], 'resume_contact'=>$prior['contact']];
        $result = $this->registry->call($context, Operation::Enroll, (object) [
            'request_id'=>(string) Uuid::v4(), 'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+60),
            'input'=>(object) ($device + ['name'=>$name, 'valid_until'=>gmdate('Y-m-d\TH:i:s\Z',$until)]),
        ])->result;
        if ($prior !== null) {
            $this->registry->chooseSharing($context, $result['id'], 'resume', $prior['contact']);
        }
        return $result['credential'] ?? throw Fault::denied();
    }
}
