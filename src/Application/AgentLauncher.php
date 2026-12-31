<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

/** The installation alone selects the agent, launcher and working directory. */
interface AgentLauncher
{
    public function matches(string $profile, string $host, string $definition): bool;

    /** A successful launch may also identify its session. Neither outcome proves presence. */
    public function start(): bool|LaunchedSession|null;
}
