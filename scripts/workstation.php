<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{Database, Services, LocalAuditKeys, FilesystemImages, WorkstationGrant, WorkstationInbox};

require dirname(__DIR__).'/vendor/autoload.php';

if (PHP_SAPI!=='cli' || !in_array($argc,[2,3],true) || stream_isatty(STDIN)) exit(2);
$inspect = $argc === 3 && $argv[1] === '--inspect';
try {
    $source = (string)getenv('SOHUB_LOCAL_PAIRING_SOURCE');
    $pdo = new PDO(getenv('SOHUB_DSN'),getenv('PGUSER')?:null,getenv('PGPASSWORD')?:null);
    $db = new Database($pdo);
    $inbox = new WorkstationInbox($db);
    if ($inspect) {
        if (!preg_match('/^[0-9a-f]{32}$/D', $argv[2])) throw new RuntimeException();
        $pdo->beginTransaction();
        $pdo->exec('SET TRANSACTION READ ONLY');
        $found = $inbox->find($argv[2]);
        $pdo->commit();
        if (!$found) throw new RuntimeException();
        echo json_encode(['receipt'=>$argv[2], 'unverified'=>$found->values], JSON_THROW_ON_ERROR)."\n";
        exit(0);
    }
    $label = $argv[$argc-1];
    if (!preg_match('/^[A-Za-z0-9 ._-]{1,70} Claude$/D', $label)) throw new RuntimeException();
    $input = stream_get_contents(STDIN,1025);
    if (strlen($input)>1024) throw new RuntimeException();
    $prints = json_decode($input,true,4,JSON_THROW_ON_ERROR);
    if ($argc === 3) {
        if ($argv[1] !== '--verified-request' || count($prints) !== 2
            || !preg_match('/^[0-9a-f]{32}$/D', $prints['receipt'] ?? '')) throw new RuntimeException();
        $request = $inbox->find($prints['receipt']) ?? throw new RuntimeException();
        $prints = $request->verified($prints['sha256'] ?? '');
    }
    $owners = $db->run("SELECT id FROM access_context WHERE source_id=? AND channel IN ('web','phone')
        AND revoked_at IS NULL AND expires_at>statement_timestamp() AND represented_id IS NULL AND delegation_id IS NULL",
        [$source])->fetchAll(PDO::FETCH_COLUMN);
    if (count($owners)!==1) throw new RuntimeException();
    $registry = Services::registry($pdo,new LocalAuditKeys(),new FilesystemImages());
    (new WorkstationGrant($db,$source))->provision($registry,$owners[0],$label,$prints);
    echo "Dedicated workstation registered.\n";
} catch (Throwable) {
    if ($inspect) {
        fwrite(STDERR,"No readable, current workstation request for that receipt.\n");
        exit(1);
    }
    fwrite(STDERR,"Workstation registration unconfirmed. Verify the source and grants before retrying.\n");
    exit(1);
}
