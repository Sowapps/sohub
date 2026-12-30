<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

// UI hints only. This classifier has no authority to inject input into a pane.
final class Activity
{
    public static function dialog(AgentClient $client, array $menu): string
    {
        return 'menu/'.hash('sha256', serialize([$client->value, $menu['text'], $menu['choices']]));
    }

    public static function structured(string $dialog): bool
    {
        return str_starts_with($dialog, 'menu/');
    }

    public static function matchingOffer(PermissionRelay $relay, AgentClient $client, string $dialog): ?string
    {
        return $relay->offered(static fn (array $menu) => self::dialog($client, $menu) === $dialog);
    }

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
        $status = self::classify($editor->client,$frame,$x,$y,$running,!$running && $log->idle(),$dialog);
        $log->verify();
        if (!$editor->current()) {
            $dialog = null;
            return 'unknown';
        }
        return $status;
    }

    // tmux can render a selected arrow in reverse video, in color or over a painted band.
    // A reset or a foreground code ending in 7 is not reverse video.
    public static function selection(string $row): ?string
    {
        $prefix = preg_split('/[›❯]/u', $row, 2)[0];
        preg_match_all('/\x1b\[([0-9;:]*)m/', $prefix, $styles);
        $inverse = $front = $back = false;
        foreach ($styles[1] as $style) {
            $codes = array_map('intval', preg_split('/[;:]/', $style));
            for ($i = 0; $i < count($codes); ++$i) {
                $code = $codes[$i];
                if ($code === 0) $inverse = $front = $back = false;
                if ($code === 7 || $code === 27) $inverse = $code === 7;
                if ($code >= 30 && $code <= 37 || $code >= 90 && $code <= 97 || $code === 39) {
                    $front = in_array($code, [34,36,94,96], true);
                }
                if ($code >= 40 && $code <= 47 || $code >= 100 && $code <= 107 || $code === 49) $back = $code !== 49;
                if ($code === 38 || $code === 48) {
                    $format = $codes[++$i] ?? null;
                    if ($format !== 2 && $format !== 5) continue;
                    $i += $format === 2 ? 3 : 1;
                    if ($code === 48) $back = isset($codes[$i]);
                    else $front = isset($codes[$i]);
                }
            }
        }
        return $front || $back ? 'color' : ($inverse ? 'inverse' : null);
    }

    /** Match the bottom menu as a unit. Never combine a quoted question with a later editor. */
    private static function permission(AgentClient $client, array $rows, array $plain, int $y,
        bool $running, bool $idle): ?string
    {
        $codex = $client === AgentClient::Codex;
        if ($codex && $idle) return null;
        $arrow = $codex ? '›' : '❯';
        for ($i = count($rows)-1; $i >= max(0,count($rows)-20); --$i) {
            if (!preg_match('/^\s*'.$arrow.'\s+[1-4]\.\s+/u', $plain[$i])) continue;
            $style = self::selection($rows[$i]);
            if (!$style || (!$codex && $i !== $y)) return null;
            $first = $i;
            while ($first > 0 && $first > $i-16 && !preg_match('/^\s*(?:[›❯]\s+)?1\.\s+/u',$plain[$first])) --$first;
            $menu = trim(preg_replace('/\s+/u', ' ', implode("\n", array_slice($plain, $first))));
            if (substr_count($menu, $arrow) !== 1 || substr_count(strtolower($menu), 'esc to cancel') > 1) return null;
            $menu = str_replace($arrow.' ', '', $menu);
            $body = trim(preg_replace('/\s+/u', ' ', implode("\n", array_slice($plain, 0, $first))));
            if (!$codex) {
                if (!preg_match('/^1\. Yes\b.* [23]\. No\b.*\besc to cancel$/iD', $menu)
                    || !preg_match('/Do you want to (?:create|make|proceed|allow|edit|run)\b/u', $body)) return null;
                $header = 'Do you want to ';
            } elseif (str_starts_with($menu, '1. Allow ')) {
                if (!preg_match('/^1\. Allow 2\. Allow for this session 3\. .+ 4\. Cancel enter to submit.*esc to cancel$/iD', $menu)
                    || !preg_match('/Allow the \S+ MCP server to run tool .+?\?/u', $body)) return null;
                $header = 'Allow the ';
            } else {
                $header = 'Would you like to ';
                $title = strrpos($body, $header);
                $latest = $title === false ? '' : substr($body, $title);
                $terminal = preg_match('/^Would you like to send input to terminal [0-9]+\?/u', $latest);
                $command = str_starts_with($latest, 'Would you like to run the following command?');
                $footer = 'Press enter to confirm or esc to cancel';
                if (!preg_match('/^1\. Yes, proceed \(y\) .*?[23]\. No, and tell Codex\b/u', $menu)
                    || (!str_ends_with($menu, $footer) && !($terminal && $running && str_ends_with($menu, '(esc)')))) return null;
                // A long command can scroll its title out of view. Require the exact native
                // approval and refusal controls, footer and a live transcript in that case.
                if (!$terminal && !$command && (!$running || $body === '' || $title !== false)) return null;
            }
            if ($codex && !$running && ($style !== 'color' || $i !== $y)) return null;
            // Only a local digest survives. Movement inside the same menu is not a new incident.
            $at = strrpos($body, $header);
            return hash('sha256', $client->value."\n".substr($body, $at === false ? -4096 : $at));
        }
        return null;
    }

    public static function classify(AgentClient $client,string $frame,int $x,int $y,bool $running,bool $idle,
        ?string &$dialog = null): string
    {
        // Every actionable prompt needs an alert. The hint-only fallback below
        // also covers partial menus, which must never authorize a choice.
        if (($client === AgentClient::Claude || ($running && !$idle))
            && ($request = NativePermission::parse($client, $frame, $x, $y))) {
            $dialog = self::dialog($client, $request);
            return 'permission';
        }
        $frame = $client->unsuggested($frame,$x,$y);
        $rows = explode("\n",rtrim($frame,"\n"));
        $plain = preg_replace('/\x1b\[[0-9;:]*m/', '', $rows);
        $cursor = $plain[$y] ?? '';
        $dialog = self::permission($client, $rows, $plain, $y, $running, $idle);
        if ($dialog !== null) return 'permission';
        $tail = trim(implode("\n",array_slice($plain,-32)));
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
