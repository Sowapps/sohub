<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\{DocumentPage,Fault,Operation};
use stdClass;

final readonly class AssistantDocuments
{
    public function __construct(private DocumentReader $files) {}

    public function read(Context $caller, stdClass $query): Outcome
    {
        if ($caller->channel!=='assistant' || !$caller->source || !$caller->delegation || !$caller->represented
            || !in_array(Operation::Document,$caller->operations,true)) throw Fault::denied();
        $offset = $query->offset ?? 0;
        if ($offset && !isset($query->sha256)) throw Fault::invalid();
        $file = $this->files->document($caller,$query->message_id,$query->file_id);
        $size = strlen($file['bytes']);
        if ($offset>=$size || (isset($query->sha256) && $query->sha256!==$file['digest'])) throw Fault::invalid();
        $page = substr($file['bytes'],$offset,DocumentPage::BYTES);
        $end = $offset+strlen($page);
        return new Outcome([
            'message_id'=>$query->message_id,'file_id'=>$query->file_id,'name'=>$file['name'],
            'size'=>$size,'sha256'=>$file['digest'],'offset'=>$offset,'data_base64'=>base64_encode($page),
        ] + ($end<$size ? ['next_offset'=>$end] : []));
    }
}
