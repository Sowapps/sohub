<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Claude editor rows recorded from Claude Code 2.1.358, focused and unfocused,
// with and without a session name in the upper rule. No terminal is used.
require_once dirname(__DIR__).'/vendor/autoload.php';

use Sowapps\SoHub\Link\{Activity, AgentClient, TmuxCancellation};

(function (): void {
    $plain = "\033[38;5;244m".str_repeat('─', 60);
    $titled = "\033[38;5;244m".str_repeat('─', 43).' Orion · Claude ─';
    $lead = "\033[39m❯\u{00a0}";
    $cursor = "\033[7m \033[0m";
    $footer = '  ⏵⏵ auto mode on (shift+tab to cycle) · ← for agents';
    $state = static fn (string $above, string $row, int $x, ?string $expected = null, string $below = '', string $under = ''): bool
        => AgentClient::Claude->matches(implode("\n", ['', '', $above, $row, $under ?: $plain, $below ?: $footer, '']), $x, 3, $expected);
    $must = static function (bool $actual, bool $expected, string $case): void {
        if ($actual !== $expected) {
            throw new RuntimeException($case);
        }
    };
    foreach (['plain' => $plain, 'titled' => $titled] as $name => $rule) {
        $must($state($rule, $lead.$cursor, 2), true, $name.' focused');
        $must($state($rule, $lead, 2), true, $name.' unfocused');
        $must($state($rule, $lead.'Draft'.$cursor, 7, 'Draft'), true, $name.' exact paste');
        $must($state($rule, $lead.'Draft', 7, 'Draft'), true, $name.' exact paste without focus');
        $must($state($rule, $lead.'Draft', 7), false, $name.' foreign draft');
        $must($state($rule, $lead.'Draft', 2), false, $name.' draft with the cursor at its start');
        $must($state($rule, $lead."\033[7mD\033[0mraft", 2), false, $name.' focused draft at its start');
        // The terminal trims typed trailing spaces. The cursor position still shows them.
        $must($state($rule, $lead, 5), false, $name.' typed spaces');
        $must($state($rule, $lead.'Draft', 8, 'Draft'), false, $name.' paste followed by a typed space');
        $must($state($rule, $lead.$cursor, 2, null, $footer.' · esc to interrupt'), false, $name.' busy');
        $must($state($rule, $lead, 2, null, $footer.' · esc to interrupt'), false, $name.' busy without focus');
    }
    // tmux drops the spaces at the end of a row. Without a drawn cursor, only its position shows them.
    $must($state($titled, $lead.'Two words', 12, 'Two words '), true, 'typed space at the end of a row');
    $must($state($titled, $lead.'Two words', 11, 'Two words '), false, 'missing space at the end of a row');
    $must($state($titled, $lead.'Two words', 12, 'Two words'), false, 'unexpected space at the end of a row');
    $twoRows = implode("\n",['','',$plain,$lead.'k'.$cursor,'  another line',$plain,$footer,'']);
    $must(AgentClient::Claude->visibleInput($twoRows,3,3,60)===null,true,'never read a partial draft');
    $full = $lead.str_repeat('x', 58);
    $wrapped = static fn (string $last, int $x, string $expected): bool => AgentClient::Claude->matches(
        implode("\n", ['', '', $titled, $full, $last, $plain, $footer, '']), $x, 4, $expected);
    $must($wrapped('', 2, str_repeat('x', 58).' '), true, 'space beyond a full row');
    $must($wrapped('', 2, str_repeat('x', 58).' y'), false, 'missing word after a full row');
    $must($wrapped('  y', 3, str_repeat('x', 58).' '), false, 'unexpected word after a full row');
    foreach ([str_repeat('a b ', 120).'end', 'c'.str_repeat('a b ', 120).'end', str_repeat('é', 400), 'Short'] as $text) {
        $parts = Sowapps\SoHub\Link\TmuxEditor::chunks($text);
        $must(implode('', $parts) === $text && !array_filter($parts, static fn ($part) => str_ends_with($part, ' ') || mb_strlen($part) > 160),
            true, 'complete parts that never end with a space');
    }
    // Recorded during work: dimmed prompt, color reset inside the cursor, hint hidden while typing.
    $busyLead = "\033[38;5;248m❯\u{00a0}";
    $busyCursor = "\033[7m\033[39m \033[0m";
    $busy = $footer.' · esc to interrupt';
    $guide = static fn (string $row, int $x, ?string $expected, string $below): bool => AgentClient::Claude->matches(
        implode("\n", ['', '', $titled, $row, $plain, $below, '']), $x, 3, $expected, true);
    $must($guide($busyLead.$busyCursor, 2, null, $busy), true, 'guidance on an empty busy editor');
    $must($guide($busyLead, 2, null, $busy), true, 'guidance without focus');
    $must($guide($busyLead.$busyCursor, 2, null, $footer), false, 'guidance needs a busy screen');
    $must($guide($busyLead.'Draft'.$busyCursor, 7, null, $busy), false, 'guidance never joins a draft');
    $must($guide($lead.'Draft'.$cursor, 7, 'Draft', $footer), true, 'exact guidance paste without the hint');
    $must($guide($busyLead."\033[2mPress up to edit queued messages\033[0m", 2, null, $busy), false, 'one queued message at a time');
    $must($guide($busyLead.$busyCursor, 2, null, 'Do you want to proceed? Allow once · esc to cancel'), false, 'guidance never answers a permission');
    $must($state($titled, $busyLead.$busyCursor, 2, null, $busy), false, 'an ordinary message waits for the end of work');
    foreach (['narrower' => str_repeat('─', 30).' Orion · Claude ─', 'open ended' => str_repeat('─', 44).' Orion · Claude',
        'prose' => str_pad('  ─ Orion · Claude ─', 60), 'missing' => ''] as $name => $rule) {
        $must($state($rule, $lead.$cursor, 2), false, $name.' upper rule');
    }
    $must($state($titled, $lead.$cursor, 2, null, '', $titled), false, 'titled lower rule');
    $frame = static fn (string $row, string $below) => implode("\n", ['', '', $titled, $row, $plain, $below, '']);
    // Recorded at rest on 2.1.358: Claude proposes a next message in dim text. Nobody typed it.
    $hint = "\033[39m❯\u{00a0}\033[2mCorrige le blocage des messages du téléphone\033[0m";
    $focused = "\033[39m❯\u{00a0}\033[7mC\033[0m\033[2morrige le blocage\033[0m";
    $joined = "\033[39m❯\u{00a0}\033[7mF\033[0;2mixture metadata\033[0m";
    $long = "\033[39m❯\u{00a0}\033[2mCorrige le blocage des messages\n  du téléphone\033[0m";
    foreach (['at rest' => $hint, 'focused' => $focused, 'joined' => $joined, 'wrapped' => $long] as $name => $row) {
        $must($state($rule = $titled, $row, 2), true, $name.' suggestion leaves the editor empty');
        $must(Activity::classify(AgentClient::Claude, implode("\n", ['', '', $rule, $row, $plain, $footer, '']), 2, 3, false, true) === 'idle',
            true, $name.' suggestion is not a draft');
    }
    $question = $plain."\n  Submit\n  Choose one\n  \033[7m❯ 1. First\033[0m\n    2. Type something\n  Enter to select · Esc to cancel\n".$plain;
    $prompt = "Field 1/1\nAllow the sample MCP server to run tool \"example\"?\n"
        ."\033[7m› 1. Allow\033[0m\n  2. Allow for this session\n  3. Always allow\n  4. Cancel\nenter to submit · esc to cancel";
    $permission = static fn (string $body, bool $live) =>
        Activity::classify(AgentClient::Codex, $body, 0, 2, $live, false) === 'permission';
    $must($permission($prompt,true),true,'live MCP permission');
    $must($permission($prompt,false),false,'past permission');
    $must($permission(str_replace("\033[7m",'',$prompt),true),false,'unselected permission text');
    $menu = "\033[34m› 1. Yes, proceed (y)\033[0m\n  2. Yes, and don't ask again for commands\n"
        ."     that start with this prefix\n  3. No, and tell Codex what to do differently (esc)";
    $controls = "\nPress enter to confirm or esc to cancel";
    $command = "Would you like to run the following command?\nEnvironment: local\n"
        ."Reason: A long reason\n  wraps here\n  $ touch fixture.txt\n";
    $terminal = "Would you like to send input to terminal 5185?\nEnvironment: local\n";
    $tool = str_replace(["\033[7m", 'sample MCP server to run tool '],
        ["\033[48;2;30;35;40m\033[38;5;75m", "sohub_session MCP server to\n  run tool "], $prompt);
    $old = $prompt."\n\n";
    foreach ([$command.$menu.$controls, $terminal.$menu.$controls, $terminal.$menu,
        str_repeat("  command continuation\n", 40).$menu.$controls, $tool,
        str_replace("\033[34m", "\033[48;2;38;38;38m", $command.$menu.$controls),
        str_replace("\033[34m", "\033[48;2;38;38;38m\033[39m", $command.$menu.$controls),
        str_replace("\033[34m", "\033[1;7m", $command.$menu.$controls)] as $i => $live) {
        $must($permission($live, true), true, 'active permission '.$i);
        $must($permission($old.$live, true), true, 'permission after a quoted prompt '.$i);
        $must($permission($live."\nWorking … esc to interrupt", true), false, 'former permission '.$i);
        $must($permission($live."\n› Draft\n".$plain, true), false, 'former permission over a draft '.$i);
        $must(TmuxCancellation::dismissible(AgentClient::Codex, $live, 0, 2), false, 'manual only '.$i);
    }
    $must($permission($terminal.$menu.$controls, false),true,'live colored selection without a running hint');
    $must(Activity::classify(AgentClient::Codex, $terminal.$menu.$controls, 0, 2, false, true) === 'permission',
        false, 'completed transcript never recovers a permission');
    foreach (["\033[0m", "\033[37m", "\033[34m\033[39m", ''] as $inactive) {
        $must($permission($command.str_replace("\033[34m", $inactive, $menu).$controls,true),
            false,'unselected command');
    }
    $must($permission($command.$menu,true), false,'missing command footer');
    $must($permission($terminal.$menu.$controls."\n".$command.$menu,true), false,'earlier terminal title reused');
    $must($permission($terminal."  $ ls", true),false,'question alone');
    $must($permission($command.str_replace('No, and tell Codex','No other controls',$menu).$controls,true),
        false,'missing rejection option');
    $must($permission($old."Status\n  \033[34m› 1. Local\033[0m\n".$controls,true),
        false,'unrelated menu under a quoted permission');
    $dialog = static function (string $body): ?string {
        Activity::classify(AgentClient::Codex, $body, 0, 2, true, false, $id);
        return $id;
    };
    $same = str_replace(["\033[34m› 1.",'  3. No'], ['  1.',"\033[34m› 3. No"], $menu);
    $key = $dialog($terminal.$menu.$controls);
    $must($key !== null && $dialog($old.$terminal.$same.$controls) === $key
        && $dialog(str_replace('5185','5186',$terminal).$menu.$controls) !== $key
        && $dialog('Working … esc to interrupt') === null, true, 'one local incident per active prompt');
    $allow = "Do you want to proceed?\n  Reason: wrapped\n    here\n"
        ." \033[38;5;153m❯ 1. Yes\033[0m\n   2. Yes, allow for this session\n   3. No\n esc to cancel";
    $must(Activity::classify(AgentClient::Claude, $allow, 1, 3, false, true)==='permission', true,
        'Claude live styled selection');
    $must(Activity::classify(AgentClient::Claude, $allow, 1, 4, false, true)==='permission', false,
        'Claude historical selection');
    $must(TmuxCancellation::dismissible(AgentClient::Claude, $allow, 1, 3), false, 'Claude permission cannot auto-dismiss');
    $must(Activity::classify(AgentClient::Claude,$question,2,3,false,true)==='question',true,'native selection waits for a person');
    $must(Activity::classify(AgentClient::Claude,$question,2,2,false,true)==='question',false,'a past selection is not live');
    $must(AgentClient::Claude->matches($question,2,3,null,true),false,'a question never accepts mobile text');
    $must($state($titled, $hint, 46), false, 'accepted suggestion becomes a draft');
    $must($state($titled, $lead."Mine \033[2mhint\033[0m", 2), false, 'typed text before dim text');
    $must($state($titled, $lead."\033[2mhint\033[0m mine", 2), false, 'typed text after dim text');
    $must($state($titled, $hint, 2, null, $footer.' · esc to interrupt'), false, 'suggestion on a busy screen');
    $must($state($titled, $lead."\033[2mPress up to edit queued messages\033[0m", 2), false, 'queued message hint');
    foreach ([[$lead, 2, $footer, 'idle'], [$lead.'Draft', 7, $footer, 'draft'],
        [$lead, 2, $footer.' · esc to interrupt', 'working']] as [$row, $x, $below, $expected]) {
        $must(Activity::classify(AgentClient::Claude, $frame($row, $below), $x, 3, false, true) === $expected, true, 'state '.$expected);
    }
})();
echo "Claude titled and unfocused editor, drafts, spaces and busy refusal passed.\n";
