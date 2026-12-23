<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

// UI hints only. This classifier has no authority to inject input into a pane.
final class Activity
{
    public static function sample(NativeTranscript $log): string
    {
        $log->verify();
        $editor = $log->editor;
        if (!$editor->current()) return 'paused';
        $capture = $editor->frame();
        if (!$capture) return 'unknown';
        [$frame,$x,$y] = $capture;
        $running = $editor->client === AgentClient::Codex && $log->running(time()+1) !== null;
        $status = self::classify($editor->client,$frame,$x,$y,$running,$log->idle());
        $log->verify();
        return $editor->current() ? $status : 'unknown';
    }

    public static function classify(AgentClient $client,string $frame,int $x,int $y,bool $running,bool $idle): string
    {
        $rows = explode("\n",rtrim($frame,"\n"));
        $plain = preg_replace('/\x1b\[[0-9;:]*m/', '', $rows);
        $tail = trim(implode("\n",array_slice($plain,-32)));
        $cursor = $plain[$y] ?? '';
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
        if ($idle && $client->matches($frame,$x,$y,null)) return 'idle';
        $above = implode("\n",array_slice($plain,max(0,$y-5),5));
        $bottom = implode("\n",array_slice($plain,$y+1));
        $busy = preg_match('/esc (?:to |· )?(?:interrupt|cancel|stop)/i',$above."\n".$bottom);
        if ($busy && ($running || $client === AgentClient::Claude)) {
            return preg_match('/(?:^|\n).{0,6}Thinking(?:…|\s*\()/iu',$above) ? 'thinking' : 'working';
        }
        if ($running) return 'working';
        if ($idle && !$busy && preg_match('/^─{20,}$/uD',$plain[$y+1]??'')
            && preg_match('/^─{20,}$/uD',$plain[$y-1]??'')
            && preg_match('/^(?:› |❯\x{00a0})\S/u',$cursor)
            && !str_contains($cursor,'Ask Codex')) return 'draft';
        return 'unknown';
    }
}
