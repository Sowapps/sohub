<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

// Only constructed after authentication and a fresh access check.
final readonly class Context
{
    public function __construct(
        public string $id,
        public string $organization,
        public string $actor,
        public ?string $represented,
        public string $client,
        public string $session,
        public ?string $delegation,
        public ?string $source,
        public string $channel,
        public array $operations,
        public bool $administrator = false,
    ) {}
}
