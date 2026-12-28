<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\{Contract, Fault, Json, Operation};
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Uid\Uuid;

require dirname(__DIR__).'/vendor/autoload.php';

$check = function (array $emojis, ?string $comment, bool $allowed): void {
    $payload = ['message_id'=>(string) Uuid::v7(), 'emojis'=>$emojis];
    if ($comment !== null) $payload['comment'] = $comment;
    $write = (object) ['request_id'=>(string) Uuid::v4(), 'expected_revision'=>0,
        'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+120), 'input'=>(object)$payload];
    try {
        Contract::input(Operation::React, $write);
        if (!$allowed) throw new LogicException('Invalid reaction accepted');
    } catch (Fault $fault) {
        if ($allowed || $fault->status !== 400) throw $fault;
    }
};
$check([], null, true);
$check(['❤️','✍🏾','👩🏽‍💻','👨‍👨‍👧‍👦','🇫🇷','🏳️‍🌈','1️⃣','👍🏻','👍🏿','🆗'],str_repeat('é',120),true);
$check(['❤️'], str_repeat('🎵',120),true);
// 496 joined pairs (33 bytes each with delimiter), one single and the opening bracket.
$symbols = ['🎵'];
foreach (range(0,495) as $i) {
    $symbols[] = mb_chr(0x1F600+intdiv($i,32))."\u{200D}".mb_chr(0x1F600+$i%32);
}
if (strlen(json_encode($symbols, JSON_THROW_ON_ERROR)) !== 16384) throw new LogicException('Invalid boundary');
$comment = str_repeat('🎵',120);
$check($symbols, $comment, true);
$check([...$symbols,'👍'], null, false);
$entry = ['emojis'=>$symbols,'comment'=>$comment,'revision'=>PHP_INT_MAX];
$value = ['request_id'=>(string) Uuid::v4(), 'result'=>['id'=>(string) Uuid::v7(), 'superseded'=>true,
    'reactions'=>[['mine'=>true]+$entry, ['mine'=>false]+$entry]]];
$frame = new JsonResponse(['jsonrpc'=>'2.0','id'=>$value['request_id'],'result'=>[
    'content'=>[['type'=>'text','text'=>json_encode($value,JSON_THROW_ON_ERROR)]],
    'isError'=>false,'structuredContent'=>$value]]);
Contract::received(Operation::React, Json::object($frame->getContent())->result->structuredContent);
foreach ([[[], 'Only text'], [['🎯'], str_repeat('é',121)], [['👌'], "Test\nline"], [['🙏'], '  '],
    [['x'], null], [['42'], null], [['✅✅'],null], [['🇫'], null], [['❤️','❤'],null],
    [[''],null], [['✅','✅'],null], [["👋\n"],null], [['🎯'], "\u{2028}"]] as [$symbols, $comment]) {
    $check($symbols, $comment, false);
}
echo "Reaction schema, multi-code-point emoji, uniqueness, comment and removal passed.\n";
