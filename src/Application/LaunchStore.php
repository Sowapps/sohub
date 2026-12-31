<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface LaunchStore
{
    /** Authorized profiles and ordered targets locked through the decision. */
    public function offers(Context $viewer): array;
    public function history(Context $viewer, array $filters): array;
    public function find(Context $viewer, string $id): array;
    public function receipt(Context $viewer, string $request, string $intent): ?array;
    public function remember(Context $viewer, string $request, string $profile, string $intent, array $result): void;
    public function record(Context $viewer, array $profile, array $host, string $kind,
        ?string $prior = null, bool $hidden = false, ?string $startUntil = null): array;
    public function assigned(string $id, string $context, string $profile, string $host, string $definition): array;
    public function claim(array $run): array;
    public function bindSession(array $run, LaunchedSession $session): void;
    public function readyContact(Context $viewer, array $run): ?string;
    public function update(array $run, string $state, int $percent, ?string $answer = null, ?array $lines = null): array;
}
