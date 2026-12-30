<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{NativeTranscript, PermissionTrace, TmuxPermission};
use Symfony\Component\Uid\Uuid;

// Only the disposable loopback MCP exercise may answer its own fake server.
if (!preg_match('~^/tmp/sohub-mcp-[a-zA-Z0-9_-]+$~D', $directory)
    || !is_file($directory.'/fixture') || !str_starts_with($argv[6], $directory.'/')) {
    throw new LogicException('Expected an isolated permission exercise');
}
$device = new TmuxPermission($session, new NativeTranscript($editor, $argv[6]), static fn () => false);
$frame = $device->observe();
$menu = match ($argv[8] ?? 'plan') {
    'plan' => '/Allow the other MCP server to run tool "sohub_plan"|other — Sohub Plan Tool:/u',
    'tasks', 'task_update' => '/Allow the sohub_session MCP server to run tool "sohub_'.$argv[8].'"/u',
};
if (!$frame || !preg_match($menu, $frame['text'])) {
    throw new LogicException('Expected a complete local model request');
}
$index = match ($argv[7]) {
    'once' => 1,
    'session' => 2,
    'always' => $name === 'codex' ? 3 : 2,
    'refuse' => count($frame['choices']),
};
$events = [];
$trace = new PermissionTrace((string) Uuid::v4(), static function ($id, $event, $ticket, $choice, $digit) use (&$events) {
    if ($digit !== null) $events[] = [$event->value, $choice, $digit];
});
$trace->claim($index, (string) Uuid::v4());
$state = $device->answer($frame['fingerprint'], $index, hrtime(true)+2_500_000_000, $trace);
if ($events !== [['key_attempt', $index, $index], ['tmux_accepted', $index, $index]]) {
    throw new LogicException('Expected exactly one guarded shortcut and its tmux receipt');
}
echo json_encode([$frame['choices'][$index-1]['label'], $state], JSON_THROW_ON_ERROR);
