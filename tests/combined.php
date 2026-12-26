<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{NativeTranscript, Submission, TmuxPrompt, TurnBuffer};
use Symfony\Component\Uid\Uuid;

// A private fixture under the disposable client's test home. Never touch the real journal.
(static function () use ($directory, $argv, $session, $editor): void {
    $project = dirname($argv[6], 2).'/combined-test';
    if (!str_starts_with($project, $directory.'/') || !mkdir($project, 0700)) throw new LogicException('Fixture home');
    $file = $project.'/'.basename($argv[6]);
    $thread = basename($file, '.jsonl');
    $first = (string) Uuid::v7();
    $last = (string) Uuid::v7();
    $input = static fn ($id) => '[SoHub '.$id.'] read';
    $entry = static fn ($id, $root = null) => ['message'=>$id, 'literal'=>$input($id), 'running'=>$root,
        'after'=>null, 'offset'=>3, 'files'=>0, 'queued'=>false];
    $record = static fn ($type, $parent, $extra) => $extra + ['sessionId'=>$thread, 'type'=>$type, 'uuid'=>(string) Uuid::v4(),
        'parentUuid'=>$parent, 'isSidechain'=>false];
    $one = $record('user', null, ['message'=>['role'=>'user', 'content'=>$input($first)]]);
    $two = $record('user', $one['uuid'], ['message'=>['role'=>'user', 'content'=>$input($last)]]);
    $boundary = $record('system', null, ['subtype'=>'compact_boundary', 'logicalParentUuid'=>$two['uuid']]);
    $answer = $record('assistant', $boundary['uuid'], ['message'=>['role'=>'assistant',
        'content'=>[['type'=>'text', 'text'=>'combined answer']], 'stop_reason'=>'end_turn']]);
    $end = $record('system', $answer['uuid'], ['subtype'=>'turn_duration']);
    $append = static fn ($row) => file_put_contents($file, json_encode($row, JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
    try {
        file_put_contents($file, "{}\n");
        $append($one);
        $memory = fopen('php://memory','w+');
        $buffer = new TurnBuffer($memory, [$session->instance]);
        $readers = [$entry($first)];
        if (Submission::Unknown->needsObservation(false, true)) $readers[] = $entry($last, $one['uuid']);
        $buffer->save(['ack'=>null, 'files'=>[], 'intent'=>null, 'pending'=>$readers, 'late'=>[
            'message'=>$last, 'until'=>time()+60, 'proof'=>['input'=>['evidence'=>'transmitted'], 'expected_revision'=>2]]]);
        $resume = static function () use ($session, $editor, $file, $buffer) {
            $prompt = new TmuxPrompt($session, new NativeTranscript($editor, $file));
            $prompt->attach($buffer);
            return $prompt;
        };
        $reader = $resume();
        $sent = [];
        $send = static function ($intent) use (&$sent) { $sent[] = $intent['input']; };
        if ($reader->relay($send) || $reader->acknowledgement()) throw new LogicException('Too soon');
        foreach ([$two,$boundary,$answer,$end] as $row) $append($row);
        if ($reader->relay($send) || $reader->milestones()) throw new LogicException('Earlier input did not yield');
        $reader = $resume();
        if ($reader->relay($send) || ($reader->acknowledgement()['input']['evidence'] ?? '') !== 'transmitted')
            throw new LogicException('Missing delayed evidence');
        $reader->evidence(null);
        if (!$reader->relay($send) || $resume()->relay($send) || count($sent) !== 1
            || $sent[0]['in_reply_to'] !== $last || $sent[0]['content']['text'] !== 'combined answer')
            throw new LogicException('Combined reply lost, misdirected or duplicated');
    } finally {
        if (is_file($file)) unlink($file);
        rmdir($project);
    }
})();
