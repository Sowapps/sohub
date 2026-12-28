<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

interface SessionPublisher
{
    public function publish(string $id, string $expires, string $text, ?array $form=null, ?string $reply=null,
        ?bool $caption=null, array $images=[], ?\stdClass $actions=null, ?\stdClass $operation=null): string;
    public function resolve(\stdClass $args): \stdClass;
    public function peers(\stdClass $args, bool $write): \stdClass;
}
