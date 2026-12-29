<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

/** The owner browser must answer each request. Only its originating session can consume the answer. */
interface SavedCaptures
{
    /** Null while pending, otherwise a consumed list or an empty result for an image ready to take. */
    public function request(string $session, string $request, ?string $image): ?array;
    public function take(string $session, string $request): string;
    public function waiting(string $viewer): bool;
    public function pending(string $viewer): array;
    public function withdraw(string $viewer, string $contact): void;
    /** Two null arguments deny the request. */
    public function answer(string $viewer, string $contact, string $request, ?array $items, ?string $png): void;
}
