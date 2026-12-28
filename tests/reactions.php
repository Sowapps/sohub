<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\{Contract, Fault, Operation};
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
foreach ([[[], 'Only text'], [['🎯'], str_repeat('é',121)], [['👌'], "Test\nline"], [['🙏'], '  '],
    [['x'], null], [['42'], null], [['✅✅'],null], [['🇫'], null], [['❤️','❤'],null],
    [[''],null], [['✅','✅'],null], [["👋\n"],null], [['🎯'], "\u{2028}"]] as [$symbols, $comment]) {
    $check($symbols, $comment, false);
}
echo "Reaction schema, multi-code-point emoji, uniqueness, comment and removal passed.\n";
