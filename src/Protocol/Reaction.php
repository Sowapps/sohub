<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Protocol;

use stdClass;

/** Reactions are editable annotations. They never carry an answer or approval. */
final class Reaction
{
    // Both selections travel twice in an MCP receipt, once as escaped text.
    // Reserve room for JSON quoting, comments and metadata in the 128 KiB frame.
    private const int SELECTION_BYTES = 16384;

    // One flag, keycap, tag flag or pictograph with optional skin tones and joined components.
    private const string SYMBOL = '\p{Extended_Pictographic}\x{FE0F}?\p{Emoji_Modifier}?';
    private const string EMOJI = '~\A(?:\p{Regional_Indicator}{2}|[0-9#*]\x{FE0F}?\x{20E3}'
        .'|\x{1F3F4}[\x{E0020}-\x{E007E}]+\x{E007F}|'.self::SYMBOL.'(?:\x{200D}'.self::SYMBOL.')*)\z~u';

    public static function fields(): array
    {
        return [
            'emojis'=>['type'=>'array','uniqueItems'=>true,'items'=>['type'=>'string','minLength'=>1]],
            'comment'=>['type'=>'string','minLength'=>1,'maxLength'=>120],
        ];
    }

    public static function list(): array
    {
        return ['type'=>'array','maxItems'=>2,'items'=>[
            'type'=>'object','required'=>['mine','revision','emojis'],'additionalProperties'=>false,
            'properties'=>['mine'=>['type'=>'boolean'],'revision'=>['type'=>'integer','minimum'=>1]]+self::fields(),
        ]];
    }

    public static function check(stdClass $input): void
    {
        if (strlen(json_encode($input->emojis, JSON_THROW_ON_ERROR)) > self::SELECTION_BYTES) {
            throw Fault::invalid();
        }
        $seen = [];
        foreach ($input->emojis as $symbol) {
            $key = str_replace("\u{FE0F}", '', $symbol);
            if (isset($seen[$key]) || !preg_match(self::EMOJI, $symbol)) throw Fault::invalid();
            $seen[$key] = true;
        }
        if (isset($input->comment) && (!$seen || !preg_match('/[^\p{Z}\p{C}]/u', $input->comment)
            || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $input->comment))) throw Fault::invalid();
    }
}
