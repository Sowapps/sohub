<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

/** One explicit operator choice on a currently displayed terminal prompt. */
interface PermissionRequests
{
    public function inspect(string $viewer, string $contact): ?array;
    public function choose(string $viewer, string $contact, string $prompt, int $choice): string;
    public function result(string $viewer, string $ticket): string;
    public function poll(string $host, string $contact, string $link, ?PermissionPrompt $prompt): ?array;
    public function report(string $host, string $ticket, string $link, string $state): void;
}
