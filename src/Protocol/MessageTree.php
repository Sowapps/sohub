<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

use stdClass;

final class MessageTree
{
    public const array ICONS = [
        'branch', 'folder', 'sheet', 'cube', 'tag', 'landscape', 'archiveBox',
        'codeBracket', 'bulletList', 'checklist', 'clipboard', 'textCursor', 'server', 'monitor',
        'device', 'terminal', 'cylinder', 'person', 'checkedShield', 'dialPanel', 'sliderPanel',
        'speechBubble', 'envelope', 'camera', 'microphone', 'smile', 'playScreen', 'bentArrow',
        'outboxArrow', 'inboxArrow', 'tick', 'circledI', 'clock', 'lightningBolt', 'play',
        'pause', 'circledSquare', 'powerButton', 'circularArrow', 'eraser', 'trashCan', 'sun',
        'moon', 'sidePanel', 'expand', 'magnifier', 'plusMagnifier', 'plus', 'cross',
        'upArrow', 'downArrow', 'leftArrow', 'uTurnArrow', 'outwardArrow', 'downChevron', 'doubleChevron',
    ];

    // Display order and level express a forest without recursive schemas or references.
    public static function schema(): array
    {
        $name = ['type'=>'string','minLength'=>1,'maxLength'=>120];
        $item = ['type'=>'object','additionalProperties'=>false,'required'=>['name','level'],'properties'=>[
            'name'=>$name, 'level'=>['type'=>'integer','minimum'=>1,'maximum'=>6],
            'icon'=>['type'=>'string','enum'=>self::ICONS], 'expanded'=>['type'=>'boolean'],
            'status'=>['type'=>'string','enum'=>['online','offline']],
        ]];
        return ['type'=>'object','additionalProperties'=>false,'required'=>['title','items'],'properties'=>[
            'title'=>$name,
            'items'=>['type'=>'array','minItems'=>1,'maxItems'=>128,'items'=>$item],
        ]];
    }

    public static function check(stdClass $content): void
    {
        if (array_diff(array_keys((array)$content), ['type','version','text','tree'])) throw Fault::invalid();
        $tree = $content->tree;
        if (strlen(json_encode($tree, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > 16384) {
            throw Fault::invalid();
        }
        FormField::line($tree->title);
        $previous = 0;
        foreach ($tree->items as $i=>$item) {
            FormField::line($item->name);
            if ($item->level > $previous + 1
                || (isset($item->expanded) && ($tree->items[$i+1]->level ?? 0) <= $item->level)) {
                throw Fault::invalid();
            }
            $previous = $item->level;
        }
    }
}
