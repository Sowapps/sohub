<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{CurrentAccess,Database,SessionWindow};
use Sowapps\SoHub\Protocol\{Fault,Operation};

// Local Forge maintenance only. Never copy a message, reassign a grant or replay a delivery.
function legacyHistory(Database $db, array $pin, bool $apply): array
{
    if (PHP_SAPI !== 'cli' || !preg_match('/^[0-9a-f]{64}$/D', $pin['thread'])) throw Fault::denied();
    return $db->transaction(function () use ($db, $pin, $apply) {
        $scope = ['actor'=>$pin['actor'], 'organization'=>$pin['organization']];
        $contacts = [];
        $count = 0;
        foreach ([$pin['active'], ...$pin['prior']] as $index => $proof) {
            $row = $db->run('WITH owned AS ('.SessionWindow::OWNED.') '.<<<'SQL'
                SELECT o.*, t.thread_key, (SELECT count(*) FROM message x
                    WHERE (x.source_id,x.target_id) IN ((o.contact,o.source_id),(o.source_id,o.contact))) AS total
                FROM owned o JOIN host_binding b ON b.target_id=o.contact AND b.instance_id=o.instance_id
                JOIN message m ON m.source_id=o.source_id AND m.target_id=o.contact AND m.target_instance_id=o.instance_id
                JOIN delivery d ON d.message_id=m.id AND d.state IN ('transmitted','received','read')
                JOIN delivery_attempt a ON a.delivery_id=d.id AND a.context_id=b.context_id
                    AND a.instance_id=o.instance_id AND a.outcome='transmitted'
                LEFT JOIN session_thread t ON t.contact_id=o.contact
                WHERE o.actor_id=:actor AND o.organization_id=:organization AND o.contact=:contact
                    AND o.instance_id=:instance AND a.id=:attempt AND m.id=:message
                FOR SHARE OF b,d,a
                SQL, $scope + $proof)->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw Fault::denied();
            if (!$index) {
                if ($row['closed']) throw Fault::denied();
                $current = $row;
                $viewer = (new CurrentAccess($db))->current(SessionWindow::viewer($db,$row['issuer'],$row['contact']));
                if (!in_array(Operation::History,$viewer->operations,true)) throw Fault::denied();
            } elseif (($row['device_id'] !== $current['device_id'] && $row['thread_key'] !== $pin['thread']) || $row['source_id'] !== $current['source_id']) {
                continue;
            } elseif (!$row['closed']) {
                throw Fault::denied();
            }
            if (array_key_exists($row['contact'],$contacts) || ($row['thread_key'] && $row['thread_key'] !== $pin['thread'])
                || !$db->run('SELECT 1 FROM allowed_contact WHERE context_id=? AND contact_id=? FOR SHARE',
                    [$viewer->id,$row['contact']])->fetchColumn()) throw Fault::denied();
            $contacts[$row['contact']] = $row['thread_key'];
            if ($index) $count += $row['total'];
        }
        if ($count !== $pin['expected'] || !$count) throw Fault::denied();
        if ($apply) {
            foreach ($contacts as $id=>$key) {
                if (!$key) $db->run('INSERT INTO session_thread VALUES (?,?)',[$id,$pin['thread']]);
            }
            $members = $db->run('WITH family AS ('.SessionWindow::continuous().') SELECT contact FROM family WHERE head=:head',
                $scope+['source'=>$viewer->source, 'context'=>$viewer->id, 'head'=>$current['contact']])->fetchAll(PDO::FETCH_COLUMN);
            if (count($members)!==count($contacts) || array_diff($members,array_keys($contacts))) throw Fault::denied();
        }
        return ['archives'=>count($contacts)-1, 'messages'=>$count, 'verified'=>$apply];
    });
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    require dirname(__DIR__).'/vendor/autoload.php';
    try {
        if (PHP_SAPI !== 'cli' || stream_isatty(STDIN) || !getenv('SOHUB_ENROLLMENT_DIR')
            || !in_array($argv[1] ?? '', ['check','apply'],true)) throw Fault::denied();
        $pin = json_decode(fgets(STDIN,65536),true,8,JSON_THROW_ON_ERROR);
        $db = new Database(new PDO(getenv('SOHUB_DSN'),getenv('PGUSER'),getenv('PGPASSWORD')));
        echo json_encode(legacyHistory($db,$pin,$argv[1]==='apply'), JSON_THROW_ON_ERROR)."\n";
    } catch (Throwable) {
        fwrite(STDERR,"History association refused.\n");
        exit(1);
    }
}
