<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

(static function () use ($f) {
    $items = $f->api('phone', 'features.list.v1', 200)['result']['items'];
    $f->api('phone', 'features.list.v2', 400, code:'unsupported_version');
    $all = [];
    foreach ($items as $item) {
        $f->check(!isset($item['access']), 'One compact summary per feature');
        $detail = $f->api('phone', 'features.list.v1?feature='.$item['feature'], 200)['result']['items'];
        $f->check(count($detail) === 1 && $detail[0]['feature'] === $item['feature'], 'Read just one feature');
        foreach ($detail[0]['access'] as $entry) $all[$entry['name']] = true;
    }
    foreach (Operation::cases() as $op) $f->check(isset($all[$op->value]), 'Every operation has a feature');
    $f->check(array_column($items, 'reason', 'feature')['wake'] === 'unsupported', 'HTTP has no event subscription');
    $f->api('phone', 'features.list.v1?feature=unknown', 400, code:'invalid_input');
    $f->api('phone', 'features.list.v1?actor=other', 400, code:'invalid_input');
    $f->api('phone', 'features.list.v1', 405, [], 'invalid_input');
    $f->sql("DELETE FROM allowed_operation WHERE context_id=? AND operation='messages.send'", [$f->id('phone')]);
    $partial = $f->api('phone', 'features.list.v1?feature=messages', 200)['result']['items'][0];
    $f->check($partial['status'] === 'partial' && !$partial['access'][0]['allowed'], 'Withdrawal affects one part');
    $forms = $f->api('phone', 'features.list.v1?feature=interactions', 200)['result']['items'][0];
    $f->check($forms['reasons'] === ['unsupported', 'permission_required'], 'Report each distinct constraint');
    $f->sql("INSERT INTO allowed_operation VALUES (?, 'messages.send', 1)", [$f->id('phone')]);
})();
