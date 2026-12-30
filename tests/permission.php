<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{AgentClient, LinkOutdated, NativePermission, PermissionChannel, PermissionRelay, PermissionTarget};
use Symfony\Component\Uid\Uuid;
use Sowapps\SoHub\Link\PermissionTurnover;

require_once dirname(__DIR__).'/vendor/autoload.php';

(function () use ($argv): void {
    $check = static function (bool $ok, string $test): void {
        if (!$ok) throw new LogicException($test);
    };
    if (($argv[1] ?? null) === '--frames') {
        foreach (array_slice($argv,2) as $path) {
            [$coordinates, $frame] = explode("\n", file_get_contents($path), 2);
            [$x,$y] = array_map('intval', explode(' ', $coordinates));
            $client = AgentClient::from(explode('-', pathinfo($path, PATHINFO_FILENAME))[0]);
            $prompt = NativePermission::parse($client, $frame, $x, $y, $selected);
            $check($prompt !== null, 'Unrecognized sample '.basename($path));
            $check(Sowapps\SoHub\Link\Activity::classify($client,$frame,$x,$y,true,false) === 'permission',
                'Missing activity for '.basename($path));
            echo basename($path).' '.count($prompt['choices']).' choices, selected '.$selected."\n";
        }
    }
    $codex = static fn (string $frame) => NativePermission::parse(AgentClient::Codex, $frame, 1, 12);
    $claude = static fn (string $frame, int $y = 5) => NativePermission::parse(AgentClient::Claude, $frame, 1, $y);
    $command = "Would you like to run the following command?\nEnvironment: local\n"
        ."Reason: A long reason\n  wraps here\n  $ touch fixture.txt";
    $options = "\n  1. Yes, proceed (y)\n\033[34m› 2. Yes, and don't ask again for commands\033[0m\n"
        ."     that start with `touch fixture.txt` (p)\n  3. No, and tell Codex what to do differently (esc)";
    $controls = "\n  Press enter to confirm or esc to cancel\n\n";
    $frame = $command.$options.$controls;
    $prompt = $codex("Private history\n".$frame);
    $check($prompt && $prompt['text'] === $command && $prompt['choices'] === [
        ['id'=>1,'label'=>'Yes, proceed (y)'],
        ['id'=>2,'label'=>"Yes, and don't ask again for commands\n    that start with `touch fixture.txt` (p)"],
        ['id'=>3,'label'=>'No, and tell Codex what to do differently (esc)'],
    ], 'Scope, wrapped labels, order, no leaked history');
    $once = "\n\033[7m› 1. Yes, proceed (y)\033[0m\n  2. No, and tell Codex what to do differently (esc)";
    $check(count($codex($command.$once.$controls)['choices']) === 2, 'Never add a permanent option');
    $terminal = "Would you like to send input to terminal 5185?\nEnvironment: local";
    $check(!$codex($terminal.$once), 'The target alone cannot authorize undisclosed input');
    $terminal .= "\nInput:\n  fixture";
    $check($codex($terminal.$once)['text'] === $terminal, 'Compact terminal with its exact number');
    $tool = "Field 1/1\n  Allow the sample MCP server to\n  run tool \"example\"?\n  input: short...\n"
        ."  \033[1;7m› 1. Allow                   Run the tool and continue\033[0m\n"
        ."    2. Allow for this session  Run the tool and remember this choice for this session\n"
        ."    3. Always allow            Run the tool and remember this choice for future tool calls\n"
        ."    4. Cancel                  Cancel this tool call\n  enter to submit | esc to cancel";
    $mcp = $codex($tool);
    $check($mcp && count($mcp['choices']) === 4 && str_ends_with($mcp['text'], 'input: short...')
        && str_starts_with($mcp['choices'][1]['label'], 'Allow for this session'), 'MCP, native summary and scope');
    foreach ([$command.$options, $command.$controls, $options.$controls, $frame."› Draft\n", $frame."Working … esc to interrupt",
        str_replace('Would you like', 'Another prompt', $frame), str_replace('$ touch', 'touch', $frame),
        str_replace('touch fixture.txt', 'touch…', $frame), str_replace('fixture.txt', "file\u{202e}txt", $frame),
        str_replace('Reason:', str_repeat('x', 8192), $frame), str_replace(' (p)', '', $frame),
        str_replace('(p)', str_repeat('x', 512).' (p)', $frame), str_replace('3. No', '2. No', $frame),
        str_replace('No, and tell', 'No, and allow', $frame), str_replace("\033[34m", '', $frame),
        str_replace("\033[34m", "\033[34m\033[39m", $frame), str_replace('  1.', "\033[7m› 1.", $frame),
        $command."\n".$frame, str_replace('Field 1/1', 'Field 1/2', $tool), str_replace('Always allow', 'Choose me', $tool),
        str_replace('4. Cancel', '5. Cancel', $tool), str_replace('1. Allow', '1. Allow all', $tool),
        str_replace(' | esc to cancel', '', $tool), $tool."\n\n".'❯ Type something',
    ] as $index=>$bad) $check(!$codex($bad), 'Unsafe or incomplete Codex menu '.$index);
    $rule = str_repeat('─', 60);
    $body = "Tool use\n demo — Local Tool: (MCP)\n  path: fixture.txt\n Do you want to proceed?";
    $choices = "\n \033[38;5;153m❯\033[39m 1. Yes\n   2. Yes, and don't ask again for demo — Local commands in /tmp/test\n"
        ."   3. No\n\n tab to amend · esc to cancel";
    $dialog = $rule."\n ".$body.$choices."\n".$rule." ADP ─\n";
    foreach ([[AgentClient::Claude,$dialog,5],[AgentClient::Codex,$tool,1],[AgentClient::Codex,$frame,12]] as [$kind,$menu,$y]) {
        $check(Sowapps\SoHub\Link\Activity::classify($kind,$menu,1,$y,true,false) === 'permission',
            'Every offered decision also raises an actionable alert');
    }
    $snapshot = static fn (string $line, string $sheet) =>
        NativePermission::snapshot(AgentClient::Claude, [$line."\n".$sheet,1,6]);
    $check($snapshot('●',$dialog) === $snapshot('◌',$dialog)
        && $snapshot('●',$dialog) !== $snapshot('●',str_replace('fixture.txt','different.txt',$dialog)),
        'Unrelated animation cannot invalidate an unchanged request or conceal a different one');
    $check($claude($dialog)['text'] === $body && $claude("History\n".$dialog, 6)['text'] === $body,
        'Bound Claude context excludes history and footer');
    $create = str_replace(['Tool use', 'demo — Local Tool: (MCP)', 'proceed?', "and don't ask again for demo — Local commands in /tmp/test"],
        ['Create file', 'fixture.txt', 'create fixture.txt?', 'and switch to accept edits (auto-approve file edits and common file commands) for this session (shift+tab)'],
        $dialog);
    $check(count($claude($create)['choices']) === 3 && $claude(str_replace('tab to amend · ', '', $create)),
        'File edit, full session label and short footer');
    $check(!$claude($dialog, 4) && !$claude(str_replace('❯', '›', $dialog))
        && !$claude(str_replace('Tool use', 'Submit', $dialog)) && !$claude(str_replace('3. No', '3. More', $dialog))
        && !$claude(str_replace('esc to cancel', 'esc to interrupt', $dialog)) && !$claude($dialog."❯ draft"),
        'Claude rejects wrong focus, partial screen, draft and client');

    $target = new class implements PermissionTarget {
        public ?array $visible = null;
        public array $attempts = [];
        public bool $changed = false;
        public string $state = 'answered';
        public bool $delayed = false;
        public function observe(): ?array
        {
            if ($this->delayed) {
                usleep(25_000);
                throw new Sowapps\SoHub\Link\PermissionReadPending();
            }
            return $this->visible;
        }
        public function answer(string $fingerprint, int $choice, int $until, ?Sowapps\SoHub\Link\PermissionTrace $trace = null): string
        {
            if ($this->changed || $fingerprint !== $this->visible['fingerprint'] || hrtime(true) >= $until) return 'failed';
            $this->attempts[] = $choice;
            if ($choice === 4) throw new RuntimeException();
            return $this->state;
        }
    };
    $channel = new class implements PermissionChannel {
        public ?array $decision = null;
        public array $polls = [];
        public array $receipts = [];
        public bool $lost = false;
        public bool $unavailable = false;
        public bool $retired = false;
        public function pollPermission(?array $prompt): ?array
        {
            $this->polls[] = $prompt;
            if ($this->unavailable) throw new RuntimeException();
            if ($this->retired) throw new LinkOutdated();
            return $this->decision;
        }
        public function reportPermission(string $ticket, string $state): void
        {
            $this->receipts[$ticket] = $state;
            if ($this->lost) throw new RuntimeException();
        }
    };
    $events = [];
    $relay = new PermissionRelay($channel, $target, static function ($prompt, $event, $ticket, $choice, $digit, $elapsed) use (&$events) {
        $events[] = [$prompt, $event->value, $ticket, $choice, $digit, $elapsed];
    });
    $check(!$relay->beforeDelivery() && !$channel->polls, 'No idle announcements');
    $target->visible = $prompt + ['fingerprint'=>'exact-local-identity'];
    $check(!$relay->beforeDelivery() && !$relay->beforeDelivery() && count($channel->polls) === 2
        && $channel->polls[0] === $channel->polls[1] && !isset($channel->polls[0]['fingerprint']), 'Stable offer, private fingerprint');
    $first = $channel->polls[0]['id'];
    $menu = Sowapps\SoHub\Link\Activity::dialog(AgentClient::Codex,$prompt);
    $alerts = [];
    $reporter = new Sowapps\SoHub\Link\ActivityReporter(
        static function (&$dialog) use ($menu) { $dialog=$menu; return 'permission'; },
        static function ($state,$incident,$flags) use (&$alerts) { $alerts[] = [$incident,$flags]; },
        static fn ($dialog) => Sowapps\SoHub\Link\Activity::matchingOffer($relay,AgentClient::Codex,$dialog)
    );
    $target->visible = null;
    $relay->beforeDelivery();
    $reporter->tick(0,1);
    $check($alerts[0][1] === ['permission_offer'=>true], 'First structured observation cannot raise an unbound alert');
    $target->visible = $prompt + ['fingerprint'=>'exact-local-identity'];
    $relay->beforeDelivery();
    $first = end($channel->polls)['id'];
    $check($alerts[0][0] !== $first, 'Provisional observation cannot match the fresh incident');
    $alerts = [];
    $reporter->tick(1,1);
    $reporter->tick(2,1);
    $check($relay->offered(static fn ($offer) => $offer['text']===$prompt['text'])===$first
        && !$relay->offered(static fn () => false),'A substitute matcher can accept or refuse the same offer');
    $check($alerts === [[$first,['permission_offer'=>true]]] &&
        !Sowapps\SoHub\Link\Activity::matchingOffer($relay,AgentClient::Claude,$menu),
        'Same open menu stays quiet. A different client cannot claim the alert');
    $ticket = (string) Uuid::v4();
    $valid = ['ticket'=>$ticket, 'prompt'=>$first, 'choice'=>2];
    foreach ([['ticket'=>'other'], ['choice'=>4], ['choice'=>'2'], ['keys'=>'Enter'], ['prompt'=>(string) Uuid::v4()]] as $bad) {
        $channel->decision = $bad + $valid;
        $check(!$relay->beforeDelivery() && !$target->attempts, 'Unknown choice, stale prompt or extra input');
    }
    $channel->decision = $valid;
    $channel->lost = true;
    $check($relay->beforeDelivery() && !$relay->beforeDelivery() && $target->attempts === [2]
        && $channel->receipts[$ticket] === 'answered', 'No second answer on a lost receipt');
    $reporter->tick(3,1);
    $check(count($alerts)===2 && $alerts[1][0] === end($channel->polls)['id'] && $alerts[1][0] !== $first,
        'Adjacent identical offers have separate alerts even before the next heartbeat');
    $target->visible = null;
    $before = count($channel->polls);
    $check(!$relay->beforeDelivery() && !$relay->beforeDelivery() && count($channel->polls) === $before+1
        && end($channel->polls) === null, 'Exactly one clear even with an unrelated decision');
    $target->visible = $prompt + ['fingerprint'=>'exact-local-identity'];
    $check(!$relay->beforeDelivery() && end($channel->polls)['id'] !== $first && $target->attempts === [2],
        'Identical later occurrence cannot inherit an old answer');
    $channel->lost = false;
    $target->changed = true;
    $channel->decision = ['ticket'=>$ticket=(string) Uuid::v4(), 'prompt'=>end($channel->polls)['id'], 'choice'=>1];
    $check($relay->beforeDelivery() && $channel->receipts[$ticket] === 'failed' && $target->attempts === [2],
        'A changed local target prevents the effect');
    $target->changed = false;
    $target->visible = $mcp + ['fingerprint'=>'tool'];
    $channel->unavailable = true;
    $check(!$relay->beforeDelivery(), 'A permission outage cannot fail delivery');
    $channel->unavailable = false;
    $check(!$relay->beforeDelivery(), 'Fresh offer after an outage');
    $old = end($channel->polls)['id'];
    $channel->retired = true;
    $check(!$relay->beforeDelivery(), 'An expired offer grants no input');
    $channel->retired = false;
    $check(!$relay->beforeDelivery() && end($channel->polls)['id'] !== $old, 'Re-observe only after explicit retirement');
    $channel->decision = ['ticket'=>$ticket=(string) Uuid::v4(), 'prompt'=>end($channel->polls)['id'], 'choice'=>4];
    $check($relay->beforeDelivery() && !$relay->beforeDelivery() && $channel->receipts[$ticket] === 'unknown'
        && $target->attempts === [2,4], 'Uncertain refusal never retried');
    $last = end($events);
    $matched = array_values(array_filter($events, fn ($e) => $e[1] === 'same_observation' && $e[2] === hash('sha256', $ticket)));
    $check(count($matched) === 1 && end($channel->polls)['id'] !== $channel->decision['prompt']
        && $last[0] !== $matched[0][0], 'New offer after an uncertain press with an unchanged screen');
    $channel->decision = null;
    foreach (['withdrawal_acknowledged','withdrawal_lost','expired'] as $outcome) {
        $target->visible = null;
        $channel->unavailable = $outcome === 'withdrawal_lost';
        $channel->retired = $outcome === 'expired';
        $before = count($events);
        $check(!$relay->beforeDelivery() && !$relay->beforeDelivery() && count($events) === $before + 2
            && $events[$before][1] === 'withdrawn' && $events[$before][0] === $last[0]
            && end($events)[0] === $last[0] && end($events)[1] === $outcome, 'Withdrawal evidence '.$outcome);
        $channel->unavailable = $channel->retired = false;
        $target->visible = $mcp + ['fingerprint'=>'tool'];
        $check(!$relay->beforeDelivery() && end($events)[0] !== $last[0] && $target->attempts === [2,4],
            'No replay after local withdrawal');
        $last = end($events);
    }
    $claims = array_values(array_filter($events, static fn ($row) => $row[1] === 'claimed'));
    $check(array_column($claims, 3) === [2,1,4] && count(array_unique(array_column($claims, 0))) === 3
        && end($claims)[2] === hash('sha256', $ticket), 'Independent claim traces, even for adjacent menu choices');
    $check(!array_filter(array_column($events, 4)), 'An abstract target must not invent a tmux key');
    foreach (['offered','invalid_decision','not_sent','report_lost','unconfirmed','poll_lost','expired'] as $required) {
        $check(in_array($required, array_column($events, 1), true), 'Missing evidence for '.$required);
    }
    $target->visible = $mcp + ['fingerprint'=>'same'];
    $channel->lost = true;
    $channel->unavailable = $channel->retired = false;
    $channel->decision = null;
    $relay->beforeDelivery();
    foreach (['different','identical','successor','answered','unknown','failed'] as $state) {
        $target->state = $state;
        $id = end($channel->polls)['id'];
        $channel->decision = ['ticket'=>$ticket=(string) Uuid::v4(), 'prompt'=>$id, 'choice'=>1];
        $count = count($target->attempts);
        $check($relay->beforeDelivery() && $channel->receipts[$ticket] === $state
            && !$relay->beforeDelivery() && end($channel->polls)['id'] !== $id
            && count($target->attempts) === $count+1, 'New explicit decision even if receipt lost for '.$state);
    }

    require __DIR__.'/permission-load.php';
    $call = fn ($id) => json_encode(['type'=>'response_item','payload'=>['type'=>'function_call',
        'name'=>'read','namespace'=>'mcp__test','call_id'=>$id]])."\n";
    $out = json_encode(['type'=>'response_item','payload'=>['type'=>'function_call_output','call_id'=>'one']])."\n";
    $start = json_encode(['type'=>'event_msg','payload'=>['type'=>'task_started','turn_id'=>'turn']])."\n";
    $successor = fn ($after, $before = null) => PermissionTurnover::confirmed(AgentClient::Codex,
        'thread', 'turn', 'Allow the test MCP server to run tool "read"?', $before ?? $start.$call('one'), $after);
    $check($successor($out.$call('two')), 'One unique completed tool followed by the same tool');
    foreach ([$out, $call('two'), $out.$call('one'), $out.$call('two').$call('three'),
        $out.str_replace('read','write',$call('two')), $out."{}\n".$call('two'), $out.trim($call('two')),
        str_replace('one','other',$out).$call('two')] as $after) {
        $check(!$successor($after), 'Ambiguity is never a successor');
    }
    $ended = $call('early').str_replace('one','early',$out);
    $check($successor($out.$call('two'), $start.$ended.$call('one'))
        && !$successor($out.$call('two'), $start.$call('zero').$ended.$call('one'))
        && !$successor($out.$call('two'), $call('one')), 'Require a known turn and no outstanding parallel calls');
    $user = json_encode(['type'=>'user','sessionId'=>'thread','uuid'=>'turn'])."\n";
    $tool = json_encode(['type'=>'assistant','sessionId'=>'thread','message'=>['content'=>[
        ['type'=>'tool_use','name'=>'mcp__test__read','id'=>'one']]]])."\n";
    $result = json_encode(['type'=>'user','sessionId'=>'thread','message'=>['content'=>[
        ['type'=>'tool_result','tool_use_id'=>'one']]]])."\n";
    $claudeNext = fn ($after, $before) => PermissionTurnover::confirmed(AgentClient::Claude,
        'thread', 'turn', "Tool use\n test — Read Tool:", $user.$before, $after);
    $next = $result.str_replace('one','two',$tool);
    $check($claudeNext($next,$tool) && !$claudeNext($next, $tool.$tool)
        && !$claudeNext(str_replace('thread','other',$next), $tool), 'Claude excludes concurrent and foreign calls');
    echo "Native permission layouts, scopes, stale decisions, substitute ports and uncertain results passed.\n";
})();
