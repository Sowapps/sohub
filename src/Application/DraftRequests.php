<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

/** A preview grants only its viewer a short opportunity to clear precisely the text seen. */
interface DraftRequests
{
    public function request(string $viewer, string $contact, ?string $preview): string;
    public function result(string $viewer, string $ticket): array;
    public function poll(string $host, string $contact, string $instance, string $link): ?string;
    public function report(string $host, string $ticket, string $link, string $state, ?string $text): void;
}
