<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{Database, SessionWindow};
use Sowapps\SoHub\Protocol\Operation;

$keep = ['sessions'=>'retained'];
$contact = $active['contact_point_id'];
$read = fn () => $call(Operation::History, $filter+$keep);
$list = fn () => array_column($call(Operation::Contacts, $keep)['items'], null, 'id');
$before = $list()[$contact];
$f->check($before['preview'] === [
    'id' => $answer['id'], 'created_at' => $read()['items'][0]['created_at'],
    'direction' => 'incoming', 'text' => 'Synthetic reply',
] && $before['unread'] === 0, 'Open phone history supplies the latest delivered preview');
$plain = array_column($call(Operation::Contacts, [])['items'], null, 'id')[$contact];
$f->check(!array_key_exists('preview', $plain) && !array_key_exists('unread', $plain), 'No preview in the default catalogue');
$f->sql("DELETE FROM allowed_operation WHERE context_id = ? AND operation = 'messages.list'", [$ctx]);
$call(Operation::Contacts, $keep, 403);
$grant('phone', Operation::History);
$renew = ['resume_contact'=>$contact,'name'=>$registration['name']]+$enroll;
$call(Operation::Enroll, $renew, 404);
$f->check($before['session_until'] === $until && !isset($before['archived_at']), 'Original expiry');
$call(Operation::History, $keep, 400);
$call(Operation::Contacts, $keep, 403, 'other');
// Even a second authenticated browser with a grant to the very same peer has an independent history.
$f->sql("UPDATE access_context SET channel='web' WHERE id=?", [$f->id('other')]);
$f->sql('INSERT INTO allowed_contact VALUES (?, ?, ?)', [$f->id('home'), $f->id('other'), $contact]);
$separate = array_column($call(Operation::Contacts, $keep, actor:'other')['items'], null, 'id')[$contact];
require __DIR__.'/capture.php';
require __DIR__.'/cancel.php';
$f->check(!isset($separate['preview']) && $separate['unread'] === 0, 'Directory summaries are device scoped');
$f->sql('DELETE FROM allowed_contact WHERE context_id=? AND contact_id=?', [$f->id('other'), $contact]);
$f->sql("UPDATE access_context SET channel='mcp' WHERE id=?", [$f->id('other')]);
$page = $call(Operation::Contacts, ['limit'=>1]+$keep);
$call(Operation::Contacts, ['cursor'=>$page['next_cursor']], 400);
$call(Operation::Contacts, ['cursor'=>$page['next_cursor']]+$keep);
$f->sql("UPDATE access_context SET expires_at=now()-interval '1 minute' WHERE id=?", [$active['id']]);
$f->check(!in_array($contact,$contacts()) && !$call(Operation::History, $filter)['items'], 'Live views remain closed');
$closed = $list()[$contact];
$f->check($closed['preview'] === $before['preview'] && $closed['unread'] === 0, 'Retained history on the original device');
$f->check(isset($closed['archived_at']) && !$closed['capabilities'] && $closed['availability']==='offline', 'Read-only');
$f->check($read()['items'][0]['content']['text'] === 'Synthetic reply', 'Owner history after expiry');
$call(Operation::Send, ['in_reply_to'=>$answer['id'],'content'=>$text('No transfer')],404);
$call(Operation::Register, ['instance'=>$f->id('live.run')]+$registration,409,bearer:$key);
$nextHost = $call(Operation::Enroll, $renew);
$call(Operation::Enroll, ['device_id'=>$f->id('remote')]+$renew, 404);
$thread = hash('sha256','example');
$call(Operation::Register, ['thread_key'=>'broken']+$registration,400,bearer:$nextHost['credential']);
$fresh = $call(Operation::Register, ['thread_key'=>$thread, 'instance'=>$f->id('renewed')]+$registration,bearer:$nextHost['credential']);
$f->check($fresh['contact_point_id'] !== $contact && !$call(Operation::History,
    ['contact_point_id'=>$fresh['contact_point_id']]+$keep)['items'], 'A new instance starts empty');
$newContact = $fresh['contact_point_id'];
$f->check(!isset($list()[$newContact]['preview']) && $list()[$newContact]['unread'] === 0,
    'No preview inherited from a contact with the same name');
$continuous = ['sessions'=>'continuous'];
$rows = fn () => array_column($call(Operation::Contacts, $continuous)['items'], null, 'id');
$journey = fn (array $page=[]) => $call(Operation::History, $page+['contact_point_id'=>$newContact]+$continuous);
$f->check(isset($rows()[$contact]) && !$journey()['items'], 'No thread evidence for the archive');
$past = fn () => $call(Operation::History, ['contact_point_id'=>$contact]+$continuous);
$f->sql('INSERT INTO session_thread VALUES (?,?)', [$contact,hash('sha256','other')]);
$f->check(!isset($past()['successor_id']), 'An unrelated thread has no successor');
$f->check(isset($rows()[$contact]) && !$journey()['items'], 'Identical labels cannot join unrelated threads');
$f->sql('UPDATE session_thread SET thread_key=? WHERE contact_id=?', [$thread,$contact]);
$f->check(($past()['successor_id'] ?? null)===$newContact,'The old address resolves to the same live thread');
$f->check(!isset($rows()[$contact]) && $rows()[$newContact]['preview']===$before['preview'],
    'One row with last preview before first new message');
$f->check(isset($list()[$contact]) && count($journey()['items'])===2, 'Explicit contact view stays separate');
$match = ['query'=>'SYNTHETIC REPLY', 'limit'=>1];
$f->check(array_column($journey($match)['items'], 'id') === [$answer['id']], 'Search includes permitted earlier messages');
// Simulate a receipt immediately before expiry, still unopened on this device.
$f->sql("UPDATE delivery SET unopened=true WHERE message_id=?",[$answer['id']]);
$prior = $journey()['items'][0]['deliveries'][0];
$opened = ['delivery_id'=>$prior['id'],'presentation'=>'opened'];
$f->check($rows()[$newContact]['unread']===1 && $call(Operation::Inbox,['scope'=>'all'])['unopened'],
    'An unopened received item stays visible on its renewed thread');
$webRows = fn () => array_column($f->registry->call($ctx, Operation::Contacts, (object) $continuous, true)->result['items'], null, 'id');
$f->sql('INSERT INTO session_filed (actor_id,organization_id,thread) SELECT actor_id,organization_id,? FROM access_context WHERE id=?',[$thread,$ctx]);
$filedRow = $webRows()[$newContact];
$f->check($filedRow['filed'] && $filedRow['unread']===1 && $filedRow['first_unread_id']===$answer['id']
    && !$call(Operation::Inbox,['scope'=>'all'])['unopened'], 'Only the personal archive shows a filed unread, including the first earlier segment');
$f->sql('DELETE FROM session_filed WHERE thread=? AND (actor_id,organization_id)=(SELECT actor_id,organization_id FROM access_context WHERE id=?)',[$thread,$ctx]);
$f->sql('DELETE FROM allowed_contact WHERE context_id=? AND contact_id=?',[$ctx,$contact]);
$f->check(!isset($webRows()[$newContact]['first_unread_id']), 'A withdrawn address supplies no first unread identifier');
$f->check(!$journey($match)['items'], 'Withdrawal removes search results from the earlier contact');
$f->check($rows()[$newContact]['unread']===0 && !$call(Operation::Inbox,['scope'=>'all'])['unopened'],
    'Revocation hides even the archive indicator');
$call(Operation::Receive,$opened,404,revision:$prior['revision']);
$f->sql('INSERT INTO allowed_contact VALUES (?,?,?)',[$f->id('home'),$ctx,$contact]);
$call(Operation::Receive,$opened,revision:$prior['revision']);
$f->check($rows()[$newContact]['unread']===0, 'Opening a retained page clears only its original receipt');
$twin = $call(Operation::Register, ['thread_key'=>$thread,'instance'=>$f->id('ambiguous')]+$registration,
    bearer:$otherHost['credential']);
$f->check(!isset($past()['successor_id']), 'Ambiguous successor refused');
$f->check(isset($rows()[$newContact],$rows()[$twin['contact_point_id']],$rows()[$contact])
    && !$journey()['items'], 'Simultaneous live registrations cannot absorb an archive');
$call(Operation::End, ['instance'=>$f->id('ambiguous'),'contact_point_id'=>$twin['contact_point_id']],
    bearer:$otherHost['credential']);
$f->sql('DELETE FROM session_thread WHERE contact_id=?',[$twin['contact_point_id']]);
// A lost connection approved again as another host device continues the same row. Live pairs stay apart.
$f->sql("INSERT INTO device (id, organization_id, name) VALUES (?,?,'Second approval')", [$f->id('again'),$f->id('home')]);
$f->sql('INSERT INTO allowed_device VALUES (?,?,?)', [$f->id('home'),$ctx,$f->id('again')]);
$againHost = $call(Operation::Enroll, ['device_id'=>$f->id('again')]+$enroll);
$again = $call(Operation::Register, ['thread_key'=>$thread,'instance'=>$f->id('again.run')]+$registration,
    bearer:$againHost['credential'])['contact_point_id'];
$f->check(isset($rows()[$newContact],$rows()[$again],$rows()[$contact]), 'Two live devices of one conversation stay apart');
$call(Operation::End, ['instance'=>$f->id('again.run'),'contact_point_id'=>$again], bearer:$againHost['credential']);
$f->check(isset($rows()[$newContact]) && !isset($rows()[$again]) && !isset($rows()[$contact]) && count($journey()['items'])===2,
    'An ended device of the same conversation joins its live row');
$f->sql('DELETE FROM allowed_device WHERE context_id=? AND device_id=?', [$ctx,$f->id('again')]);
$f->sql('DELETE FROM session_thread WHERE contact_id=?',[$again]);
$f->check(!isset($rows()[$again]), 'A withdrawn device gives nothing');
$first = $journey(['limit'=>1]);
$f->check($first['items'][0]['contact_point_id']===$contact && $first['items'][0]['id']===$answer['id']
    && count($journey(['cursor'=>$first['next_cursor']])['items'])===1, 'Paged history preserves original addresses');
$call(Operation::History, ['contact_point_id'=>$newContact,'cursor'=>$first['next_cursor']]+$keep,400);
$f->sql('DELETE FROM allowed_contact WHERE context_id=? AND contact_id=?',[$ctx,$contact]);
$f->check(!$journey()['items'] && !isset($rows()[$newContact]['preview']), 'Archive grant removal applies immediately');
$f->sql('INSERT INTO allowed_contact VALUES (?,?,?)',[$f->id('home'),$ctx,$contact]);
$long = str_repeat('é', 120).'Hidden suffix';
$outgoing = $call(Operation::Send, ['target'=>['kind'=>'contact_point','id'=>$newContact], 'content'=>$text($long)], 202);
require dirname(__DIR__,2).'/scripts/history.php';
$simulate($outgoing,$f->id('renewed'),$nextHost['credential']);
$evidence = fn ($sent) => $f->sql("SELECT m.id AS message,m.target_id AS contact,m.target_instance_id AS instance,a.id AS attempt
    FROM message m JOIN delivery d ON d.message_id=m.id JOIN delivery_attempt a ON a.delivery_id=d.id
    WHERE m.id=? AND a.outcome='transmitted'",[$sent['id']])->fetch(PDO::FETCH_ASSOC);
$pin = ['thread'=>$thread,'expected'=>2,'active'=>$evidence($outgoing),'prior'=>[$evidence($message)]]
    + $f->sql('SELECT actor_id AS actor, organization_id AS organization FROM access_context WHERE id=?',[$ctx])->fetch(PDO::FETCH_ASSOC);
$store = new Database($db);
$f->sql('DELETE FROM session_thread WHERE contact_id=?',[$contact]);
$f->check(legacyHistory($store,$pin,false)['messages']===2 && count($journey()['items'])===1, 'Check does not write');
foreach ([['expected'=>1],['thread'=>hash('sha256','conflict')],['prior'=>[$pin['active']]]] as $wrong) {
    try {
        legacyHistory($store,$wrong+$pin,true);
        $f->check(false,'Wrong receipts must fail');
    } catch (\Sowapps\SoHub\Protocol\Fault) {}
}
$f->check(legacyHistory($store,$pin,true)['verified'] && legacyHistory($store,$pin,true)['verified']
    && count($journey()['items'])===3,'Legacy association is idempotent and preserves messages');
$preview = $list()[$newContact]['preview'];
$f->check($preview['direction'] === 'outgoing' && $preview['id'] === $outgoing['id']
    && $preview['text'] === str_repeat('é', 120), 'Sender sees at most 120 Unicode characters');
$call(Operation::End, ['instance'=>$f->id('live.run'),'contact_point_id'=>$contact],bearer:$key);
$f->check(count($read()['items'])===2,'End keeps the original history');
// A large snapshot on a retired segment must not displace a newer live message.
$batch = $f->sql(<<<'SQL'
    WITH backfill AS (
        INSERT INTO message (id, organization_id, conversation_id, request_id, actor_id, client_id,
            source_id, target_id, target_instance_id, channel, operation, major, content, created_at,
            expires_at, observed_as, silent, history_at)
        SELECT gen_random_uuid(), organization_id, conversation_id, gen_random_uuid(), actor_id, client_id,
            source_id, target_id, target_instance_id, channel, operation, major,
            jsonb_build_object('type','text','version',1,'text','Backfill '||n), statement_timestamp(),
            statement_timestamp()+interval '1 hour', 'final', true, statement_timestamp()-interval '1 day'
        FROM message CROSS JOIN generate_series(1,512) n WHERE id=?
        RETURNING id, organization_id
    ), receipts AS (
        INSERT INTO delivery (id, organization_id, message_id, state)
        SELECT gen_random_uuid(), organization_id, id, 'received' FROM backfill
        RETURNING message_id
    )
    SELECT message_id FROM receipts ORDER BY message_id DESC LIMIT 10
    SQL, [$answer['id']])->fetchAll(PDO::FETCH_COLUMN);
$recent = $journey(['limit'=>5]);
$secondPage = $journey(['limit'=>5,'cursor'=>$recent['next_cursor']]);
$f->check(array_column($secondPage['items'],'id')===array_slice($batch,2,5),
    'Unfiltered history applies the cursor before limiting either segment or direction');
$f->check($rows()[$newContact]['preview']===$preview && $recent['items'][0]['id']===$outgoing['id'],
    'An older snapshot preserves the latest live preview and position');
$results = $journey(['query'=>'Backfill', 'limit'=>5]);
$more = $journey(['query'=>'Backfill', 'limit'=>5, 'cursor'=>$results['next_cursor']]);
$f->check(array_column(array_merge($results['items'],$more['items']),'id')===$batch,
    'Equal history positions are paged by descending ID without gaps or duplicates');
// Simulate a final reply still in transit when this address expired.
$f->sql("UPDATE message SET silent=false, observed_as=NULL, history_at=NULL WHERE id=?", [$batch[0]]);
$f->sql("UPDATE delivery SET state='recorded' WHERE message_id=?", [$batch[0]]);
$pending = $rows()[$newContact];
$f->check($pending['unread']===0 && $pending['preview']['id']===$batch[0] && !isset($pending['preview']['text'])
    && $journey(['query'=>'Backfill', 'limit'=>1])['items'][0]['id']===$batch[1],
    'A pending archive body supplies neither a badge nor visible text or a search match');
$f->sql("UPDATE delivery SET state='received', unopened=true WHERE message_id=?", [$batch[0]]);
$visible = $rows()[$newContact];
$f->check($visible['unread']===1 && $visible['preview']['direction']==='incoming'
    && $visible['preview']['text']===$journey(['limit'=>1])['items'][0]['content']['text'],
    'The latest authorized incoming receipt wins once across both segments');
$f->sql('UPDATE delivery SET unopened=true WHERE message_id=?',[$answer['id']]);
$f->check($webRows()[$newContact]['first_unread_id']===$answer['id'], 'A later arrival leaves the earliest unopened target intact');
$f->registry->opened($ctx,$newContact,$outgoing['id']);
$f->check($webRows()[$newContact]['first_unread_id']===$batch[0] && $rows()[$newContact]['unread']===1,
    'An outgoing anchor opens an older retired segment but preserves the later arrival');
$store = new Database($db);
$restore = fn ($to) => $store->transaction(fn () => SessionWindow::restore($store, $ctx, $to));
$restore($f->id('other'));
$f->check(!$f->sql('SELECT 1 FROM allowed_contact WHERE context_id=? AND contact_id=?',
    [$f->id('other'),$contact])->fetchColumn(), 'Another source cannot recover grants');
$f->sql('UPDATE access_context SET revoked_at=now() WHERE id=?', [$host['id']]);
$call(Operation::Enroll, $renew, 404);
$f->check(!isset($list()[$contact]) && !$read()['items'], 'Host withdrawal ends archive access');
$remaining = $rows()[$newContact];
$f->check(array_column($journey()['items'],'id')===[$outgoing['id']] && $remaining['preview']===$preview
    && $remaining['unread']===0 && !$journey(['query'=>'Backfill', 'cursor'=>$more['next_cursor']])['items'],
    'Withdrawal removes the archive preview, receipt and results even on a previously issued cursor');
