<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\{Fault, Operation};

final readonly class FolderAgents
{
    public function __construct(private AgentDirectory $directory) {}

    /** One explicitly authorized source. Repeat this check at consumption, even after a valid submission. */
    public static function owner(Context $viewer): string
    {
        if (!$viewer->administrator || !$viewer->canChooseTiming()
            || !in_array(Operation::Enroll, $viewer->operations, true)) {
            throw Fault::denied();
        }
        return hash('sha256', implode('/', [$viewer->actor, $viewer->organization, $viewer->source]));
    }

    public function snapshot(Context $viewer): array
    {
        self::owner($viewer);
        return $this->directory->snapshot($viewer);
    }

    public function request(Context $viewer, string $observation): void
    {
        self::owner($viewer);
        if (!preg_match('/^[a-f0-9]{32}$/D', $observation)) throw Fault::invalid();
        $this->directory->request($viewer, $observation);
    }
}
