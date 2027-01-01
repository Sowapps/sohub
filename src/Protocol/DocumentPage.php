<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

final class DocumentPage
{
    public const int BYTES = 12288;

    private static function fields(array $required, array $optional=[]): array
    {
        return ['type'=>'object','properties'=>$required+$optional,
            'required'=>array_keys($required),'additionalProperties'=>false];
    }

    public static function schema(bool $output): array
    {
        $pair = array_fill_keys(['message_id','file_id'],['type'=>'string','format'=>'uuid']);
        $offset = ['type'=>'integer','minimum'=>0,'maximum'=>Document::LIMIT-1];
        $resume = ['offset'=>$offset,'sha256'=>['type'=>'string','pattern'=>'^[0-9a-f]{64}$']];
        if (!$output) return self::fields($pair,$resume);
        return self::fields(['result'=>self::fields($pair+$resume+[
            'name'=>['type'=>'string','minLength'=>1,'maxLength'=>200],
            'size'=>['type'=>'integer','minimum'=>1,'maximum'=>Document::LIMIT],
            'data_base64'=>['type'=>'string','minLength'=>4,'maxLength'=>intdiv(self::BYTES,3)*4],
        ],['next_offset'=>$offset])]);
    }
}
