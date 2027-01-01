<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use stdClass;

interface Mailbox
{
    public function send(Context $caller, stdClass $write, bool $taskNotice = false): Outcome;

    public function reactions(Context $caller, stdClass $lookup): array;

    public function react(Context $caller, stdClass $write): Outcome;

    public function resolve(Context $caller, stdClass $write): Outcome;

    public function history(Context $caller, stdClass $filter): array;

    public function get(Context $caller, stdClass $lookup): array;
}
