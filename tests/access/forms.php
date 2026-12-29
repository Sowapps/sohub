<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;
use Sowapps\SoHub\Link\SubmissionRequest;

// Runs after sharing.php: $enabled is a session allowed to initiate towards the
// approving browser (phone.point), $tool speaks MCP, $call is the browser.
$f->sql("UPDATE access_context SET channel = 'web' WHERE id = ?", [$f->id('other')]);
$room = $enabled['contact_point_id'];
$phonePoint = $f->id('phone.point');
$questions = [
    ['id' => 'name', 'label' => 'Your name', 'kind' => 'text', 'required' => true],
    ['id' => 'color', 'label' => 'Color', 'kind' => 'single', 'required' => true, 'options' => ['red', 'blue']],
    ['id' => 'tags', 'label' => 'Tags', 'kind' => 'multiple', 'required' => false, 'options' => ['a', 'b', 'c']],
];
$asked = fn (string $name, array $content) => ['request_id' => $f->id($name), 'expires_at' => $f->ids['write_time'],
    'input' => ['target' => ['kind' => 'contact_point', 'id' => $phonePoint], 'content' => $content]];
$question = fn (?array $form = null) => $text('Please answer: name, color, optional tags') + ['form' => $form ?? $questions];
$refused = fn (string $name, array $request) => $f->check(
    ($tool($enabled['credential'], Operation::Send, $request)['isError'] ?? false) === true, 'Refused: '.$name);
$ask = function (string $name, ?array $form = null, array $parts = []) use ($tool, $enabled, $asked, $question, $f): array {
    $result = $tool($enabled['credential'], Operation::Send, $asked($name, $question($form) + $parts));
    $f->check(!($result['isError'] ?? false), 'Question accepted: '.$name);
    return $result['structuredContent']['result'];
};
$deliver = function () use ($call, $room): void {
    foreach ($call(Operation::Inbox, ['contact_point_id' => $room])['items'] as $item) {
        $call(Operation::Receive, ['delivery_id' => $item['id']], revision: $item['revision']);
    }
};

// Shape and combination refusals, before anything is stored.
$bad = [
    'empty form' => [],
    'too many questions' => array_map(fn ($i) => ['id' => 'q'.$i, 'label' => 'Q', 'kind' => 'text', 'required' => false], range(1, 33)),
    'duplicate id' => [$questions[0], $questions[0]],
    'uppercase id' => [['id' => 'Bad Id'] + $questions[0]],
    'unknown kind' => [['kind' => 'custom'] + $questions[0]],
    'required not boolean' => [['required' => 'yes'] + $questions[0]],
    'missing required' => [array_diff_key($questions[0], ['required' => 1])],
    'extra key' => [$questions[0] + ['default' => 'x']],
    'multiline label' => [['label' => "Two\nlines"] + $questions[0]],
    'text with options' => [$questions[0] + ['options' => ['a', 'b']]],
    'choice without options' => [array_diff_key($questions[1], ['options' => 1])],
    'single option' => [['options' => ['only']] + $questions[1]],
    'multiple with only GO' => [['options' => ['GO']] + $questions[2]],
    'duplicate options' => [['options' => ['a', 'a']] + $questions[1]],
    'options not strings' => [['options' => [1, 2]] + $questions[1]],
];
foreach ($bad as $name => $form) {
    $refused($name, $asked('bad.'.$name, $question($form)));
}
$refused('timing', $asked('bad.timing', ['timing' => 'steer'] + $question()));
$refused('images', $asked('bad.images', ['images' => [$f->id('photo')]] + $question()));
$refused('form with answers', $asked('bad.both', ['answers' => [['id' => 'name', 'values' => ['x']]]] + $question()));
$refused('form as reply', ['request_id' => $f->id('bad.reply'), 'expires_at' => $f->ids['write_time'],
    'input' => ['in_reply_to' => $f->id('photo'), 'content' => $question()]]);
$other = $asked('bad.device', $question());
$other['input']['target']['id'] = $f->id('other.point');
$refused('unrelated device', $other);
$call(Operation::Send, ['target' => ['kind' => 'contact_point', 'id' => $room], 'content' => $question()], 403,
    request: $f->id('browser.form'));

// One accepted question, retried safely.
$one = $ask('one');
$f->check($ask('one') === $one, 'A retry records one question');
$changed = $asked('one', $question([$questions[0]]));
$refused('same request, different form', $changed);
$f->check($f->sql('SELECT count(*) FROM message WHERE request_id = ?', [$f->id('one')])->fetchColumn() === 1, 'One stored question');

$good = [['id' => 'name', 'values' => ['Ada']], ['id' => 'color', 'values' => ['blue']], ['id' => 'tags', 'values' => ['c', 'a']]];
$canonical = "Your name: \"Ada\"\nColor: \"blue\"\nTags: \"a\", \"c\"";
$reply = fn (string $parent, array $answers, ?string $body = null, array $more = []) => [
    'in_reply_to' => $parent, 'content' => $more + $text($body ?? $canonical) + ['answers' => $answers]];
$call(Operation::Send, $reply($one['id'], $good), 404, request: $f->id('answer.early'));
$interactions = ['contact_point_id'=>$room, 'sessions'=>'continuous', 'category'=>'interactions'];
$call(Operation::History, ['category'=>'interactions'], 400);
$call(Operation::History, ['category'=>'other'] + $interactions, 400);
$f->check(!$call(Operation::History, $interactions)['items']
    && !$call(Operation::History, ['query'=>'Please answer'] + $interactions)['items'],
    'No form or search matches before receipt');
$deliver();

$find = fn (string $id) => array_values(array_filter(
    $call(Operation::History, ['contact_point_id' => $room])['items'], fn ($item) => $item['id'] === $id))[0];
$view = $find($one['id']);
$f->check($view['question_until'] === $f->ids['write_time'] && !isset($view['answered_by'])
    && count($view['content']['form']) === 3, 'History shows an open question');
$f->check($call(Operation::Message, ['message_id' => $one['id']])['question_until'] === $f->ids['write_time'],
    'Get shows when the question closes');

// Answer refusals, every one without a stored answer.
$ghost = $good;
$ghost[] = ['id' => 'ghost', 'values' => ['x']];
$cases = [
    'text is not canonical' => [$reply($one['id'], $good, 'Ada, blue, a, c')],
    'required question missing' => [$reply($one['id'], [$good[0], $good[2]])],
    'unknown question' => [$reply($one['id'], $ghost)],
    'option not offered' => [$reply($one['id'], [$good[0], ['id' => 'color', 'values' => ['green']]])],
    'two values for single' => [$reply($one['id'], [$good[0], ['id' => 'color', 'values' => ['red', 'blue']]])],
    'two values for text' => [$reply($one['id'], [['id' => 'name', 'values' => ['A', 'B']], $good[1]])],
    'empty values' => [$reply($one['id'], [$good[0], $good[1], ['id' => 'tags', 'values' => []]])],
    'duplicate values' => [$reply($one['id'], [$good[0], $good[1], ['id' => 'tags', 'values' => ['a', 'a']]])],
    'duplicate answer' => [$reply($one['id'], [$good[0], $good[0], $good[1]])],
    'extra answer key' => [$reply($one['id'], [$good[0] + ['kind' => 'text'], $good[1]])],
    'answers not a list' => [$reply($one['id'], ['id' => 'name', 'values' => ['Ada']])],
    'with timing' => [$reply($one['id'], $good, null, ['timing' => 'steer'])],
    'with images' => [$reply($one['id'], $good, null, ['images' => [$f->id('photo')]])],
    'with a form' => [$reply($one['id'], $good, null, ['form' => $questions])],
    'without a parent' => [['target' => ['kind' => 'contact_point', 'id' => $room]] + array_diff_key($reply($one['id'], $good), ['in_reply_to' => 1])],
];
foreach ($cases as $name => [$body]) {
    $call(Operation::Send, $body, 400, request: $f->id('answer.'.$name));
}
$call(Operation::Send, $reply($one['id'], $good), 404, 'other', request: $f->id('answer.other'));
$f->check(($tool($enabled['credential'], Operation::Send, ['request_id' => $f->id('answer.session'),
    'expires_at' => $f->ids['write_time'], 'input' => $reply($one['id'], $good)])['isError'] ?? false) === true,
    'The session cannot answer its own question');
$f->check(!$f->sql("SELECT 1 FROM message WHERE jsonb_exists(content, 'answers')")->fetchColumn(), 'Nothing stored by refusals');

// The answer, replayed and contested.
$sent = $call(Operation::Send, $reply($one['id'], $good), 202, request: $f->id('answer'));
$f->check($sent['in_reply_to'] === $one['id'] && $sent['conversation_id'] === $one['conversation_id'], 'Answer linked to the question');
$f->check($call(Operation::Send, $reply($one['id'], $good), 200, request: $f->id('answer')) === $sent, 'Retry returns the same receipt');
$call(Operation::Send, $reply($one['id'], [$good[0], $good[1]], "Your name: \"Ada\"\nColor: \"blue\"\nTags: (no answer)"),
    409, request: $f->id('answer'));
$call(Operation::Send, $reply($one['id'], $good), 409, request: $f->id('answer.again'));
$f->check($f->sql("SELECT count(*) FROM message WHERE in_reply_to = ?", [$one['id']])->fetchColumn() === 1, 'One answer stored');
$view = $find($one['id']);
$f->check($view['answered_by'] === $sent['id'] && $view['question_until'] === $f->ids['write_time'], 'History links the answer');
$f->check($call(Operation::Message, ['message_id' => $one['id']])['answered_by'] === $sent['id'], 'Get links the answer');
$stored = $find($sent['id']);
$f->check($stored['content']['text'] === $canonical && $stored['content']['answers'] == $good
    && !isset($stored['question_until']), 'Answer keeps its structure and readable text');

// The terminal receives readable text.
$delivery = $sent['deliveries'][0];
$dispatch = $effect(Operation::Dispatch, ['delivery_id' => $delivery['id'], 'instance' => $f->id('outbound.run')],
    $delivery['revision'], $key);
$f->check($dispatch['message_id'] === $sent['id'] && $dispatch['content']['text'] === $canonical
    && $dispatch['content']['answers'] == $good && $dispatch['reply_context']['id'] === $one['id'],
    'The terminal receives the readable text and the exact answered question');
$effect(Operation::Acknowledge, ['delivery_id'=>$delivery['id'],'attempt_id'=>$dispatch['attempt_id'],
    'evidence'=>'transmitted'], $dispatch['revision'], $key);

// An optional question may be left out.
$two = $ask('two');
$deliver();
$partial = $call(Operation::Send, $reply($two['id'], [['id' => 'name', 'values' => ['Grace']], ['id' => 'color', 'values' => ['red']]],
    "Your name: \"Grace\"\nColor: \"red\"\nTags: (no answer)"), 202, request: $f->id('answer.two'));
$f->check($partial['in_reply_to'] === $two['id'], 'Optional question omitted');

// Late, deleted, and the schema itself.
$late = $ask('late');
$deliver();
$f->sql("UPDATE message SET expires_at = clock_timestamp() - interval '1 second' WHERE id = ?", [$late['id']]);
$call(Operation::Send, $reply($late['id'], $good), 410, request: $f->id('answer.late'));
$gone = $ask('gone');
$deliver();
$f->sql("UPDATE message SET content = '{\"type\":\"text\",\"version\":1,\"text\":\"…\"}' WHERE id = ?", [$gone['id']]);
$call(Operation::Send, $reply($gone['id'], $good), 404, request: $f->id('answer.gone'));
$f->check(!$f->sql('SELECT 1 FROM message WHERE in_reply_to = ? OR in_reply_to = ?', [$late['id'], $gone['id']])->fetchColumn(),
    'No answer to a late or deleted question');
$forms = array_column($call(Operation::History, $interactions)['items'], null, 'id');
$call(Operation::History, ['message_id'=>$one['id']], 400);
$f->check(array_column($call(Operation::History, ['message_id'=>$one['id']] + $interactions)['items'],'id') === [$one['id']]
    && !$call(Operation::History, ['message_id'=>$gone['id']] + $interactions)['items'],
    'Open one authorized result directly without fetching unrelated history');
$f->check(count($forms) === 3 && isset($forms[$late['id']]['question_until'])
    && $forms[$one['id']]['answered_by'] === $sent['id'] && $forms[$two['id']]['answered_by'] === $partial['id'],
    'Show closed and answered forms, without erased questions or standalone answer rows');
$f->check((bool) $f->sql("SELECT 1 FROM pg_indexes WHERE schemaname = current_schema() AND indexname = 'message_one_answer'")
    ->fetchColumn(), 'One answer per question is a database rule');
try {
    $f->sql("UPDATE message SET content = content || '{\"timing\":\"steer\"}'::jsonb WHERE id = ?", [$one['id']]);
    $stored = false;
} catch (PDOException) {
    $stored = true;
}
$f->check($stored, 'The database refuses a form with timing');

// Forcing a pending answer changes only dispatch timing, never the stored phone submission.
$f->sql("UPDATE contact_point SET capabilities=capabilities || '[\"turn.steer.v1\"]'::jsonb WHERE id=?", [$room]);
$f->registry->force($f->id('phone'), $partial['id']);
$forced = $partial['deliveries'][0];
$claim = ['delivery_id'=>$forced['id'], 'instance'=>$f->id('outbound.run')];
$effect(Operation::Dispatch, $claim, $forced['revision'], $key, 409);
$guided = $effect(Operation::Dispatch, $claim, $forced['revision'] + 1, $key);
$request = $f->id('forced.claim');
$submission = SubmissionRequest::fromDispatch(['request_id'=>$request,'result'=>$guided], $request);
$answer = $submission->incomingPages()[0][0];
$stored = $find($partial['id'])['content'];
$f->check($submission->guideAt !== null && $guided['content']['timing'] === 'steer' && !isset($stored['timing'])
    && $answer['id'] === $partial['id'] && $answer['in_reply_to'] === $two['id']
    && $answer['text'] === $stored['text'] && array_column($answer['answers'],'values','id') === [
        'name'=>['Grace'], 'color'=>['red']], 'Steering keeps the answer, original question and omitted field');
$effect(Operation::Acknowledge, ['delivery_id'=>$forced['id'],'attempt_id'=>$guided['attempt_id'],
    'evidence'=>'transmitted'], $guided['revision'], $key);
require __DIR__.'/named-action.php';

// Work plans use the same live session.
require __DIR__.'/plan.php';
require __DIR__.'/form-resources.php';

// A revoked session can no longer receive an answer.
$closed = $ask('revoked');
require __DIR__.'/reactions.php';
$deliver();
$f->sql('UPDATE access_context SET revoked_at = clock_timestamp() WHERE id = ?', [$enabled['id']]);
$call(Operation::Send, $reply($closed['id'], $good), 404, request: $f->id('answer.revoked'));
$call(Operation::Reactions, ['message_id'=>$closed['id']], 404);
$call(Operation::React, ['message_id'=>$closed['id'], 'emojis'=>[]], 404, revision:4);
