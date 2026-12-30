<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{NativeTranscript, TmuxPermission};

// Only the disposable loopback MCP exercise may answer its own fake server.
if (!preg_match('~^/tmp/sohub-mcp-[a-zA-Z0-9_-]+$~D', $directory)
    || !is_file($directory.'/fixture') || !str_starts_with($argv[6], $directory.'/')) {
    throw new LogicException('Expected an isolated permission exercise');
}
$device = new TmuxPermission($session, new NativeTranscript($editor, $argv[6]), static fn () => false);
$frame = $device->observe();
if (!$frame || !preg_match('/Allow the other MCP server to run tool "sohub_plan"|other — Sohub Plan Tool:/u', $frame['text'])) {
    throw new LogicException('Expected a complete local model request');
}
$index = match ($argv[7]) {
    'once' => 1,
    'session' => 2,
    'always' => $name === 'codex' ? 3 : 2,
    'refuse' => count($frame['choices']),
};
echo json_encode([$frame['choices'][$index-1]['label'],
    $device->answer($frame['fingerprint'], $index, hrtime(true)+2_500_000_000)], JSON_THROW_ON_ERROR);
