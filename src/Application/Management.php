<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\Operation;

interface Management
{
    public function chooseSharing(Context $caller, string $host, string $choice, ?string $prior): void;

    public function quota(Context $caller): array;

    /** Whether this person sees the words while speaking. Null without a choice. */
    public function dictation(Context $caller, ?bool $live): ?bool;

    public function withdraw(Context $caller, string $message): void;

    public function force(Context $caller, string $message): void;

    public function openedThrough(Context $caller, string $contact, string $message): void;

    /** @param string $action file, unfile or close */
    public function session(Context $caller, string $contact, string $action): void;

    public function timing(Context $caller, ?string $contact, ?\stdClass $change): array;

    public function change(Context $caller, Operation $operation, \stdClass $input): Outcome;
}
