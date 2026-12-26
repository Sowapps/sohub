<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

// Presentation metadata only. Never fetch, dispatch or authorize a URL here.
final class MessageActions
{
    public static function schema(): array
    {
        $line = fn(int $max) => ['type'=>'string','minLength'=>1,'maxLength'=>$max];
        $button = ['type'=>'object','additionalProperties'=>false,'required'=>['kind','url','label'],
            'properties'=>['kind'=>['enum'=>['open','download']], 'url'=>$line(2048), 'label'=>$line(80),
                'detail'=>$line(140),'icon'=>['enum'=>['link','download']]]];
        return ['type'=>'object','additionalProperties'=>false,'required'=>['layout','items'],
            'properties'=>['layout'=>['enum'=>['inline','full','row','stack','icon','card']],
                'items'=>['type'=>'array','minItems'=>1,'maxItems'=>6,'items'=>$button]]];
    }

    public static function check(\stdClass $content): void
    {
        $group = $content->actions;
        if (array_intersect(array_keys((array)$content),['form','answers','images','timing','parts','caption'])
            || (count($group->items)!==1 && !in_array($group->layout,['row','stack'],true))) {
            throw Fault::invalid();
        }
        foreach ($group->items as $item) {
            if (isset($item->icon) && $item->icon !== ($item->kind === 'download' ? 'download' : 'link')) {
                throw Fault::invalid();
            }
            $url=$item->url;
            if (!str_starts_with($url,'https://') || preg_match('/[\s\p{C}\\\\]/u',$url)
                || !filter_var($url,FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_USER)!==null) {
                throw Fault::invalid();
            }
            foreach ([$item->label,$item->detail ?? null] as $line) {
                if ($line!==null && (preg_match('/[\p{C}\p{Zl}\p{Zp}]/u',$line) || !preg_match('/\S/u',$line))) {
                    throw Fault::invalid();
                }
            }
        }
    }
}
