<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

// UI hints only. This classifier has no authority to inject input into a pane.
final class Activity
{
    public static function sample(NativeTranscript $log, ?string &$dialog = null): string
    {
        $dialog = null;
        $log->verify();
        $editor = $log->editor;
        if (!$editor->current()) return 'paused';
        $capture = $editor->frame();
        if (!$capture) return 'unknown';
        [$frame,$x,$y] = $capture;
        $running = $editor->client === AgentClient::Codex && $log->running(time()+1) !== null;
        $status = self::classify($editor->client,$frame,$x,$y,$running,!$running && $log->idle());
        $log->verify();
        if (!$editor->current()) return 'unknown';
        if ($status === 'permission') {
            // Distinguish adjacent dialogs locally without exporting text or a digest.
            $plain = preg_replace('/\x1b\[[0-9;:]*m/', '', $frame);
            $header = $editor->client === AgentClient::Codex
                ? (str_contains($plain, 'MCP server to run tool') ? 'Allow the ' : 'Would you like to run')
                : 'Do you want to';
            $body = substr($plain, (int)strrpos($plain,$header));
            $dialog = hash('sha256', explode('1. Yes',$body,2)[0]);
        }
        return $status;
    }

    public static function classify(AgentClient $client,string $frame,int $x,int $y,bool $running,bool $idle): string
    {
        $frame = $client->unsuggested($frame,$x,$y);
        $rows = explode("\n",rtrim($frame,"\n"));
        $plain = preg_replace('/\x1b\[[0-9;:]*m/', '', $rows);
        $tail = trim(implode("\n",array_slice($plain,-32)));
        $cursor = $plain[$y] ?? '';
        // A live tool prompt can also appear outside a shell command. This is a notice only.
        if ($client === AgentClient::Codex && $running
            && preg_match('/\x1b\[[0-9;]*7m› [1-4]\. /u',implode("\n",array_slice($rows,-14)))
            && preg_match('/Allow the [^\n]+ MCP server to run tool [^\n]+\?/u',$tail)
            && str_contains($tail,'1. Allow') && str_contains($tail,'2. Allow for this session')
            && str_contains($tail,'4. Cancel') && preg_match('/enter to submit.*esc to cancel$/i',$tail)) {
            return 'permission';
        }
        if ($client === AgentClient::Codex && $running
            && preg_match('/\x1b\[(?:1;)?7m› [1-9]\. /u',implode("\n",array_slice($rows,-14)))
            && str_contains($tail,'Would you like to run the following command?')
            && str_contains($tail,'Yes, proceed (y)') && str_contains($tail,'No, and tell Codex')
            && str_ends_with($tail,'Press enter to confirm or esc to cancel')) {
            return 'permission';
        }
        if ($client === AgentClient::Claude && preg_match('/^ ❯ [1-9]\. /u',$cursor)
            && str_contains($rows[$y],"\033[") && preg_match('/Do you want to (?:create|make|proceed|allow|edit)/u',$tail)
            && str_contains($tail,'1. Yes') && preg_match('/[23]\. No\b/u',$tail)
            && str_ends_with($tail,'esc to cancel')) {
            return 'permission';
        }
        // A native Claude question can remain open after the busy hint disappears.
        // Require the live styled selection and both controls, never a quote in the transcript.
        if ($client === AgentClient::Claude && $x === 2 && preg_match('/^  ❯ [1-9]\. /u', $cursor)
            && str_contains($rows[$y], "\033[") && str_contains($tail, 'Submit')
            && str_contains($tail, 'Type something')
            && preg_match('/Enter to select.*Esc to cancel/i', implode("\n", array_slice($plain, $y+1)))) {
            return 'question';
        }
        if ($idle && $client->matches($frame,$x,$y,null)) return 'idle';
        $above = implode("\n",array_slice($plain,max(0,$y-5),5));
        $bottom = implode("\n",array_slice($plain,$y+1));
        $busy = preg_match('/esc (?:to |· )?(?:interrupt|cancel|stop)/i',$above."\n".$bottom);
        if ($busy && ($running || $client === AgentClient::Claude)) {
            return preg_match('/(?:^|\n).{0,6}Thinking(?:…|\s*\()/iu',$above) ? 'thinking' : 'working';
        }
        if ($running) return 'working';
        if ($idle && !$busy && $client === AgentClient::Claude && str_starts_with($cursor,'  ')
            && preg_match('/^─{20,}$/uD',$plain[$y+1] ?? '')) {
            $top = $y;
            while ($top > 0 && str_starts_with($plain[$top],'  ')) --$top;
            if ($top > 0 && preg_match('/^❯\x{00a0}\S/u',$plain[$top])
                && AgentClient::opens($plain[$top-1],$plain[$y+1])) return 'draft';
        }
        // The last cursor row of a wrapped Codex draft can be blank.
        // Walk only continuation rows within the editor, never historic prompts.
        if ($idle && !$busy && $client === AgentClient::Codex && ($cursor === '' || str_starts_with($cursor,'  '))) {
            $top = $y - 1;
            while ($top > 0 && str_starts_with($plain[$top],'  ')) --$top;
            if ($top > 0 && preg_match('/^› \S/u',$plain[$top]) && !str_contains($rows[$top],"\033[2mAsk Codex")) {
                $rule = static fn($line)=>preg_match('/^─{20,}$/uD',$line);
                if (($rule($plain[$top-1]) && $rule($plain[$y+1] ?? ''))
                    || ($plain[$top-1] === '' && ($plain[$y+1] ?? null) === ''
                        && preg_match('/\x1b\[48;2;\d{1,3};\d{1,3};\d{1,3}m/', $rows[$top-1], $paint)
                        && str_contains($rows[$top],$paint[0]) && str_contains($rows[$y+2] ?? '',"\033[49m"))) return 'draft';
            }
        }
        if ($idle && !$busy && preg_match('/^(?:› |❯\x{00a0})\S/u',$cursor)) {
            // The cursor may be anywhere inside a draft, including at the first character.
            $ruled = preg_match('/^─{20,}$/uD',$plain[$y+1]??'') && AgentClient::opens($plain[$y-1]??'',$plain[$y+1]);
            $band = $client === AgentClient::Codex && ($plain[$y+1]??null)==='' && ($plain[$y-1]??null)===''
                && preg_match('/\x1b\[48;2;\d{1,3};\d{1,3};\d{1,3}m/', $rows[$y-1], $paint)
                && str_contains($rows[$y],$paint[0]) && str_contains($rows[$y+2]??'',"\033[49m");
            if (($ruled || $band) && !str_contains($rows[$y],"\033[2mAsk Codex")) return 'draft';
        }
        return 'unknown';
    }
}
