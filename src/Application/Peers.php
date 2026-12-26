<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use stdClass;

// Private dialogues between two agent sessions. Phone messages and transcripts are never reachable from here.
interface Peers
{
    /** What the calling session may currently see. */
    public function peers(Context $session, stdClass $filter): array;

    public function send(Context $session, stdClass $write): Outcome;

    /** The operator's own grants: list them, allow a pair, revoke or read one. */
    public function manage(Context $owner, ?stdClass $input): array;
}
