<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Sowapps\SoHub\Protocol\Document;
use Sowapps\SoHub\Protocol\Fault;

/** Apply the same attachment boundary to first delivery and subsequent reads of the whole group. */
final class IncomingAttachments
{
    public static function valid(array $members): bool
    {
        $seen = [];
        foreach ($members as $member) {
            $part = (object) $member;
            $content = (object) $part->content;
            if (isset($content->documents)) {
                if (!in_array($part->channel, ['web','phone'], true)
                    || array_diff(array_keys((array)$content), ['type','version','text','images','documents','dictation','timing'])) {
                    return false;
                }
                // Contract::received permits descriptive extensions. Never relay an extra field as a file locator.
                $documents = array_map(static fn ($row) => (object) $row, $content->documents);
                foreach ($documents as $document) {
                    if (array_diff(array_keys((array)$document), ['id','name','size'])) return false;
                }
                try {
                    Document::check((object)['images'=>$content->images ?? [], 'documents'=>$documents]);
                } catch (Fault) {
                    return false;
                }
            }
            foreach ([...($content->images ?? []), ...array_column($content->documents ?? [], 'id')] as $id) {
                if (isset($seen[$id]) || count($seen) >= 4) return false;
                $seen[$id] = true;
            }
        }
        return true;
    }
}
