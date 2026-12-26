<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

// Two independent readers open the same thread, including a previous session.
$thread = hash('sha256','pressure');
$target = $active['contact_point_id'];
$f->sql('INSERT INTO session_thread VALUES (?,?), (?,?)', [$target,$thread,$one,$thread]);
for ($i=0; $i<5; ++$i) {
    $call(Operation::Register, ['instance'=>$f->id('reader'.$i)]+$registration,bearer:$otherHost['credential']);
}
$f->sql('INSERT INTO conversation VALUES (?,?)',[$f->id('bulk'),$f->id('home')]);
$f->sql(<<<'SQL'
    WITH sample AS (
        SELECT ?::uuid AS org, ?::uuid AS phone, ?::uuid AS active, ?::uuid AS previous, ?::uuid AS conversation
    ), pairs AS (
        SELECT sample.*, i, CASE WHEN i<=4000 THEN active ELSE previous END AS peer
        FROM sample CROSS JOIN generate_series(1,5000) i
    ), inserted AS (
        INSERT INTO message (id, organization_id, conversation_id, request_id, actor_id, client_id, source_id,
            target_id, target_instance_id, channel, operation, major, content, created_at, expires_at)
        SELECT gen_random_uuid(),org,conversation,gen_random_uuid(),s.actor_id,gen_random_uuid(),s.id,t.id,t.instance_id,
            CASE WHEN s.id=phone THEN 'web' ELSE 'session' END, 'messages.send', 1,
            jsonb_build_object('type','text','version',1,'text',repeat('sample ',120)||i),
            now()-i*interval '1 second',now()+interval '1 hour'
        FROM pairs JOIN contact_point s ON s.id=CASE WHEN i%2=0 THEN phone ELSE peer END
        JOIN contact_point t ON t.id=CASE WHEN i%2=0 THEN peer ELSE phone END
        RETURNING id,organization_id
    )
    INSERT INTO delivery (id,organization_id,message_id,state)
    SELECT gen_random_uuid(),organization_id,id,'received' FROM inserted
    SQL,[$f->id('home'),$f->id('phone.point'),$target,$one,$f->id('bulk')]);
foreach (['message','delivery','contact_point','access_context','allowed_contact','host_binding','managed_credential'] as $table) {
    $db->exec("ANALYZE $table");
}
$expected = $f->sql(<<<'SQL'
    SELECT m.id FROM message m JOIN delivery d ON d.message_id=m.id
    WHERE (m.source_id=? AND m.target_id IN (?,?)) OR (m.target_id=? AND m.source_id IN (?,?))
    ORDER BY coalesce(m.history_at,m.created_at) DESC, m.id DESC LIMIT 5
    SQL,[$f->id('phone.point'),$target,$one,$f->id('phone.point'),$target,$one])->fetchAll(PDO::FETCH_COLUMN);
$f->check(count($expected)===5,'Five reference messages');
$jobs = [];
foreach (['first','second'] as $reader) {
    $jobs[] = proc_open([PHP_BINARY,__DIR__.'/reader.php',$schema,$f->id('phone'),$target,$one,$reader,implode(',',$expected)],
        [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR],$pipes);
}
$codes = array_map('proc_close',$jobs);
$f->check($codes===[0,0],'Both readers must finish');
$f->sql('DELETE FROM allowed_contact WHERE context_id=? AND contact_id=?',[$f->id('phone'),$one]);
$window = $call(Operation::History, ['sessions'=>'continuous','contact_point_id'=>$target,'limit'=>5]);
$f->check(isset($window['history_scope']) && $window['history_scope']===hash('sha256',$target),'Withdrawn segment excluded');
echo "Withdrawn archive excluded after concurrent reads\n";
