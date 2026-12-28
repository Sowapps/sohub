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

    private static function permitted(Context $viewer, string $action): bool
    {
        return in_array(Operation::Configure, $viewer->operations, true)
            && ($action !== 'join' || in_array(Operation::History, $viewer->operations, true));
    }

    /** The mode and last run come from the host. A restart always follows a confirmed stop. */
    public static function actions(Context $viewer, array $row): array
    {
        // The original start request has no action suffix.
        if (!isset($row['mode'])) return $row['state'] === 'stopped' ? [null] : [];
        $action = match ([$row['mode'], $row['state']]) {
            ['foreground', 'running'] => 'join',
            ['background', 'running'] => 'stop',
            ['background', 'stopped'] => isset($row['run']) ? 'restart' : 'background',
            default => null,
        };
        return $action && self::permitted($viewer, $action) ? [$action] : [];
    }

    public function request(Context $viewer, string $observation, ?string $action = null): ?string
    {
        self::owner($viewer);
        if (!preg_match('/^[a-f0-9]{32}$/D', $observation)
            || !in_array($action, [null, 'join', 'background', 'stop', 'restart'], true)) throw Fault::invalid();
        if ($action !== null && !self::permitted($viewer, $action)) throw Fault::denied();
        return $this->directory->request($viewer, $observation, $action);
    }
}
