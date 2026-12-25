<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

// Claude editor rows recorded from Claude Code 2.1.358, focused and unfocused,
// with and without a session name in the upper rule. No terminal is used.
require_once dirname(__DIR__).'/vendor/autoload.php';

use Sowapps\SoHub\Link\{Activity, AgentClient};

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
    foreach (['narrower' => str_repeat('─', 30).' Orion · Claude ─', 'open ended' => str_repeat('─', 44).' Orion · Claude',
        'prose' => str_pad('  ─ Orion · Claude ─', 60), 'missing' => ''] as $name => $rule) {
        $must($state($rule, $lead.$cursor, 2), false, $name.' upper rule');
    }
    $must($state($titled, $lead.$cursor, 2, null, '', $titled), false, 'titled lower rule');
    $frame = static fn (string $row, string $below) => implode("\n", ['', '', $titled, $row, $plain, $below, '']);
    foreach ([[$lead, 2, $footer, 'idle'], [$lead.'Draft', 7, $footer, 'draft'],
        [$lead, 2, $footer.' · esc to interrupt', 'working']] as [$row, $x, $below, $expected]) {
        $must(Activity::classify(AgentClient::Claude, $frame($row, $below), $x, 3, false, true) === $expected, true, 'state '.$expected);
    }
})();
echo "Claude titled and unfocused editor, drafts, spaces and busy refusal passed.\n";
