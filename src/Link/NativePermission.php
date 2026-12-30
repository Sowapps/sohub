<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Match a complete native bottom sheet, including the scope, selected row, refusal and controls. */
final class NativePermission
{
    /** A spinner above the Claude sheet changes between reads. Bind the sheet,
     * its focus and geometry without including unrelated transcript animation. */
    public static function snapshot(AgentClient $client, array $sample): ?array
    {
        [$frame, $x, $y] = $sample;
        $prompt = self::parse($client, $frame, $x, $y, $selected);
        if (!$prompt) return null;
        return [$prompt, $selected, $x, $y, $client === AgentClient::Codex ? $frame : null];
    }

    /** @return array{text:string,choices:list<array{id:int,label:string}>}|null */
    public static function parse(AgentClient $client, string $frame, int $x, int $y, ?int &$selected = null): ?array
    {
        $selected = null;
        if ($x < 0 || $y < 0 || !mb_check_encoding($frame, 'UTF-8')) return null;
        $raw = explode("\n", $frame);
        $rows = array_map(static fn ($row) => rtrim($row, ' '), preg_replace('/\x1b\[[0-9;:]*m/', '', $raw));
        $claude = $client === AgentClient::Claude;
        $arrow = $claude ? '❯' : '›';
        while ($rows && end($rows) === '') array_pop($rows);
        if ($claude && preg_match('/^─{20,}(?: [^›❯]+ ─+)?$/uD', end($rows) ?: '')) array_pop($rows);
        if (!$rows) return null;
        $footer = trim(end($rows), ' ');
        if ($claude && preg_match('/^(?:tab to amend · )?esc to cancel$/iD', $footer)) {
            $kind = 'claude';
        } elseif (!$claude && preg_match('/^enter to submit [|·] esc to cancel$/uD', $footer)) {
            $kind = 'mcp';
        } elseif (!$claude && $footer === 'Press enter to confirm or esc to cancel') {
            $kind = 'command';
        } elseif (!$claude && str_ends_with($footer, '(esc)')) {
            $kind = 'terminal';
        } else {
            return null;
        }
        if ($kind !== 'terminal') array_pop($rows);
        while ($rows && end($rows) === '') array_pop($rows);
        $first = count($rows)-1;
        while ($first >= 0 && !preg_match('/^ *(?:'.$arrow.' +)?1\. +/u', $rows[$first])) --$first;
        if ($first < 1) return null;
        $labels = [];
        for ($i = $first; $i < count($rows); ++$i) {
            if (preg_match('/^( *)('.$arrow.' +)?([1-9])\. +(.+)$/uD', $rows[$i], $parts)) {
                $id = (int)$parts[3];
                if ($id !== count($labels)+1) return null;
                if ($parts[2] !== '') {
                    if ($selected !== null || !Activity::selection($raw[$i])
                        || ($claude && ($i !== $y || $x !== strlen($parts[1])))) return null;
                    $selected = $id;
                }
                $labels[$id] = $parts[4];
            } elseif (preg_match('/^ {4,}(?! *[0-9]+\. )([^ ].*)$/uD', $rows[$i], $wrap)) {
                // Preserve visible line breaks, including wraps within one path.
                $labels[count($labels)] .= "\n    ".$wrap[1];
            } else {
                return null;
            }
        }
        if (!$selected || !self::menu($kind, str_replace("\n    ", ' ', $labels))) return null;
        $choices = [];
        foreach ($labels as $id=>$label) {
            if (strlen($label) > 512 || preg_match('/[›❯\p{Cc}\p{Cf}\p{Zl}\p{Zp}…]|\.\.\.|\b[1-9]\. (?:Yes|Allow|Cancel|No)\b/u',
                str_replace("\n    ", ' ', $label))) {
                return null;
            }
            $choices[] = compact('id','label');
        }
        $body = array_slice($rows, 0, $first);
        $text = $claude ? self::claude($body) : self::codex($kind, $body);
        if (!$text || strlen($text) > 8192 || preg_match('/[›❯\p{Cc}\p{Cf}\p{Zl}\p{Zp}]|esc to (?:cancel|interrupt)/iu',
            str_replace("\n", '', $text))) return null;
        return compact('text','choices');
    }

    private static function menu(string $kind, array $labels): bool
    {
        if ($kind === 'mcp') {
            $plain = array_map(static fn ($label) => preg_replace('/ +/', ' ', $label), $labels);
            return count($plain) === 4 && in_array($plain[1], ['Allow','Allow Run the tool and continue'], true)
                && in_array($plain[2], ['Allow for this session',
                    'Allow for this session Run the tool and remember this choice for this session'], true)
                && in_array($plain[3], ['Always allow',
                    'Always allow Run the tool and remember this choice for future tool calls'], true)
                && in_array($plain[4], ['Cancel','Cancel Cancel this tool call'], true);
        }
        if ($kind === 'claude') {
            return $labels[1] === 'Yes' && end($labels) === 'No' && (count($labels) === 2
                || (count($labels) === 3 && preg_match("/^Yes, (?:allow for this session|and don't ask again for .+"
                    ."|and switch to accept edits \\(.+\\) for this session \\(shift\\+tab\\))$/D", $labels[2])));
        }
        return $labels[1] === 'Yes, proceed (y)' && end($labels) === 'No, and tell Codex what to do differently (esc)'
            && (count($labels) === 2 || (count($labels) === 3
                && preg_match("/^Yes, and don't ask again for commands that start with .+ \\(p\\)$/D", $labels[2])));
    }

    private static function codex(string $kind, array $rows): ?string
    {
        // Never take a second prompt embedded in a command as the real title.
        if (count(preg_grep('/^ *(?:Would you like to (?:run the following command|send input to terminal)|Allow the .*MCP server)/', $rows)) > 1) return null;
        for ($i = count($rows)-1; $i >= 0; --$i) {
            if (!preg_match('/^ *(?:Would you like to |Allow the )/', $rows[$i])) continue;
            $text = trim(implode("\n", array_slice($rows, $i)), " \n");
            if ($kind === 'mcp') {
                if (trim($rows[$i-1] ?? '') !== 'Field 1/1'
                    || !preg_match('/^Allow the [\w.-]+ MCP server to run tool "[\w.-]+"\?($| )/D',
                        preg_replace('/\s+/', ' ', $text))) return null;
                // Native summaries may end in "...". Keep them verbatim, never reconstruct hidden arguments.
                return $text;
            }
            if (preg_match('/^Would you like to send input to terminal [0-9]+\?\n+ *Environment: \S+/', $text)) {
                return preg_match('/\n *Input: *\n+ *\S/u', $text) && !preg_match('/…|\.\.\.$/mu', $text) ? $text : null;
            }
            if ($kind !== 'command'
                || !preg_match('/^Would you like to run the following command\?\n+ *Environment: \S+\n/', $text)
                || !preg_match('/\n *\$ \S/', $text) || preg_match('/…|\.\.\.$/mu', $text)) return null;
            return $text;
        }
        return null;
    }

    private static function claude(array $rows): ?string
    {
        for ($i = count($rows)-1; $i >= 0; --$i) {
            if (!preg_match('/^─{20,}$/uD', $rows[$i])) continue;
            if (!in_array(trim($rows[$i+1] ?? ''), ['Tool use','Bash command','Create file','Edit file',
                'Read file','Fetch','Web search'], true)) return null;
            $text = trim(implode("\n", array_slice($rows, $i+1)), " \n");
            if (!preg_match('/\n *Do you want to (?:create|make|proceed|allow|edit|run)\b[^?]*\?$/uD', $text, $question)
                || trim(substr($text, strlen(trim($rows[$i+1])), -strlen($question[0]))) === '') return null;
            return $text;
        }
        return null;
    }
}
