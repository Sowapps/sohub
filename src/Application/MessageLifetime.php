<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\Fault;
use stdClass;

final class MessageLifetime
{
    /** A null deadline keeps an ordinary message pending while its route remains authorized. */
    public static function deadline(stdClass $write, bool $taskNotice): ?string
    {
        $input = $write->input;
        $content = $input->content;
        // A task notice has only text on the wire. Its owner supplies the distinction.
        if ($taskNotice || isset($content->form) || isset($content->answers)
            || isset($content->actions) || isset($content->operation)) {
            if (isset($input->message_expires_at)) throw Fault::invalid();
            return $write->expires_at;
        }
        return $input->message_expires_at ?? null;
    }
}
