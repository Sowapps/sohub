<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface AssistantEvents
{
    /** An unavailable service or absent grant never advertises an event. */
    public function streams(Context $caller): array;
    public function subscribe(Context $caller, string $stream, #[\SensitiveParameter] string $url,
        #[\SensitiveParameter] string $secret, ?int $seconds): array;
    public function unsubscribe(Context $caller, string $stream, #[\SensitiveParameter] string $url): void;
}
