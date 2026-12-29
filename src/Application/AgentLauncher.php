<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

/** The installation alone selects the agent, launcher and working directory. */
interface AgentLauncher
{
    public function matches(string $profile, string $host, string $definition): bool;

    /** True on confirmation, false on refusal before execution, null on uncertainty. */
    public function start(): ?bool;
}
