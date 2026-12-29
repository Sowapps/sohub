<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

// A publisher that cannot carry the whole tree must decline the post.
interface TreePublisher
{
    public function publishTree(string $id, string $expires, string $text, \stdClass $tree, ?string $reply): string;
}
