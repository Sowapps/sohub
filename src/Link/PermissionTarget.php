<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

interface PermissionTarget
{
    /**
     * Null withdraws a prior menu, including after a lost binding.
     * @throws PermissionReadPending Only for a transient read on the same live target.
     * @return array{fingerprint:string,text:string,choices:list<array{id:int,label:string}>}|null
     */
    public function observe(): ?array;

    /** Recheck this exact local observation and deadline before answering a displayed choice. */
    public function answer(string $fingerprint, int $choice, int $until, ?PermissionTrace $trace = null): string;
}
